<?php

namespace ArieTimmerman\Laravel\SCIMServer\Attribute;

/** @internal Ordered PATCH operations reduced to disjoint sets keyed by member ID. */
final class MembershipChanges
{
    public array $add = [];
    public array $remove = [];

    public function __construct(public bool $replace)
    {
    }

    public function record(array $ids, bool $removing): void
    {
        foreach ($ids as $id) {
            if ($removing) {
                unset($this->add[$id]);
                $this->remove[$id] = $id;
            } else {
                unset($this->remove[$id]);
                $this->add[$id] = $id;
            }
        }
    }

    public function proposedIds(array $existing): array
    {
        return array_keys($this->add + array_diff_key(array_flip($existing), $this->remove));
    }
}
