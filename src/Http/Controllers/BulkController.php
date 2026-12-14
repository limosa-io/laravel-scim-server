<?php

namespace ArieTimmerman\Laravel\SCIMServer\Http\Controllers;

use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\SCIMConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class BulkController extends Controller
{

    const MAX_PAYLOAD_SIZE = 1048576;
    const MAX_OPERATIONS = 10;

    /**
     * Process SCIM BULK requests.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function processBulkRequest(Request $request)
    {

        $originalRequest = $request;

        // get the content size in bytes from raw content (not entirely accurate, but good enough for now)
        $contentSize = mb_strlen($originalRequest->getContent(), '8bit');

        if($contentSize > static::MAX_PAYLOAD_SIZE){
            throw (new SCIMException('Payload too large!'))->setCode(413)->setScimType('tooLarge');
        }

        $validator = Validator::make($originalRequest->input(), [
            'schemas' => 'required|array',
            'schemas.*' => 'required|string|in:urn:ietf:params:scim:api:messages:2.0:BulkRequest',
            'failOnErrors' => 'nullable|int',
            'Operations' => 'required|array',
            'Operations.*.method' => 'required|string|in:POST,PUT,PATCH,DELETE',
            'Operations.*.path' => 'required|string',
            'Operations.*.bulkId' => 'sometimes|required|string|distinct:strict|regex:~^[^/?#\s]+$~D',
            'Operations.*.data' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            $e = $validator->errors();

            throw (new SCIMException('Invalid data!'))->setCode(400)->setScimType('invalidSyntax')->setErrors($e);
        }

        $operations = $originalRequest->input('Operations');

        if(count($operations) > static::MAX_OPERATIONS){
            throw (new SCIMException('Too many operations!'))->setCode(413)->setScimType('tooLarge');
        }

        $bulkIdMapping = [];
        $responses = [];
        $errorCount = 0;

        $failOnErrors = $originalRequest->input('failOnErrors');
        $failOnErrors = is_numeric($failOnErrors) ? (int)$failOnErrors : null;

        if ($failOnErrors !== null && $failOnErrors < 1) {
            $failOnErrors = null;
        }

        // Remove everything till the last occurence of Bulk, e.g. /scim/v2/Bulk should become /scim/v2/
        $prefix = substr($originalRequest->path(), 0, strrpos($originalRequest->path(), '/Bulk'));

        $this->validateOperations($operations);

        foreach ($operations as $index => $operation) {
            $method = $operation['method'];
            $bulkId = $operation['bulkId'] ?? null;
            try {
                $response = $this->dispatchOperation($originalRequest, $prefix, $operation, $bulkIdMapping);
            } catch (SCIMException $e) {
                $response = $e->render($originalRequest);
            }
            $responseData = json_decode($response->getContent());
            if ($response->isSuccessful() && $bulkId !== null && isset($responseData->id)) {
                $bulkIdMapping['bulkId:' . $bulkId] = (string) $responseData->id;
            }

            $status = $response->getStatusCode();

            if ($status >= 400) {
                $errorCount++;
            }

            $responses[] = array_filter([
                "location" => $responseData?->meta?->location ?? null,
                "method" => $method,
                "bulkId" => $bulkId,
                "version" => $responseData?->meta?->version ?? null,
                "status" => $status,
                "response" => $status >= 400 ? $responseData : null,
            ], fn ($value) => $value !== null);

            if ($failOnErrors !== null && $errorCount >= $failOnErrors) {
                $remaining = array_slice($operations, $index + 1);

                foreach ($remaining as $remainingOperation) {
                    $responses[] = array_filter([
                        'method' => $remainingOperation['method'],
                        'bulkId' => $remainingOperation['bulkId'] ?? null,
                        'status' => 424,
                        'response' => [
                            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'],
                            'scimType' => 'cancelled',
                            'detail' => 'Operation cancelled because failOnErrors threshold was reached.',
                        ],
                    ], fn ($value) => $value !== null);
                }

                break;
            }
        }

        // Return a response indicating the successful processing of the SCIM BULK request
        return response()->json(
            [
                'schemas' => ['urn:ietf:params:scim:api:messages:2.0:BulkResponse'],
                'Operations' => $responses,
            ],
            200,
            ['Content-Type' => 'application/scim+json']
        );
    }

    private function validateOperations(array $operations): void
    {
        if (!array_is_list($operations)) {
            throw (new SCIMException('Expected an Operations list', 400))->setScimType('invalidSyntax');
        }
        $types = resolve(SCIMConfig::class)->getConfig();
        foreach ($operations as $operation) {
            $method = $operation['method'];
            $path = explode('?', $operation['path'], 2)[0];
            $parts = explode('/', $path);
            if ($parts[0] !== '' || !isset($types[$parts[1] ?? ''])
                || count($parts) !== ($method === 'POST' ? 2 : 3)
                || ($method !== 'POST' && !preg_match('~^(?!\.{1,2}$)[^/?#\s]+$~D', rawurldecode($parts[2])))) {
                throw (new SCIMException('Invalid operation path', 400))->setScimType('invalidPath');
            }
            if ($method !== 'DELETE' && (!isset($operation['data']) || array_is_list($operation['data']))) {
                throw (new SCIMException('Expected an operation data object', 400))->setScimType('invalidSyntax');
            }
        }
    }

    private function resolveReference($value, array $mapping)
    {
        if (!is_string($value) || !preg_match('~^bulkId:[^/?#\s]+$~D', $value)) {
            return $value;
        }
        return $mapping[$value] ?? throw new SCIMException('Unresolved bulkId reference', 400);
    }

    private function dispatchOperation(Request $original, string $prefix, array $operation, array $mapping)
    {
        $data = $operation['data'] ?? [];
        array_walk_recursive($data, function (&$value) use ($mapping) {
            $value = $this->resolveReference($value, $mapping);
        });
        $parts = explode('?', $operation['path'], 2);
        $segments = explode('/', $parts[0]);
        if (isset($segments[2])) {
            $segments[2] = rawurlencode($this->resolveReference(rawurldecode($segments[2]), $mapping));
        }
        $path = implode('/', $segments) . (isset($parts[1]) ? '?' . $parts[1] : '');
        $request = Request::create(
            $prefix . $path,
            $operation['method'],
            cookies: $original->cookies->all(),
            server: array_replace($original->server->all(), [
                'HTTP_AUTHORIZATION' => $original->header('Authorization'),
                'CONTENT_TYPE' => 'application/scim+json',
                'HTTP_ACCEPT' => 'application/scim+json',
            ]),
            content: json_encode($data, JSON_THROW_ON_ERROR)
        );
        $request->setUserResolver($original->getUserResolver());

        try {
            return app()->handle($request);
        } finally {
            app()->instance('request', $original);
        }
    }
}
