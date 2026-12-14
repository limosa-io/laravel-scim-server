<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

use ArieTimmerman\Laravel\SCIMServer\Tests\Model\Group;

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

    public function testRemoveAll()
    {
        $group = Group::find(1);
        $group->members()->sync([1]);
        $this->patchMembers(['op' => 'remove', 'path' => 'members'])->assertOk();
        $this->assertSame(0, $group->members()->count());
    }
}
