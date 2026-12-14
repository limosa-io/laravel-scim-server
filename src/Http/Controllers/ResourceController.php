<?php

namespace ArieTimmerman\Laravel\SCIMServer\Http\Controllers;

use ArieTimmerman\Laravel\SCIMServer\SCIM\ListResponse;
use Illuminate\Http\Request;
use ArieTimmerman\Laravel\SCIMServer\Helper;
use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\ResourceType;
use ArieTimmerman\Laravel\SCIMServer\SCIMConfig;
use Illuminate\Database\Eloquent\Model;
use ArieTimmerman\Laravel\SCIMServer\Events\Delete;
use ArieTimmerman\Laravel\SCIMServer\Events\Get;
use ArieTimmerman\Laravel\SCIMServer\Events\Create;
use ArieTimmerman\Laravel\SCIMServer\Events\Replace;
use ArieTimmerman\Laravel\SCIMServer\Events\Patch;
use ArieTimmerman\Laravel\SCIMServer\Parser\Parser as ParserParser;
use ArieTimmerman\Laravel\SCIMServer\PolicyDecisionPoint;
use ArieTimmerman\Laravel\SCIMServer\Filter\Exception\FilterException as ParserFilterException;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Validator;

class ResourceController extends Controller
{
    protected static function isAllowed(PolicyDecisionPoint $pdp, Request $request, $operation, array $attributes, ResourceType $resourceType, ?Model $resourceObject, $isMe = false)
    {
        return $pdp->isAllowed($request, $operation, $attributes, $resourceType, $resourceObject, $isMe);
    }

    protected static function validateScim(ResourceType $resourceType, $flattened, ?Model $resourceObject)
    {
        $validations = $resourceType->getValidations();

        foreach ($validations as $key => $value) {
            if (is_string($value)) {
                $validations[$key] = $resourceObject ? preg_replace('/,\[OBJECT_ID\]/', ',' . $resourceObject->id, $value) : str_replace(',[OBJECT_ID]', '', $value);
            }
        }

        $validator = Validator::make($flattened, $validations);

        if ($validator->fails()) {
            $e = $validator->errors();

            throw (new SCIMException('Invalid data!'))->setCode(400)->setScimType('invalidSyntax')->setErrors($e);
        }

        return $validator->validate();
    }

    private static function persist(ResourceType $type, Model $object): void
    {
        if (!$object->save()) {
            throw new SCIMException('Failed to save resource', 500);
        }
        foreach ($type->getMapping()->mutableRelations() as $relation) {
            $relation->persist($object);
        }
    }

    public static function createFromSCIM($resourceType, $input, ?PolicyDecisionPoint $pdp = null, ?Request $request = null, $allowAlways = false, $isMe = false)
    {
        if (!isset($input['schemas']) || !is_array($input['schemas'])) {
            throw (new SCIMException('Missing a valid schemas-attribute.'))->setCode(400);
        }

        $flattened = Helper::flatten($input, $input['schemas']);
        $flattened = static::validateScim($resourceType, $flattened, null);

        if (!$allowAlways && !static::isAllowed($pdp, $request, PolicyDecisionPoint::OPERATION_POST, $flattened, $resourceType, null, $isMe)) {
            throw (new SCIMException('This is not allowed'))->setCode(403);
        }

        $resourceObject = $resourceType->getFactory()();

        $resourceObject->getConnection()->transaction(function () use ($resourceType, $resourceObject, $input) {
            $resourceType->getMapping()->replace($input, $resourceObject);

            //validate
            $newObject = Helper::flatten(Helper::objectToSCIMArray($resourceObject, $resourceType), $resourceType->getSchema());

            $flattened = static::validateScim($resourceType, $newObject, $resourceObject);

            static::persist($resourceType, $resourceObject);
        });

        return $resourceObject;
    }

    /**
     * @return Model
     */
    public function createObject(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType, $isMe = false)
    {
        $input = $request->input();

        $resourceObject = static::createFromSCIM($resourceType, $input, $pdp, $request, false, $isMe);

        event(new Create($resourceObject, $resourceType, $isMe, $request->input()));

        return $resourceObject;
    }

    /**
     * Create a new scim resource
     *
     * @param  Request      $request
     * @param  ResourceType $resourceType
     * @throws SCIMException
     * @return \Symfony\Component\HttpFoundation\Response|\Illuminate\Contracts\Routing\ResponseFactory
     */
    public function create(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType, $isMe = false)
    {
        $resourceObject = $this->createObject($request, $pdp, $resourceType, $isMe);

        return $this->respondWithResource($request, $resourceType, $resourceObject, 201)->header(
            'Location',
            route(
                'scim.resource',
                [
                    'resourceType' => $resourceType->getName(),
                    'resourceObject' => $resourceObject->getKey(),
                ]
            )
        );
    }

    public function show(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType, Model $resourceObject)
    {
        return $this->showResource($request, $pdp, $resourceType, $resourceObject, false);
    }

    protected function showResource(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType, Model $resourceObject, bool $isMe)
    {
        if (!static::isAllowed($pdp, $request, PolicyDecisionPoint::OPERATION_GET, [], $resourceType, $resourceObject, $isMe)) {
            throw new SCIMException('This is not allowed', 403);
        }
        event(new Get($resourceObject, $resourceType, $isMe, $request->input()));

        return $this->respondWithResource($request, $resourceType, $resourceObject);
    }

    public function delete(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType, Model $resourceObject)
    {
        if (!static::isAllowed($pdp, $request, PolicyDecisionPoint::OPERATION_DELETE, [], $resourceType, $resourceObject)) {
            throw new SCIMException('This is not allowed', 403);
        }
        if (!$resourceObject->delete()) {
            throw new SCIMException('Failed to delete resource', 500);
        }

        event(new Delete($resourceObject, $resourceType, null, $request->input()));

        return response(null, 204);
    }

    public function replace(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType, Model $resourceObject, $isMe = false)
    {
        $originalRaw = Helper::objectToSCIMArray($resourceObject, $resourceType);

        $original = clone $resourceObject;
        $resourceObject->getConnection()->transaction(function () use ($resourceType, $resourceObject, $original, $request, $pdp, $isMe) {
            $resourceType->getMapping()->replace($request->input(), $resourceObject, null, true);

            $newObject = Helper::flatten(Helper::objectToSCIMArray($resourceObject, $resourceType), $resourceType->getSchema());

            $flattened = $this->validateScim($resourceType, $newObject, $resourceObject);

            if (!static::isAllowed($pdp, $request, PolicyDecisionPoint::OPERATION_PUT, $flattened, $resourceType, $original, $isMe)) {
                throw new SCIMException('This is not allowed', 403);
            }

            static::persist($resourceType, $resourceObject);
        });

        event(new Replace($resourceObject, $resourceType, $isMe, $request->input(), $originalRaw));

        return $this->respondWithResource($request, $resourceType, $resourceObject);
    }

    public function update(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType, Model $resourceObject, $isMe = false)
    {
        $input = $request->input();

        $schema = 'urn:ietf:params:scim:api:messages:2.0:PatchOp';
        $operations = $input[$schema . ':Operations'] ?? $input['Operations'] ?? null;
        if (($input['schemas'] ?? null) !== [$schema] || !is_array($operations) || !array_is_list($operations) || !$operations) {
            throw (new SCIMException('Expected PatchOp schema and a non-empty Operations list', 400))->setScimType('invalidSyntax');
        }

        $changes = [];
        foreach ($operations as $operation) {
            $op = is_string($operation['op'] ?? null) ? strtolower($operation['op']) : '';
            $path = $operation['path'] ?? null;
            if (!in_array($op, ['add', 'remove', 'replace'], true)
                || ($op !== 'remove' && !array_key_exists('value', $operation))
                || ($op !== 'remove' && $path === null && !is_array($operation['value']))) {
                throw (new SCIMException('Invalid PATCH operation or value', 400))->setScimType('invalidSyntax');
            }
            if (($op === 'remove' && $path === null) || ($path !== null && (!is_string($path) || trim($path) === ''))) {
                throw (new SCIMException('Invalid PATCH path', 400))->setScimType('invalidPath');
            }
            try {
                $changes[] = [$op, $operation['value'] ?? null, ParserParser::parse($path)];
            } catch (ParserFilterException $e) {
                throw (new SCIMException('Invalid PATCH path', 400))->setScimType('invalidPath');
            }
        }

        $oldObject = Helper::objectToSCIMArray($resourceObject, $resourceType);

        $original = clone $resourceObject;
        $resourceObject->getConnection()->transaction(function () use ($resourceType, $resourceObject, $original, $request, $pdp, $isMe, $changes) {
            foreach ($changes as [$op, $value, $path]) {
                $resourceType->getMapping()->patch($op, $value, $resourceObject, $path);
            }

            $newObject = Helper::flatten(Helper::objectToSCIMArray($resourceObject, $resourceType), $resourceType->getSchema());

            $flattened = $this->validateScim($resourceType, $newObject, $resourceObject);

            if (!static::isAllowed($pdp, $request, PolicyDecisionPoint::OPERATION_PATCH, $flattened, $resourceType, $original, $isMe)) {
                throw new SCIMException('This is not allowed', 403);
            }

            static::persist($resourceType, $resourceObject);
        });

        event(new Patch($resourceObject, $resourceType, $isMe, $request->input(), $oldObject));

        return $this->respondWithResource($request, $resourceType, $resourceObject);
    }


    public function notImplemented(Request $request)
    {
        return response(null, 501);
    }

    public function wrongVersion(Request $request)
    {
        throw (new SCIMException('Only SCIM v2 is supported. Accessible under ' . url('scim/v2')))->setCode(501)
            ->setScimType('invalidVers');
    }

    public function index(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType)
    {
        if (!static::isAllowed($pdp, $request, PolicyDecisionPoint::OPERATION_GET, [], $resourceType, null)) {
            throw new SCIMException('This is not allowed', 403);
        }
        $this->validateQuery($request);
        $query = $resourceType->getQuery();
        $cursorPaginationEnabled = (bool) config('scim.pagination.cursorPaginationEnabled', true);

        // if both cursor and startIndex are present, throw an exception
        if ($request->has('cursor') && $request->has('startIndex')) {
            throw (new SCIMException('Both cursor and startIndex are present. Only one of them is allowed.'))->setCode(400);
        }

        // Non-negative integer. Specifies the desired maximum number of query results per page, e.g., 10. A negative value SHALL be interpreted as "0". A value of "0" indicates that no resource results are to be returned except for "totalResults".
        $count = min(max(0, intVal($request->input('count', config('scim.pagination.defaultPageSize')))), config('scim.pagination.maxPageSize'));

        $startIndex = null;
        $sortBy = null;

        if ($request->input('sortBy')) {
            $sortBy = $this->sortColumn($resourceType, $request->input('sortBy'));
        }

        $resourceObjectsBase = $query->when(
            $filter = $request->input('filter'),
            function (Builder $query) use ($filter, $resourceType) {
                try {
                    Helper::scimFilterToLaravelQuery($resourceType, $query, ParserParser::parseFilter($filter));
                } catch (ParserFilterException $e) {
                    throw (new SCIMException($e->getMessage()))->setCode(400)->setScimType('invalidFilter');
                }
            }
        );

        $totalResults = $resourceObjectsBase->count();

        $resourceObjects = $resourceObjectsBase->with($resourceType->getWithRelations());
        $direction = $request->input('sortOrder') === 'descending' ? 'desc' : 'asc';
        $this->orderPage($resourceObjects, $sortBy, $direction);

        $resources = null;
        if ($request->has('cursor')) {
            if (!$cursorPaginationEnabled) {
                throw (new SCIMException('Cursor pagination is disabled.'))->setCode(400)->setScimType('invalidCursor');
            }
            $cursor = $this->decodeCursor($request->input('cursor'), $resourceObjects);
            $resourceObjects = $resourceObjects->cursorPaginate($count, cursor: $cursor);
            $resources = collect($resourceObjects->items());
        } else {
            // The 1-based index of the first query result. A value less than 1 SHALL be interpreted as 1.
            $startIndex = max(1, intVal($request->input('startIndex', 0)));

            $resourceObjects = $resourceObjects->skip($startIndex - 1)->take($count);
            $resources = $resourceObjects->get();
        }

        [$attributes, $excludedAttributes] = $this->resolveAttributeParameters($request);

        return new ListResponse(
            $resources,
            $startIndex,
            $totalResults,
            $attributes,
            $excludedAttributes,
            $resourceType,
            ($resourceObjects instanceof CursorPaginator) ? $resourceObjects->nextCursor()?->encode() : null,
            ($resourceObjects instanceof CursorPaginator) ? $resourceObjects->previousCursor()?->encode() : null
        );
    }

    private function orderPage(Builder $query, ?string $sort, string $direction): void
    {
        if ($sort !== null) {
            $query->orderBy($sort, $direction);
        }
        $model = $query->getModel();
        $columns = array_column($query->getQuery()->orders ?? [], 'column');
        if (!in_array($model->getKeyName(), $columns, true) && !in_array($model->getQualifiedKeyName(), $columns, true)) {
            $query->orderBy($model->getKeyName(), $sort === null ? 'asc' : $direction);
        }
    }

    private function decodeCursor($encoded, Builder $query): ?Cursor
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        $invalid = (new SCIMException('Invalid cursor', 400))->setScimType('invalidCursor');
        $json = is_string($encoded) ? base64_decode(strtr($encoded, '-_', '+/'), true) : false;
        $parameters = $json ? json_decode($json, true) : null;
        $next = $parameters['_pointsToNextItems'] ?? null;
        if (!is_bool($next)) {
            throw $invalid;
        }
        unset($parameters['_pointsToNextItems']);
        foreach (array_column($query->getQuery()->orders, 'column') as $column) {
            if (!is_scalar($parameters[$column] ?? null)) {
                throw $invalid;
            }
        }
        return new Cursor($parameters, $next);
    }

    private function validateSearch(Request $request): void
    {
        $input = $request->json()->all();
        $schemas = $input['schemas'] ?? null;
        if (!is_array($schemas) || !array_is_list($schemas) || !in_array('urn:ietf:params:scim:api:messages:2.0:SearchRequest', $schemas, true)) {
            throw (new SCIMException('Expected SearchRequest schema', 400))->setScimType('invalidSyntax');
        }
        $request->replace($input);
    }

    private function validateQuery(Request $request): void
    {
        if ($request->has('count')) {
            $count = $request->input('count');
            if ((!is_int($count) && !(is_string($count) && preg_match('/^-?[0-9]+$/D', $count)))
                || ($request->has('cursor') && ($count < 1 || $count > config('scim.pagination.maxPageSize')))) {
                throw (new SCIMException('Invalid page size', 400))->setScimType('invalidCount');
            }
        }
        if ($request->has('filter') && !is_string($request->input('filter'))) {
            throw (new SCIMException('Expected a filter string', 400))->setScimType('invalidFilter');
        }
        if ($request->has('sortBy') && !is_string($request->input('sortBy'))) {
            throw (new SCIMException('Expected a sort path', 400))->setScimType('invalidPath');
        }
    }

    private function sortColumn(ResourceType $type, string $path)
    {
        try {
            return $type->getMapping()->getSortAttributeByPath(ParserParser::parse($path));
        } catch (ParserFilterException | SCIMException $e) {
            throw (new SCIMException('Invalid sort path', 400))->setScimType('invalidPath');
        }
    }

    public function crossResourceSearch(Request $request, PolicyDecisionPoint $pdp, SCIMConfig $config)
    {
        $this->validateSearch($request);

        return $this->runCrossResourceQuery($request, $config, $pdp);
    }

    public function crossResourceIndex(Request $request, PolicyDecisionPoint $pdp, SCIMConfig $config)
    {
        return $this->runCrossResourceQuery($request, $config, $pdp);
    }

    public function search(Request $request, PolicyDecisionPoint $pdp, ResourceType $resourceType)
    {

        $this->validateSearch($request);

        return $this->index($request, $pdp, $resourceType);
    }

    protected function runCrossResourceQuery(Request $request, SCIMConfig $config, PolicyDecisionPoint $pdp): ListResponse
    {
        $this->validateQuery($request);
        if ($request->has('cursor')) {
            throw (new SCIMException('Cursor pagination is not supported for cross-resource search'))->setCode(400)->setScimType('invalidCursor');
        }

        [$attributes, $excludedAttributes] = $this->resolveAttributeParameters($request);

        $count = min(max(0, intVal($request->input('count', config('scim.pagination.defaultPageSize')))), config('scim.pagination.maxPageSize'));
        $startIndex = max(1, intVal($request->input('startIndex', 1)));

        $resourceTypes = $this->resolveResourceTypesForSearch($config);

        foreach ($resourceTypes as $type) {
            if (!static::isAllowed($pdp, $request, PolicyDecisionPoint::OPERATION_GET, [], $type, null)) {
                throw new SCIMException('This is not allowed', 403);
            }
        }
        if (empty($resourceTypes)) {
            return new ListResponse(collect(), $startIndex, 0, $attributes, $excludedAttributes);
        }

        if ($request->filled('sortBy') && count($resourceTypes) > 1) {
            throw (new SCIMException('sortBy is only supported when a single resourceType is requested'))->setCode(400)->setScimType('invalidValue');
        }

        $sortAttribute = null;
        $sortDirection = $request->input('sortOrder') === 'descending' ? 'desc' : 'asc';

        if ($request->filled('sortBy')) {
            $sortAttribute = $this->sortColumn($resourceTypes[0], $request->input('sortBy'));
        }

        $filter = $request->input('filter');

        $resources = collect();
        $offset = $startIndex - 1;
        $remaining = $count;
        $perTypeTotals = [];
        $totalResults = 0;

        $applyFilter = function (Builder $query, ResourceType $resourceType) use ($filter) {
            if ($filter === null) {
                return;
            }

            try {
                Helper::scimFilterToLaravelQuery($resourceType, $query, ParserParser::parseFilter($filter));
            } catch (ParserFilterException $e) {
                throw (new SCIMException($e->getMessage()))->setCode(400)->setScimType('invalidFilter');
            }
        };

        foreach ($resourceTypes as $resourceType) {
            $countQuery = $resourceType->getQuery();
            $applyFilter($countQuery, $resourceType);

            $typeTotal = $countQuery->count();
            $perTypeTotals[] = [$resourceType, $typeTotal];
            $totalResults += $typeTotal;
        }

        foreach ($perTypeTotals as [$resourceType, $typeTotal]) {
            if ($offset >= $typeTotal) {
                $offset -= $typeTotal;
                continue;
            }

            if ($remaining === 0) {
                break;
            }

            $dataQuery = $resourceType->getQuery();
            $applyFilter($dataQuery, $resourceType);

            $dataQuery = $dataQuery->with($resourceType->getWithRelations());

            $this->orderPage($dataQuery, $sortAttribute, $sortDirection);

            if ($offset > 0) {
                $dataQuery = $dataQuery->skip($offset);
            }

            if ($remaining > 0) {
                $dataQuery = $dataQuery->take($remaining);
            }

            $items = $dataQuery->get();

            $offset = 0;
            $remaining -= $items->count();

            foreach ($items as $item) {
                $resources->push(
                    Helper::objectToSCIMArray($item, $resourceType, $attributes, $excludedAttributes)
                );
            }

            if ($remaining <= 0) {
                break;
            }
        }

        return new ListResponse($resources, $startIndex, $totalResults, $attributes, $excludedAttributes);
    }

    protected function resolveResourceTypesForSearch(SCIMConfig $config): array
    {
        $configurations = $config->getConfig();

        if (empty($configurations)) {
            return [];
        }

        $resourceTypes = [];

        foreach ($configurations as $name => $configuration) {
            $resourceTypes[] = new ResourceType($name, $configuration);
        }

        return $resourceTypes;
    }

    protected function respondWithResource(Request $request, ResourceType $resourceType, Model $resourceObject, int $status = 200)
    {
        [$attributes, $excludedAttributes] = $this->resolveAttributeParameters($request);

        return Helper::objectToSCIMResponse(
            $resourceObject,
            $resourceType,
            $attributes,
            $excludedAttributes
        )->setStatusCode($status);
    }

    protected function resolveAttributeParameters(Request $request): array
    {
        $attributes = $this->extractAttributeList($request, 'attributes');
        $excludedAttributes = $this->extractAttributeList($request, 'excludedAttributes');

        if (!empty($attributes)) {
            $attributes = array_values(array_unique(array_merge($attributes, ['id', 'meta', 'schemas'])));
        }

        if (!empty($excludedAttributes)) {
            $excludedAttributes = array_values(array_unique($excludedAttributes));
        }

        return [$attributes, $excludedAttributes];
    }

    private function extractAttributeList(Request $request, string $key): array
    {
        $value = $request->json($key, null);

        if ($value === null) {
            $value = $request->input($key);
        }

        return $this->normalizeAttributeList($value);
    }

    private function normalizeAttributeList($value): array
    {
        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $item) {
                if (!is_string($item)) {
                    continue;
                }

                $trimmed = trim($item);

                if ($trimmed !== '') {
                    $normalized[] = $trimmed;
                }
            }

            return array_values(array_unique($normalized));
        }

        if (is_string($value)) {
            $parts = preg_split('/\s*,\s*/', $value);

            $normalized = array_filter(array_map('trim', $parts), fn($item) => $item !== '');

            return array_values(array_unique($normalized));
        }

        return [];
    }
}
