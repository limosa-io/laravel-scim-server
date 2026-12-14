<?php

namespace ArieTimmerman\Laravel\SCIMServer\Attribute;

use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\Parser\Path;
use Illuminate\Database\Eloquent\Model;

class MutableCollection extends Collection
{
    private ?\WeakMap $pending = null;

    private function ids($value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new SCIMException('Expected a list of members', 400);
        }
        $ids = [];
        foreach ($value as $item) {
            $id = $item['value'] ?? null;
            if ((!is_string($id) && !is_int($id)) || $id === '') {
                throw new SCIMException('Each member requires a value', 400);
            }
            $ids[] = (string) $id;
        }
        return array_unique($ids);
    }

    private function stage(Model $object, array $ids, bool $replace = true): void
    {
        $related = $object->{$this->attribute}()->getRelated()->findMany($ids);
        if (array_diff($ids, $related->modelKeys())) {
            throw new SCIMException("Unknown reference in {$this->attribute}", 400);
        }

        // A replace supersedes all earlier deltas. Otherwise keep the pre-PATCH IDs.
        $this->pending ??= new \WeakMap();
        if ($replace || !isset($this->pending[$object])) {
            $this->pending[$object] = ['original' => $replace ? null : $object->{$this->attribute}->modelKeys()];
        }
        $object->setRelation($this->attribute, $related);
    }

    public function persist(Model $object): void
    {
        if (!isset($this->pending[$object])) {
            return;
        }

        $original = $this->pending[$object]['original'];
        unset($this->pending[$object]);
        $ids = $object->{$this->attribute}->modelKeys();
        $relation = $object->{$this->attribute}();
        if ($original === null) {
            $relation->sync($ids);
        } else {
            $relation->detach(array_diff($original, $ids));
            $relation->syncWithoutDetaching(array_diff($ids, $original));
        }
        $object->load($this->attribute);
    }

    public function add($value, Model &$object)
    {
        $current = $object->{$this->attribute}->modelKeys();
        $this->stage($object, array_unique(array_merge($current, $this->ids($value))), false);
    }

    public function remove($value, Model &$object, ?Path $path = null)
    {
        $filter = $path?->getValuePathFilter();
        if ($filter !== null) {
            $comparison = $filter->getComparisonExpression();
            if ($value !== null || $comparison?->operator !== 'eq' || $comparison->attributePath->attributeNames !== ['value']) {
                throw (new SCIMException('Expected a value equality filter', 400))->setScimType('invalidFilter');
            }
            $ids = [$comparison->compareValue];
        } elseif ($value !== null) {
            $ids = $this->ids($value);
        } else {
            $this->stage($object, []);
            return;
        }
        $this->stage($object, array_diff($object->{$this->attribute}->modelKeys(), $ids), false);
    }

    public function replace($value, Model &$object, ?Path $path = null)
    {
        $this->stage($object, $this->ids($value ?? []));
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
