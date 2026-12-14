<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

use ArieTimmerman\Laravel\SCIMServer\ResourceType;
use ArieTimmerman\Laravel\SCIMServer\Tests\Model\User;

class PaginationTest extends TestCase
{
    public function testCursorVisitsEveryUserWithTiedSortKeys()
    {
        $cursor = '';
        $ids = [];
        do {
            $page = $this->getJson('/scim/v2/Users?sortBy=active&sortOrder=descending&cursor='.$cursor)->assertOk();
            $page->assertJsonCount(10, 'Resources');
            $ids = array_merge($ids, array_column($page->json('Resources'), 'id'));
            $this->assertLessThanOrEqual(100, count($ids));
            $cursor = $page->json('nextCursor');
        } while ($cursor);
        $this->assertEqualsCanonicalizing(range(1, 100), array_map('intval', $ids));
    }

    public function testInvalidPagination()
    {
        $incomplete = base64_encode('{"_pointsToNextItems":true}');
        foreach (['cursor='.$incomplete, 'cursor[]=invalid', 'cursor=0'] as $query) {
            $this->getJson('/scim/v2/Users?'.$query)->assertStatus(400)->assertJsonPath('scimType', 'invalidCursor');
        }
        foreach (['0', '2.5', '2x', '101'] as $count) {
            $this->getJson('/scim/v2/Users?cursor&count='.$count)->assertStatus(400)->assertJsonPath('scimType', 'invalidCount');
        }
    }

    public function testConfiguredQueriesAreIndependent()
    {
        $type = new ResourceType('Users', ['query' => User::where('id', '<=', 10)]);
        $type->getQuery()->where('id', 1)->first();
        $this->assertSame(10, $type->getQuery()->count());
    }
}
