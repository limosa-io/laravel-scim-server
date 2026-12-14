<?php

namespace ArieTimmerman\Laravel\SCIMServer\Attribute;

use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\Parser\Path;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A many-to-many relationship whose SCIM value is the related primary key. */
class IdBasedMutableCollection extends MutableCollection
{
    private int $chunkSize = 1000;

    /** @var \WeakMap<Model, MembershipChanges> */
    private ?\WeakMap $changes = null;

    /** @var \WeakMap<Model, array> IDs for the next serialization of a list page. */
    private ?\WeakMap $pageIds = null;

    public function setChunkSize(int $size): static
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('Chunk size must be positive.');
        }
        $this->chunkSize = $size;
        return $this;
    }

    private function relation(Model $object): BelongsToMany
    {
        return $object->{$this->attribute}();
    }

    /** These rules are already enforced by ids() and the reference lookups. */
    public function usesStandardRules(): bool
    {
        $key = addcslashes($this->getFullKey(), '.');
        $rules = $this->getValidations();
        $value = $rules[$key . '.*.value'] ?? [];
        unset($rules[$key . '.*.value']);
        return in_array($value, [[], ['required'], ['sometimes']], true)
            && ($rules === [] || $rules === [$key => ['nullable', 'array']]);
    }

    /** Validation and policy checks must see the proposed values even for hidden collections. */
    public function validationValues(Model $object): array
    {
        $this->materialize($object);
        $copy = clone $this;
        foreach ($this->subAttributes as $index => $attribute) {
            $copy->subAttributes[$index] = (clone $attribute)->setReturned('default');
        }
        return $copy->doRead($object);
    }

    public function add($value, Model &$object)
    {
        $this->stageIds($object, $this->ids($value), 'add');
    }

    public function replace($value, Model &$object, ?Path $path = null)
    {
        $this->stageIds($object, $this->ids($value ?? []), 'replace');
    }

    public function remove($value, Model &$object, ?Path $path = null)
    {
        $ids = $this->removalIds($value, $path);
        $this->stageIds($object, $ids ?? [], $ids === null ? 'replace' : 'remove');
    }

    private function stageIds(Model $object, array $ids, string $operation): void
    {
        $this->changes ??= new \WeakMap();
        if ($operation === 'replace' || !isset($this->changes[$object])) {
            $this->changes[$object] = new MembershipChanges($operation === 'replace');
        }

        $changes = $this->changes[$object];
        $related = $this->relation($object)->getRelated();
        $key = $related->getQualifiedKeyName();
        foreach (array_chunk(array_unique($ids, SORT_STRING), $this->chunkSize) as $chunk) {
            try {
                $found = $related->newQuery()->whereIn($key, $chunk)->toBase()->pluck($key)->all();
            } catch (QueryException $error) {
                // PostgreSQL rejects malformed UUIDs and out-of-range integers before comparison.
                if (!in_array($error->getCode(), ['22P02', '22003'], true)) {
                    throw $error;
                }
                throw new SCIMException("Invalid reference in {$this->attribute}", 400);
            }
            if ($operation !== 'remove' && array_diff($chunk, $found)) {
                throw new SCIMException("Unknown reference in {$this->attribute}", 400);
            }

            // Only use exact matches, even when the database coerces input to a numeric key.
            $changes->record(array_intersect($found, $chunk), $operation === 'remove');
        }
    }

    /** Fetch version inputs for a page in one scoped query when members are omitted. */
    public function preloadVersionIds(array $objects): void
    {
        $first = $objects[0] ?? null;
        if (!$first || $first->relationLoaded($this->attribute) || method_exists($first, 'getSCIMVersion')) {
            return;
        }

        $relation = BelongsToMany::noConstraints(fn () => $this->relation($first));
        $relation->addEagerConstraints($objects);
        $query = $relation->getQuery()->toBase()->select([
            $relation->getQualifiedForeignPivotKeyName() . ' as owner_id',
            $relation->getRelated()->getQualifiedKeyName() . ' as member_id',
        ]);
        $byOwner = [];
        foreach ($query->cursor() as $row) {
            $byOwner[$row->owner_id][] = $row->member_id;
        }

        $this->pageIds = new \WeakMap();
        foreach ($objects as $object) {
            $this->pageIds[$object] = $byOwner[$object->{$relation->getParentKeyName()}] ?? [];
        }
    }

    /** Keep the relation's scopes and key types when calculating the resource version. */
    public function versionIds(Model $object): array
    {
        if ($object->relationLoaded($this->attribute)) {
            return $object->getRelation($this->attribute)->modelKeys();
        }
        $relation = $this->relation($object);
        $related = $relation->getRelated();
        $ids = $this->pageIds[$object] ?? $relation->getQuery()->toBase()->pluck($related->getQualifiedKeyName())->all();
        if (isset($this->pageIds[$object])) {
            unset($this->pageIds[$object]);
        }
        return match ($related->getKeyType()) {
            'int', 'integer' => array_map('intval', $ids),
            default => array_map('strval', $ids),
        };
    }

    /** Custom rules and policies may require the entire proposed relation before save. */
    private function materialize(Model $object): void
    {
        if (!isset($this->changes[$object])) {
            $object->loadMissing($this->attribute);
            return;
        }
        $changes = $this->changes[$object];
        $ids = $changes->proposedIds($changes->replace ? [] : $this->versionIds($object));
        $related = $this->relation($object)->getRelated();
        $members = $related->newCollection();
        foreach (array_chunk($ids, $this->chunkSize) as $chunk) {
            $members->push(...$related->newQuery()->findMany($chunk)->all());
        }
        $object->setRelation($this->attribute, $members);
    }

    public function persist(Model $object): void
    {
        if (!isset($this->changes[$object])) {
            return;
        }

        $changes = $this->changes[$object];
        $add = $changes->add;
        $remove = $changes->remove;
        unset($this->changes[$object]);
        $relation = $this->relation($object);
        $key = $relation->getRelatedPivotKeyName();

        // Check the pivot after save, including independent changes made by model observers.
        if ($changes->replace && !$add) {
            $relation->detach();
            $object->unsetRelation($this->attribute);
            return;
        }

        if ($changes->replace) {
            $current = $relation->newPivotQuery()->pluck($key)->all();
            $remove = array_diff($current, $add);
            $add = array_diff_key($add, array_flip($current));
        } else {
            foreach (array_chunk($add, $this->chunkSize) as $chunk) {
                $existing = $relation->newPivotQuery()->whereIn($key, $chunk)->pluck($key);
                foreach ($existing as $id) {
                    unset($add[$id]);
                }
            }
        }

        foreach (array_chunk($remove, $this->chunkSize) as $chunk) {
            $relation->detach($chunk, false);
        }
        foreach (array_chunk($add, $this->chunkSize) as $chunk) {
            $relation->attach($chunk, [], false);
        }
        if ($remove || $add) {
            $relation->touchIfTouching();
        }
        $object->unsetRelation($this->attribute);
    }
}
