<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

use ArieTimmerman\Laravel\SCIMServer\Tests\Model\Group;
use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\Events\Patch;
use Illuminate\Support\Facades\Event;

class MembershipTest extends TestCase
{
    private function patchMembers(array ...$operations)
    {
        return $this->patchJson('/scim/v2/Groups/1', [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:PatchOp'],
            'Operations' => $operations,
        ]);
    }

    public function testFailedPatchKeepsOriginalMembership()
    {
        $group = Group::find(1);
        $group->members()->sync([1]);
        $this->patchMembers(
            ['op' => 'add', 'path' => 'members', 'value' => [['value' => '2']]],
            ['op' => 'replace', 'path' => 'members', 'value' => [['value' => '9999']]]
        )->assertStatus(400);
        $this->assertEquals([1], $group->members()->allRelatedIds()->all());
    }

    public function testSequentialChangesAreIsolatedAndVersioned()
    {
        $group = Group::find(1);
        $group->members()->sync([1]);
        $etag = $this->getJson('/scim/v2/Groups/1')->headers->get('ETag');
        $response = $this->patchMembers(
            ['op' => 'replace', 'path' => 'members', 'value' => [['value' => '3']]],
            ['op' => 'add', 'path' => 'members', 'value' => [['value' => '2']]]
        )->assertOk();
        $this->assertEqualsCanonicalizing([2, 3], $group->members()->allRelatedIds()->all());
        $this->assertNotSame($etag, $response->headers->get('ETag'));
        $this->assertSame($response->json('meta.version'), $response->headers->get('ETag'));
        $this->getJson('/scim/v2/Groups/1', ['If-Match' => $etag])->assertStatus(412);
        $group->members()->sync([4]);
        Group::find(2)->save();
        $this->assertEquals([4], $group->members()->allRelatedIds()->all());
    }

    public function testAddingMembersPreservesIndependentChanges()
    {
        $group = Group::find(1);
        $group->members()->sync([1]);
        Group::saved(fn (Group $model) => $model->members()->attach(3));
        $this->patchMembers(['op' => 'add', 'path' => 'members', 'value' => [['value' => '2']]])->assertOk();
        $this->assertEqualsCanonicalizing([1, 2, 3], $group->members()->allRelatedIds()->all());
    }

    public function testFilteredRemoveKeepsOtherMembers()
    {
        $group = Group::find(1);
        $group->members()->sync([1, 2]);
        $this->patchMembers(['op' => 'remove', 'path' => 'members[value eq "1"]'])->assertOk();
        $this->assertEquals([2], $group->members()->allRelatedIds()->all());
    }

    public function testPersistenceFailureRollsBackResourceAndSkipsEvent()
    {
        Event::fake([Patch::class]);
        $group = Group::find(1);
        $group->members()->sync([1]);
        Group::saved(function (Group $model) {
            $model->members()->detach();
            throw new SCIMException('Simulated failure', 500);
        });
        $this->patchMembers(['op' => 'replace', 'path' => 'displayName', 'value' => 'Changed Group'])->assertStatus(500);
        $this->assertSame($group->displayName, $group->fresh()->displayName);
        $this->assertEquals([1], $group->members()->allRelatedIds()->all());
        Event::assertNotDispatched(Patch::class);
    }

    public function testRemoveAll()
    {
        $group = Group::find(1);
        $group->members()->sync([1]);
        $this->patchMembers(['op' => 'remove', 'path' => 'members'])->assertOk();
        $this->assertSame(0, $group->members()->count());
    }
}
