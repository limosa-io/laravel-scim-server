<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

use ArieTimmerman\Laravel\SCIMServer\PolicyDecisionPoint;
use ArieTimmerman\Laravel\SCIMServer\RouteProvider;
use ArieTimmerman\Laravel\SCIMServer\Tests\Model\Group;
use ArieTimmerman\Laravel\SCIMServer\Tests\Model\User;

class PolicyTest extends TestCase
{
    public function testDeniedRequestsLeaveResourcesIntact()
    {
        $policy = new class extends PolicyDecisionPoint {
            public array $calls = [];

            public function isAllowed($request, $operation, array $attributes, $resourceType, $resourceObject, $isMe = false)
            {
                $this->calls[$operation] = [$resourceObject, $isMe];
                return false;
            }
        };
        $this->app->instance(PolicyDecisionPoint::class, $policy);
        $group = Group::find(1);
        $group->members()->sync([1]);
        $this->getJson('/scim/v2/Groups/1')->assertForbidden();
        $this->getJson('/scim/v2/Groups')->assertForbidden();
        $this->postJson('/scim/v2/.search', [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:SearchRequest'],
        ])->assertForbidden();
        $this->patchJson('/scim/v2/Groups/1', [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:PatchOp'],
            'Operations' => [['op' => 'remove', 'path' => 'members']],
        ])->assertForbidden();
        $this->putJson('/scim/v2/Groups/1', [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:Group'],
            'displayName' => 'Denied Group', 'members' => [['value' => '2']],
        ])->assertForbidden();
        $this->assertSame($group->displayName, $group->fresh()->displayName);
        $this->deleteJson('/scim/v2/Groups/1')->assertForbidden();
        $this->assertEquals([1], $group->members()->allRelatedIds()->all());
        $this->assertNotNull($group->fresh());
        foreach (['PUT', 'PATCH'] as $operation) {
            [$original, $isMe] = $policy->calls[$operation];
            $this->assertFalse($isMe);
            $this->assertTrue($group->is($original));
            $this->assertSame($group->displayName, $original->displayName);
            $this->assertEquals([1], $original->members->modelKeys());
        }

        RouteProvider::meRoutes();
        $this->actingAs(User::find(1))->getJson('/scim/v2/Me')->assertForbidden();
        [$user, $isMe] = $policy->calls['GET'];
        $this->assertTrue($isMe);
        $this->assertSame(1, $user->getKey());
    }

    public function testFailureLogsOmitRequestAndExceptionDetails()
    {
        $log = \Illuminate\Support\Facades\Log::spy();
        $this->postJson('/scim/v2/Users', ['password' => 'private-test-value'])->assertStatus(400);
        $log->shouldHaveReceived('debug')->once()->with('SCIM request failed', [
            'status' => 400, 'scimType' => 'invalidValue',
        ]);
    }

    public function testMeWithLaravelAuthentication()
    {
        RouteProvider::meRoutes();
        $this->getJson('/scim/v2/Me')->assertUnauthorized();
        $this->actingAs(User::find(1))->getJson('/scim/v2/Me')->assertOk()->assertJson(['id' => '1']);
    }
}
