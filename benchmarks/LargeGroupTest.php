<?php

namespace ArieTimmerman\Laravel\SCIMServer\Tests;

use ArieTimmerman\Laravel\SCIMServer\SCIMConfig;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BenchmarkUser extends Model
{
    protected $connection = 'benchmark';
    protected $keyType = 'string';
    public $incrementing = false;
}

class BenchmarkGroup extends Model
{
    protected $connection = 'benchmark';

    public function members()
    {
        return $this->belongsToMany(BenchmarkUser::class, 'benchmark_members', 'group_id', 'user_id');
    }
}

// Run explicitly with vendor/bin/phpunit benchmarks/LargeGroupTest.php.
class LargeGroupTest extends TestCase
{
    private int $queries = 0;
    private int $writes = 0;
    private int $hydrated = 0;

    private function measure(string $name, callable $request, int $status = 200)
    {
        $this->queries = $this->writes = $this->hydrated = 0;
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $start = hrtime(true);
        $response = $request();
        fprintf(STDERR, "%s: %.3fs, %.1f MiB peak, %d queries, %d pivot writes, %d users hydrated\n",
            $name, (hrtime(true) - $start) / 1e9, memory_get_peak_usage(true) / 1048576,
            $this->queries, $this->writes, $this->hydrated);
        $response->assertStatus($status);
        if (!getenv('SCIM_BASELINE')) {
            $this->assertSame(0, $this->hydrated);
        }
        return $response;
    }

    public function testLargeGroup()
    {
        $size = (int) (getenv('SCIM_MEMBERS') ?: 70000);
        $url = getenv('SCIM_BENCHMARK_URL');
        config(['database.connections.benchmark' => $url ? ['url' => $url] : [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        $this->app->instance(SCIMConfig::class, new class extends SCIMConfig {
            public function getGroupClass()
            {
                return BenchmarkGroup::class;
            }
        });
        $db = DB::connection('benchmark');
        $schema = $db->getSchemaBuilder();
        $schema->create('benchmark_groups', function (Blueprint $table) {
            $table->temporary();
            $table->increments('id');
            $table->string('displayName');
            $table->timestamps();
        });
        $schema->create('benchmark_users', function (Blueprint $table) {
            $table->temporary();
            $table->uuid('id')->primary();
            $table->string('name');
        });
        $schema->create('benchmark_members', function (Blueprint $table) {
            $table->temporary();
            $table->integer('group_id');
            $table->uuid('user_id');
            $table->primary(['group_id', 'user_id']);
        });
        $members = [];
        for ($i = 0; $i <= $size; $i++) {
            $members[] = ['value' => (string) Str::uuid()];
        }
        foreach (array_chunk($members, 500) as $chunk) {
            $db->table('benchmark_users')->insert(array_map(fn ($m) => ['id' => $m['value'], 'name' => 'User'], $chunk));
        }
        $extra = array_pop($members);
        BenchmarkUser::retrieved(function () { $this->hydrated++; });
        $db->listen(function ($query) {
            $this->queries++;
            if (preg_match('/^(insert|delete|update).*benchmark_members/i', $query->sql)) {
                $this->writes++;
            }
        });
        $payload = [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:Group'],
            'displayName' => 'Benchmark', 'members' => $members,
        ];
        $exclude = '?excludedAttributes=members';
        $created = $this->measure("create $size", fn () => $this->postJson('/scim/v2/Groups' . $exclude, $payload), 201);
        if (!getenv('SCIM_BASELINE')) {
            $this->assertSame((int) ceil($size / 1000), $this->writes);
        }
        $path = '/scim/v2/Groups/' . $created->json('id') . $exclude;
        $this->assertSame($size, $db->table('benchmark_members')->count());
        $this->measure('identical PUT', fn () => $this->putJson($path, $payload));
        $this->assertSame(0, $this->writes);
        $this->measure('GET', fn () => $this->getJson($path));
        $patch = fn ($op, $attribute, $value) => $this->patchJson($path, [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:PatchOp'],
            'Operations' => [['op' => $op, 'path' => $attribute, 'value' => $value]],
        ]);
        $this->measure('rename', fn () => $patch('replace', 'displayName', 'Renamed'));
        $this->assertSame(0, $this->writes);
        $this->measure('add one', fn () => $patch('add', 'members', [$extra]));
        $this->assertSame($size + 1, $db->table('benchmark_members')->count());
        $this->measure('remove one', fn () => $patch('remove', 'members', [$extra]));
        $this->assertSame($size, $db->table('benchmark_members')->count());

        $payload['members'][0] = $extra;
        $this->measure('replace one via PUT', fn () => $this->putJson($path, $payload));
        $this->assertSame(2, $this->writes);
        $this->assertFalse($db->table('benchmark_members')->where('user_id', $members[0]['value'])->exists());
        $this->assertTrue($db->table('benchmark_members')->where('user_id', $extra['value'])->exists());

        $payload['members'][] = ['value' => (string) Str::uuid()];
        $this->measure('unknown final ID', fn () => $this->putJson($path, $payload), 400);
        $this->assertSame(0, $this->writes);
        $this->assertSame($size, $db->table('benchmark_members')->count());
    }
}
