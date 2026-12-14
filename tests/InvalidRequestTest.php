<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

class InvalidRequestTest extends TestCase
{
    public function testMalformedPatch()
    {
        $base = ['schemas' => ['urn:ietf:params:scim:api:messages:2.0:PatchOp']];
        foreach ([[], $base, $base + ['Operations' => []], $base + ['Operations' => [['op' => 'add']]]] as $body) {
            $this->patchJson('/scim/v2/Groups/1', $body)->assertStatus(400)->assertJsonPath('scimType', 'invalidSyntax');
        }
        $this->patchJson('/scim/v2/Users/1', $base + [
            'Operations' => [['op' => 'replace', 'path' => 'emails', 'value' => []]],
        ])->assertStatus(400);
        foreach (['bad[', 'unknown', ['members']] as $path) {
            $this->patchJson('/scim/v2/Groups/1', $base + [
                'Operations' => [['op' => 'remove', 'path' => $path]],
            ])->assertStatus(400)->assertJsonPath('scimType', 'invalidPath');
        }
    }

    public function testMalformedSearch()
    {
        foreach (['/scim/v2', '/scim/v2/Users'] as $path) {
            $this->postJson($path.'/.search', ['schemas' => 'wrong'])->assertStatus(400)->assertJsonPath('scimType', 'invalidSyntax');
            $this->getJson($path.'?filter[]=bad')->assertStatus(400)->assertJsonPath('scimType', 'invalidFilter');
        }
        $this->getJson('/scim/v2/Users?sortBy=bad%5B')->assertStatus(400)->assertJsonPath('scimType', 'invalidPath');
    }
}
