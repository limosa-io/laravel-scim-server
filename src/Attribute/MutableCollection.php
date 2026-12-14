<?php

namespace ArieTimmerman\Laravel\SCIMServer\Attribute;

use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\Parser\Path;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

class MutableCollection extends Collection
{
    /** @var \WeakMap<Model, array|true> Original IDs for edits, true for a full replacement. */
    private ?\WeakMap $pending = null;

    public function add($value, Model &$object)
    {
        $members = $object->{$this->attribute}->merge($this->members($object, $value));
        $this->stage($object, $members);
    }

    public function remove($value, Model &$object, ?Path $path = null)
    {
        $ids = $this->removalIds($value, $path);
        if ($ids === null) {
            $this->replace([], $object);
            return;
        }

        $this->stage($object, $object->{$this->attribute}->except($ids));
    }

    protected function removalIds($value, ?Path $path): ?array
    {
        $filter = $path?->getValuePathFilter();
        if ($filter !== null) {
            $comparison = $filter->getComparisonExpression();
            if ($value !== null || $comparison?->operator !== 'eq' || $comparison->attributePath->attributeNames !== ['value']) {
                throw (new SCIMException('Expected a value equality filter', 400))->setScimType('invalidFilter');
            }
            return $this->ids([['value' => $comparison->compareValue]]);
        }
        return $value === null ? null : $this->ids($value);
    }

    public function replace($value, Model &$object, ?Path $path = null)
    {
        $this->stage($object, $this->members($object, $value ?? []), true);
    }

    protected function ids($value): array
    {
        throw_unless(is_array($value) && array_is_list($value), SCIMException::class, 'Expected a list of members', 400);
        return array_map(static function ($item) {
            $id = $item['value'] ?? null;
            $valid = is_int($id) || (is_string($id) && $id !== '');
            throw_unless($valid, SCIMException::class, 'Each member requires a value', 400);
            return $id;
        }, $value);
    }

    private function members(Model $object, $value): EloquentCollection
    {
        $ids = $this->ids($value);
        $members = $object->{$this->attribute}()->getRelated()->findMany($ids);
        throw_if(array_diff($ids, $members->modelKeys()), SCIMException::class, "Unknown reference in {$this->attribute}", 400);
        return $members;
    }

    private function stage(Model $object, EloquentCollection $members, bool $replace = false): void
    {
        $this->pending ??= new \WeakMap();
        if ($replace || !isset($this->pending[$object])) {
            $this->pending[$object] = $replace ? true : $object->{$this->attribute}->modelKeys();
        }
        $object->setRelation($this->attribute, $members);
    }

    public function persist(Model $object): void
    {
        if (!isset($this->pending[$object])) {
            return;
        }
        $original = $this->pending[$object];
        unset($this->pending[$object]);
        $ids = $object->{$this->attribute}->modelKeys();
        $relation = $object->{$this->attribute}();
        if ($original === true) {
            $relation->sync($ids);
        } else {
            $relation->detach(array_diff($original, $ids));
            $relation->syncWithoutDetaching(array_diff($ids, $original));
        }

        $object->load($this->attribute);
    }

    public function patch($operation, $value, Model &$object, ?Path $path = null)
    {
        if ($path?->getAttributePathAttributes() || ($path?->getValuePathFilter() && $operation !== 'remove')) {
            throw (new SCIMException('Unsupported collection path', 400))->setScimType('invalidPath');
        }
        if ($operation == 'add') {
            $this->add($value, $object);
        } elseif ($operation == 'remove') {
            $this->remove($value, $object, $path);
        } elseif ($operation == 'replace') {
            $this->replace($value, $object, $path);
        } else {
            throw new SCIMException('Operation not supported: ' . $operation);
        }
    }
}
