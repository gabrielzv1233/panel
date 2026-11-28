<?php

use App\Enums\ContainerStatus;
use App\Models\Node;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Servers\ServerStatusPrefetchService;
use Illuminate\Support\Facades\Http;

function wingsResponse(Node $node, ?array $body, int $status = 200): Closure
{
    return fn () => Http::response($body, $status, ['User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)"]);
}

it('returns the state the daemon reports', function () {
    $server = createServerModel();
    Http::fake(["{$server->node->fqdn}*" => wingsResponse($server->node, ['state' => 'running'])]);

    expect($server->retrieveStatus())->toBe(ContainerStatus::Running);
});

it('asks an unreachable node only once for all of its servers', function () {
    $node = Node::factory()->create();
    $servers = collect(range(1, 3))->map(fn () => createServerModel(['node_id' => $node->id]));
    Http::fake(['*' => Http::failedConnection()]);

    foreach ($servers as $server) {
        expect($server->retrieveStatus())->toBe(ContainerStatus::Missing);
    }

    Http::assertSentCount(1);
    expect($node->isUnreachable())->toBeTrue();
});

it('keeps asking other nodes while one is unreachable', function () {
    $down = createServerModel();
    $up = createServerModel();
    Http::fake([
        "{$down->node->fqdn}*" => Http::failedConnection(),
        "{$up->node->fqdn}*" => wingsResponse($up->node, ['state' => 'offline']),
    ]);

    expect($down->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($up->retrieveStatus())->toBe(ContainerStatus::Offline);
    Http::assertSentCount(2);
});

it('asks the node again once its backoff ends', function () {
    $server = createServerModel();
    $server->node->markUnreachable();
    Http::fake(["{$server->node->fqdn}*" => wingsResponse($server->node, ['state' => 'running'])]);

    expect($server->retrieveStatus())->toBe(ContainerStatus::Missing);
    Http::assertSentCount(0);

    // The skipped lookup above must not have been cached for this server.
    cache()->forget("nodes.{$server->node->id}.unreachable");

    expect($server->retrieveStatus())->toBe(ContainerStatus::Running);
    Http::assertSentCount(1);
});

it('applies the backoff to resource lookups too', function () {
    $node = Node::factory()->create();
    $servers = collect(range(1, 3))->map(fn () => createServerModel(['node_id' => $node->id]));
    Http::fake(['*' => Http::failedConnection()]);

    foreach ($servers as $server) {
        expect($server->retrieveResources())->toBe([])
            ->and($server->retrieveStatus())->toBe(ContainerStatus::Missing);
    }

    Http::assertSentCount(1);
});

it('returns the utilization the daemon reports', function () {
    $server = createServerModel();
    Http::fake(["{$server->node->fqdn}*" => wingsResponse($server->node, ['state' => 'running', 'utilization' => ['memory_bytes' => 1024]])]);

    expect($server->retrieveResources())->toBe(['memory_bytes' => 1024]);
});

it('does not mark a node unreachable when it only lacks the server', function () {
    $node = Node::factory()->create();
    [$missing, $other] = [createServerModel(['node_id' => $node->id]), createServerModel(['node_id' => $node->id])];
    Http::fake(["$node->fqdn*" => Http::sequence()
        ->pushResponse(Http::response(null, 404, ['User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)"]))
        ->pushResponse(Http::response(['state' => 'running'], 200, ['User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)"])),
    ]);

    expect($missing->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($node->isUnreachable())->toBeFalse()
        ->and($other->retrieveStatus())->toBe(ContainerStatus::Running);
});

function bulkWingsEntry(Server $server, string $state = 'running', array $resources = ['memory_bytes' => 1024]): array
{
    return [
        'configuration' => ['uuid' => $server->uuid, 'environment' => ['EXAMPLE_SECRET' => 'not-for-cache']],
        'state' => $state,
        'utilization' => $resources,
    ];
}

function prefetchServerStatus(Server ...$servers): void
{
    (new ServerStatusPrefetchService(new DaemonServerRepository()))->prefetch($servers);
}

it('prefetches status and resources for multiple visible servers in one request', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    $hidden = createServerModel(['node_id' => $node->id]);
    Http::preventStrayRequests();
    Http::fake(["$node->fqdn*/api/servers" => wingsResponse($node, [
        bulkWingsEntry($first),
        bulkWingsEntry($second, 'offline', ['memory_bytes' => 0]),
        bulkWingsEntry($hidden),
    ])]);

    prefetchServerStatus($first, $second);
    prefetchServerStatus($first, $second);

    expect($first->retrieveStatus())->toBe(ContainerStatus::Running)
        ->and($first->retrieveResources())->toBe(['memory_bytes' => 1024])
        ->and($second->retrieveStatus())->toBe(ContainerStatus::Offline)
        ->and($second->retrieveResources())->toBe(['memory_bytes' => 0])
        ->and(cache()->has("servers.$hidden->uuid.status"))->toBeFalse()
        ->and(cache()->has("servers.$hidden->uuid.resources"))->toBeFalse();
    Http::assertSentCount(1);
});

it('uses separate bulk requests for separate nodes', function () {
    $a = Node::factory()->create();
    $b = Node::factory()->create();
    $first = createServerModel(['node_id' => $a->id]);
    $second = createServerModel(['node_id' => $a->id]);
    $third = createServerModel(['node_id' => $b->id]);
    $fourth = createServerModel(['node_id' => $b->id]);
    Http::preventStrayRequests();
    Http::fake([
        "$a->fqdn*/api/servers" => wingsResponse($a, [bulkWingsEntry($first), bulkWingsEntry($second)]),
        "$b->fqdn*/api/servers" => wingsResponse($b, [bulkWingsEntry($third), bulkWingsEntry($fourth)]),
    ]);

    prefetchServerStatus($first, $second, $third, $fourth);

    foreach ([$first, $second, $third, $fourth] as $server) {
        expect($server->retrieveStatus())->toBe(ContainerStatus::Running);
    }
    Http::assertSentCount(2);
});

it('backs off an unreachable bulk node without affecting other nodes', function () {
    $a = Node::factory()->create();
    $b = Node::factory()->create();
    $first = createServerModel(['node_id' => $a->id]);
    $second = createServerModel(['node_id' => $a->id]);
    $third = createServerModel(['node_id' => $b->id]);
    $fourth = createServerModel(['node_id' => $b->id]);
    Http::preventStrayRequests();
    Http::fake([
        "$a->fqdn*/api/servers" => Http::failedConnection(),
        "$b->fqdn*/api/servers" => wingsResponse($b, [bulkWingsEntry($third), bulkWingsEntry($fourth)]),
    ]);

    prefetchServerStatus($first, $second, $third, $fourth);

    expect($a->isUnreachable())->toBeTrue()
        ->and($first->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($second->retrieveResources())->toBe([])
        ->and($b->isUnreachable())->toBeFalse()
        ->and($third->retrieveStatus())->toBe(ContainerStatus::Running);
    Http::assertSentCount(2);
});

it('caches absent servers without marking the node unreachable', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    Http::preventStrayRequests();
    Http::fake(["$node->fqdn*/api/servers" => wingsResponse($node, [bulkWingsEntry($second)])]);

    prefetchServerStatus($first, $second);

    expect($first->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($first->retrieveResources())->toBe([])
        ->and($second->retrieveStatus())->toBe(ContainerStatus::Running)
        ->and($node->isUnreachable())->toBeFalse();
    Http::assertSentCount(1);
});

it('handles an empty node response without marking it unreachable', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    Http::preventStrayRequests();
    Http::fake(["$node->fqdn*/api/servers" => wingsResponse($node, [])]);

    prefetchServerStatus($first, $second);

    expect($first->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($second->retrieveResources())->toBe([])
        ->and($node->isUnreachable())->toBeFalse();
    Http::assertSentCount(1);
});

it('does not prefetch a single server or a maintenance node', function () {
    $node = Node::factory()->create(['maintenance_mode' => true]);
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    $single = createServerModel();
    Http::preventStrayRequests();
    Http::fake(["{$single->node->fqdn}*/api/servers/$single->uuid" => wingsResponse($single->node, ['state' => 'running'])]);

    prefetchServerStatus($first, $second, $single);
    expect($first->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and($second->retrieveResources())->toBe([]);
    Http::assertSentCount(0);

    expect($single->retrieveStatus())->toBe(ContainerStatus::Running);
    Http::assertSentCount(1);
});

it('prefetches fresh data when the cache expires', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    $headers = ['User-Agent' => "Pelican Wings/v1.0.0 (id:$node->daemon_token_id)"];
    Http::preventStrayRequests();
    Http::fake(["$node->fqdn*/api/servers" => Http::sequence()
        ->push([bulkWingsEntry($first), bulkWingsEntry($second)], 200, $headers)
        ->push([bulkWingsEntry($first, 'offline'), bulkWingsEntry($second)], 200, $headers)]);

    prefetchServerStatus($first, $second);
    expect($first->retrieveStatus())->toBe(ContainerStatus::Running);
    $this->travel(16)->seconds();
    prefetchServerStatus($first, $second);
    expect($first->retrieveStatus())->toBe(ContainerStatus::Offline);
    Http::assertSentCount(2);
    $this->travelBack();
});

it('preserves cached event status and respects individual cache invalidation', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    cache()->put("servers.$first->uuid.status", ContainerStatus::Stopping, now()->addHour());
    Http::preventStrayRequests();
    Http::fake([
        "$node->fqdn*/api/servers" => wingsResponse($node, [bulkWingsEntry($first), bulkWingsEntry($second)]),
        "$node->fqdn*/api/servers/$first->uuid" => wingsResponse($node, ['state' => 'offline']),
    ]);

    prefetchServerStatus($first, $second);
    expect($first->retrieveStatus())->toBe(ContainerStatus::Stopping)
        ->and($first->retrieveResources())->toBe(['memory_bytes' => 1024]);

    cache()->forget("servers.$first->uuid.status");
    prefetchServerStatus($first, $second);
    expect($first->retrieveStatus())->toBe(ContainerStatus::Offline);
    Http::assertSentCount(2);
});

it('does not overwrite a state callback received during the bulk request', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    Http::preventStrayRequests();
    Http::fake(["$node->fqdn*/api/servers" => function () use ($node, $first, $second) {
        cache()->put("servers.$first->uuid.status", ContainerStatus::Stopping, now()->addHour());

        return wingsResponse($node, [bulkWingsEntry($first), bulkWingsEntry($second)])();
    }]);

    prefetchServerStatus($first, $second);

    expect($first->retrieveStatus())->toBe(ContainerStatus::Stopping)
        ->and($second->retrieveStatus())->toBe(ContainerStatus::Running);
    Http::assertSentCount(1);
});

it('isolates malformed entries and falls back to individual lookups', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    Http::preventStrayRequests();
    Http::fake([
        "$node->fqdn*/api/servers" => wingsResponse($node, [
            bulkWingsEntry($first, 'unexpected'),
            bulkWingsEntry($second),
        ]),
        "$node->fqdn*/api/servers/$first->uuid" => wingsResponse($node, ['state' => 'offline']),
    ]);

    prefetchServerStatus($first, $second);

    expect($first->retrieveStatus())->toBe(ContainerStatus::Offline)
        ->and($first->retrieveResources())->toBe(['memory_bytes' => 1024])
        ->and($second->retrieveStatus())->toBe(ContainerStatus::Running)
        ->and($node->isUnreachable())->toBeFalse();
    Http::assertSentCount(2);
});

it('does not interpret an unexpected bulk object as an empty node', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    Http::preventStrayRequests();
    Http::fake([
        "$node->fqdn*/api/servers" => wingsResponse($node, ['error' => 'unexpected']),
        "$node->fqdn*/api/servers/$first->uuid" => wingsResponse($node, ['state' => 'running']),
    ]);

    prefetchServerStatus($first, $second);

    expect(cache()->has("servers.$second->uuid.status"))->toBeFalse()
        ->and($first->retrieveStatus())->toBe(ContainerStatus::Running)
        ->and($node->isUnreachable())->toBeFalse();
    Http::assertSentCount(2);
});

it('backs off authentication failures without caching missing statuses', function () {
    $node = Node::factory()->create();
    $first = createServerModel(['node_id' => $node->id]);
    $second = createServerModel(['node_id' => $node->id]);
    Http::preventStrayRequests();
    Http::fake(["$node->fqdn*/api/servers" => wingsResponse($node, ['error' => 'unauthorized'], 401)]);

    prefetchServerStatus($first, $second);

    expect($node->isUnreachable())->toBeTrue()
        ->and($first->retrieveStatus())->toBe(ContainerStatus::Missing)
        ->and(cache()->has("servers.$first->uuid.status"))->toBeFalse();
    Http::assertSentCount(1);
});
