<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

use ArieTimmerman\Laravel\SCIMServer\Attribute\IdBasedMutableCollection;
use ArieTimmerman\Laravel\SCIMServer\Events\Patch;
use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\PolicyDecisionPoint;
use ArieTimmerman\Laravel\SCIMServer\SCIM\Schema;
use ArieTimmerman\Laravel\SCIMServer\SCIMConfig;
use ArieTimmerman\Laravel\SCIMServer\Tests\Model\Group;
use ArieTimmerman\Laravel\SCIMServer\Tests\Model\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class GroupPerformanceTest extends TestCase
{
    private const URL = '/scim/v2/Groups/1?excludedAttributes=members';
    private int $hydrated = 0;
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Group::find(1)->members()->sync([1, 2]);
        $this->app->instance(SCIMConfig::class, new class extends SCIMConfig {
            public bool $hidden = false;
            public bool $custom = false;

            public function getGroupConfig()
            {
                $config = parent::getGroupConfig();
                $members = $config['map']->getSubNode('members')->setChunkSize(2);
                if ($this->hidden) {
                    $members->setReturned('never');
                }
                if ($this->custom) {
                    $members->getSubNode('value')->ensure('required', 'integer', 'max:3');
                }
                return $config;
            }
        });
        User::retrieved(function () { $this->hydrated++; });
        DB::listen(function ($query) {
            $this->queries[] = $query->sql;
        });
    }

    private function patchGroup(array ...$operations)
    {
        return $this->patchJson(self::URL, [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:PatchOp'],
            'Operations' => $operations,
        ]);
    }

    private function members(array $ids): array
    {
        return array_map(fn ($id) => ['value' => $id], $ids);
    }

    public function testCreateBatchesReferencesAndInsertsOncePerChunk()
    {
        $response = $this->postJson('/scim/v2/Groups?excludedAttributes=members', [
            'schemas' => [Schema::SCHEMA_GROUP], 'displayName' => 'Large group',
            'members' => $this->members([1, 2, 3, 4, '1', 5]),
        ])->assertCreated();
        $this->assertCount(3, preg_grep('/^select .* from "users" where .* in /i', $this->queries));
        $this->assertCount(3, preg_grep('/^insert into "group_user"/i', $this->queries));
        $this->assertSame(0, $this->hydrated);
        $this->assertArrayNotHasKey('members', $response->json([Schema::SCHEMA_GROUP]));
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 5], Group::find($response->json('id'))->members()->allRelatedIds()->all());
    }

    public function testReplacementDiffAndIncrementalOperations()
    {
        $this->putJson(self::URL, [
            'schemas' => [Schema::SCHEMA_GROUP], 'displayName' => 'Renamed group',
            'members' => $this->members([2, 3, 4, 5]),
        ])->assertOk();
        $this->assertCount(1, preg_grep('/^delete from "group_user"/i', $this->queries));
        $this->assertCount(2, preg_grep('/^insert into "group_user"/i', $this->queries));
        $this->assertEqualsCanonicalizing([2, 3, 4, 5], Group::find(1)->members()->allRelatedIds()->all());

        $this->queries = [];
        $this->patchGroup(
            ['op' => 'add', 'path' => 'members', 'value' => $this->members([2, '2'])],
            ['op' => 'remove', 'path' => 'members[value eq "4"]'],
            ['op' => 'add', 'path' => 'members', 'value' => $this->members([4])],
        )->assertOk();
        $this->assertEmpty(preg_grep('/^(delete|insert|update).*group_user/i', $this->queries));
        $this->assertSame(0, $this->hydrated);
    }

    public function testInvalidLastChunkAndInvalidShapesAreAtomic()
    {
        foreach ([$this->members([3, 4, 9999]), [['value' => null]], [['value' => []]], ['value' => 1]] as $bad) {
            $this->patchGroup(
                ['op' => 'replace', 'path' => 'displayName', 'value' => 'Changed'],
                ['op' => 'replace', 'path' => 'members', 'value' => $bad],
            )->assertStatus(400);
        }
        $this->assertSame('Boundary Group', Group::find(1)->displayName);
        $this->assertEqualsCanonicalizing([1, 2], Group::find(1)->members()->allRelatedIds()->all());
        $this->assertSame(0, $this->hydrated);
    }

    public function testLaterInsertFailureRollsBackEarlierBatchesAndGroupChanges()
    {
        $inserts = 0;
        DB::listen(function ($query) use (&$inserts) {
            if (str_starts_with($query->sql, 'insert into "group_user"') && ++$inserts === 2) {
                throw new SCIMException('Simulated batch failure', 500);
            }
        });
        Event::fake([Patch::class]);
        $this->patchGroup(
            ['op' => 'replace', 'path' => 'displayName', 'value' => 'Changed'],
            ['op' => 'replace', 'path' => 'members', 'value' => $this->members([3, 4, 5])],
        )->assertStatus(500);
        $this->assertSame(2, $inserts);
        $this->assertSame('Boundary Group', Group::find(1)->displayName);
        $this->assertEqualsCanonicalizing([1, 2], Group::find(1)->members()->allRelatedIds()->all());
        Event::assertNotDispatched(Patch::class);
    }

    public function testExplicitRelationshipNameAndSequentialReplacements()
    {
        $group = Group::find(1);
        $collection = (new IdBasedMutableCollection('assignees', 'members'))->setChunkSize(2);
        $collection->add($this->members([6]), $group);
        $collection->replace($this->members([3, 4, 5]), $group);
        $collection->remove($this->members([3]), $group);
        $collection->persist($group);
        $this->assertEqualsCanonicalizing([4, 5], $group->members()->allRelatedIds()->all());
        $collection->replace([], $group);
        $collection->persist($group);
        $this->assertSame([], $group->members()->allRelatedIds()->all());
        $this->assertSame(0, $this->hydrated);
    }

    public function testExcludedMembersStillVersionTheGroup()
    {
        $etag = $this->getJson(self::URL)->assertOk()->headers->get('ETag');
        $this->getJson('/scim/v2/Groups/1?attributes=displayName')->assertHeader('ETag', $etag);
        $this->getJson('/scim/v2/Groups/1?excludedAttributes=' . Schema::SCHEMA_GROUP . ':members')->assertHeader('ETag', $etag);
        $this->queries = [];
        $list = $this->getJson('/scim/v2/Groups?excludedAttributes=members&count=10')->assertOk();
        $this->assertSame($etag, $list->json('Resources.0.meta.version'));
        $this->assertCount(1, preg_grep('/group_user/i', $this->queries));
        $this->postJson('/scim/v2/Groups/.search', [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:SearchRequest'],
            'excludedAttributes' => ['members'],
        ])->assertOk();
        $updated = $this->patchGroup(['op' => 'add', 'path' => 'members', 'value' => $this->members([3])])->assertOk();
        $this->assertNotSame($etag, $updated->json('meta.version'));
        $this->getJson(self::URL, ['If-Match' => $etag])->assertStatus(412);
        $this->assertSame(0, $this->hydrated);

        $full = $this->getJson('/scim/v2/Groups/1?attributes=members')->assertOk();
        $this->assertSame($updated->json('meta.version'), $full->headers->get('ETag'));
        $this->assertCount(3, $full->json([Schema::SCHEMA_GROUP])['members']);
    }

    public function testNeverReturnedAndCustomValidation()
    {
        $config = resolve(SCIMConfig::class);
        $config->hidden = true;
        $result = $this->getJson('/scim/v2/Groups/1')->assertOk();
        $this->assertArrayNotHasKey('members', $result->json([Schema::SCHEMA_GROUP]));
        $this->getJson('/scim/v2/Groups?attributes=members')->assertOk();
        $this->assertSame(0, $this->hydrated);

        $config->custom = true;
        $this->patchGroup(['op' => 'add', 'path' => 'members', 'value' => $this->members([4])])->assertStatus(400);
        $this->assertEqualsCanonicalizing([1, 2], Group::find(1)->members()->allRelatedIds()->all());
    }

    public function testPolicySeesProposedMembersAndListenerGetsOriginalSnapshot()
    {
        $policy = new class extends PolicyDecisionPoint {
            public array $attributes;

            public function isAllowed($request, $operation, array $attributes, $resourceType, $resourceObject, $isMe = false)
            {
                $this->attributes = $attributes;
                return true;
            }
        };
        $this->app->instance(PolicyDecisionPoint::class, $policy);
        Event::listen(Patch::class, function ($event) use (&$snapshot) {
            $snapshot = $event->oldObjectArray;
        });
        $this->patchGroup(
            ['op' => 'remove', 'path' => 'members[value eq "1"]'],
            ['op' => 'add', 'path' => 'members', 'value' => $this->members([3])],
        )->assertOk();
        $this->assertEqualsCanonicalizing([1, 2], array_column($snapshot[Schema::SCHEMA_GROUP]['members'], 'value'));
        $this->assertEqualsCanonicalizing([2, 3], array_column($policy->attributes[Schema::SCHEMA_GROUP . ':members'], 'value'));
    }
}
