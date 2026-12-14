<?php

namespace ArieTimmerman\Laravel\SCIMServer;

use ArieTimmerman\Laravel\SCIMServer\Attribute\Complex;
use ArieTimmerman\Laravel\SCIMServer\Attribute\IdBasedMutableCollection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ResourceType
{
    protected $configuration = null;

    protected $name = null;

    public function __construct($name, $configuration)
    {
        $this->name = $name;
        $this->configuration = $configuration;
    }

    public function getConfiguration()
    {
        return $this->configuration;
    }

    public function getMapping(): Complex
    {
        return $this->configuration['map'];
    }

    public function getName()
    {
        return $this->name;
    }

    public function getSchema()
    {
        return $this->getMapping()->getSchemas();
    }

    public function getClass()
    {
        return $this->configuration['class'];
    }

    public function getFactory()
    {
        return $this->configuration['factory'] ?? function () {
            $class = $this->getClass();

            return new $class();
        };
    }

    public function getQuery(): Builder
    {
        $query = Arr::get($this->configuration, 'query');
        return $query === null ? $this->getClass()::query() : clone $query;
    }

    public function getValidations()
    {
        return $this->getMapping()->getValidations();
    }

    public function getWithRelations()
    {
        return $this->configuration['withRelations'] ?? [];
    }

    public function exclusionKeys(array $excluded): array
    {
        if (!$excluded) {
            return [];
        }
        $schema = $this->getMapping()->getDefaultSchema();
        return array_map(static fn ($key) => str_starts_with($key, 'urn:') || in_array(explode('.', $key)[0], ['schemas', 'meta', 'id'], true)
            ? $key : $schema . ':' . $key, $excluded);
    }

    /** Single resources can defer loading until serialization. Lists should still eager load selected relations. */
    public function relationsForRead(?array $attributes = null, array $excluded = []): array
    {
        $relations = $this->getWithRelations();
        foreach ($this->getMapping()->mutableRelations() as $collection) {
            if ($collection instanceof IdBasedMutableCollection
                && ($attributes === null || !$collection->selected($attributes, $this->exclusionKeys($excluded)))) {
                $name = $collection->getRelationshipName();
                $relations = array_filter($relations, static fn ($value) => $value !== $name);
            }
        }
        return $relations;
    }

    public function preloadVersions(array $models, array $excluded): void
    {
        if (in_array('meta', $excluded, true) || in_array('meta.version', $excluded, true)) {
            return;
        }
        foreach ($this->getMapping()->mutableRelations() as $collection) {
            if ($collection instanceof IdBasedMutableCollection) {
                $collection->preloadVersionIds($models);
            }
        }
    }

    public static function user()
    {
        return new ResourceType('Users', resolve(SCIMConfig::class)->getUserConfig());
    }
}
