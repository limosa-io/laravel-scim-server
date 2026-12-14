<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

use ArieTimmerman\Laravel\SCIMServer\Tests\Model\Group;

class BulkTest extends TestCase
{
    private function bulk(array $operations, int $threshold = 0)
    {
        return $this->postJson('/scim/v2/Bulk', [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:BulkRequest'],
            'Operations' => $operations,
            'failOnErrors' => $threshold,
        ]);
    }

    private function createGroup(string $id, string $name): array
    {
        return [
            'method' => 'POST', 'path' => '/Groups', 'bulkId' => $id,
            'data' => ['schemas' => ['urn:ietf:params:scim:schemas:core:2.0:Group'], 'displayName' => $name],
        ];
    }

    public function testMalformedOperationsRejectedBeforeDispatch()
    {
        $first = $this->createGroup('a', 'Uncommitted Group');
        foreach ([
            ['method' => 'POST'], ['method' => 'PUT', 'path' => '/Groups/1'], $first,
            ['method' => 'DELETE', 'path' => '/Groups/1/extra'],
            ['method' => 'DELETE', 'path' => '/Groups/a%2Fb'],
        ] as $invalid) {
            $this->bulk([$first, $invalid])->assertStatus(400);
            $this->assertFalse(Group::where('displayName', 'Uncommitted Group')->exists());
        }
    }

    public function testExactReferencesAndIndependentFailures()
    {
        $response = $this->bulk([
            $this->createGroup('a', 'First Group'),
            $this->createGroup('ab', 'Text containing bulkId:a'),
            ['method' => 'DELETE', 'path' => '/Groups/bulkId:missing'],
            ['method' => 'DELETE', 'path' => '/Groups/bulkId%3Aab?ignored=bulkId:missing'],
        ])->assertOk();
        $this->assertSame([201, 201, 400, 204], array_column($response->json('Operations'), 'status'));
        $this->assertTrue(Group::where('displayName', 'First Group')->exists());
        $this->assertSame(101, Group::count());
    }

    public function testNestedReferencesAndCancellation()
    {
        $response = $this->bulk([
            ['method' => 'POST', 'path' => '/Users', 'bulkId' => 'u', 'data' => [
                'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'],
                'userName' => 'bulkUser', 'password' => 'password',
                'emails' => [['type' => 'work', 'value' => 'bulk@example.test']],
            ]],
            $this->createGroup('g', 'bulkId:u remains literal'),
            ['method' => 'PATCH', 'path' => '/Groups/bulkId:g', 'data' => [
                'schemas' => ['urn:ietf:params:scim:api:messages:2.0:PatchOp'],
                'Operations' => [['op' => 'add', 'path' => 'members', 'value' => [['value' => 'bulkId:u']]]],
            ]],
            ['method' => 'DELETE', 'path' => '/Groups/bulkId:missing'],
            ['method' => 'DELETE', 'path' => '/Groups/bulkId:g'],
        ], 1)->assertOk();
        $this->assertSame([201, 201, 200, 400, 424], array_column($response->json('Operations'), 'status'));
        $this->assertSame('bulkUser', Group::where('displayName', 'bulkId:u remains literal')->firstOrFail()->members()->firstOrFail()->name);
    }
}
