<?php

namespace App\Services\Servers;

use App\Enums\ContainerStatus;
use App\Models\Node;
use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

class ServerStatusPrefetchService
{
    public function __construct(private DaemonServerRepository $repository) {}

    /**
     * Warm the existing per-server caches for a list of visible servers.
     * Individual lookups continue to use the individual Wings endpoint.
     *
     * @param iterable<mixed> $records
     */
    public function prefetch(iterable $records): void
    {
        if (!cache()->getStore() instanceof LockProvider) {
            return;
        }

        $groups = [];
        foreach ($records as $server) {
            if ($server instanceof Server && !$server->node->isUnderMaintenance()) {
                $groups[$server->node_id][$server->uuid] = $server;
            }
        }

        $candidates = [];
        foreach ($groups as $nodeId => $servers) {
            if (count($servers) < 2) {
                continue;
            }

            $node = $servers[array_key_first($servers)]->node;
            if (!$node->isUnreachable() && !cache()->has("nodes.$nodeId.bulk-server-data-backoff") && count($this->missingKeys($servers)) >= 2) {
                $candidates[$nodeId] = $servers;
            }
        }

        if ($candidates === []) {
            return;
        }

        // Wings serializes every registered server, not just those displayed.
        // Count the assigned servers in one query, and only batch if the estimated
        // number of serialized objects does not exceed the individual cache misses.
        $counts = Server::query()->whereIn('node_id', array_keys($candidates))
            ->selectRaw('node_id, count(*) as aggregate')
            ->groupBy('node_id')->pluck('aggregate', 'node_id');

        foreach ($candidates as $nodeId => $servers) {
            $node = $servers[array_key_first($servers)]->node;
            $count = (int) ($counts[$nodeId] ?? 0);
            if ($count < count($servers)) {
                continue;
            }

            try {
                cache()->lock("nodes.$nodeId.server-data-lock", 20)->block(1, function () use ($node, $servers, $count) {
                    if (!$node->isUnderMaintenance() && !$node->isUnreachable() && !cache()->has("nodes.$node->id.bulk-server-data-backoff")) {
                        $this->refresh($node, $servers, $count);
                    }
                });
            } catch (LockTimeoutException) {
                // Let the original individual lookup path handle remaining cache misses.
            }
        }
    }

    /**
     * @param  array<string, Server>  $servers
     * @return array<string, array{status: bool, resources: bool}>
     */
    private function missingKeys(array $servers): array
    {
        $keys = [];
        foreach (array_keys($servers) as $uuid) {
            $keys[] = "servers.$uuid.status";
            $keys[] = "servers.$uuid.resources";
        }

        $cached = cache()->many($keys);
        $missing = [];
        foreach (array_keys($servers) as $uuid) {
            $status = !isset($cached["servers.$uuid.status"]);
            $resources = !isset($cached["servers.$uuid.resources"]);

            if ($status || $resources) {
                $missing[$uuid] = ['status' => $status, 'resources' => $resources];
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, Server>  $servers
     */
    private function refresh(Node $node, array $servers, int $nodeServerCount): void
    {
        $missing = $this->missingKeys($servers);
        $requests = 0;
        foreach ($missing as $keys) {
            $requests += (int) $keys['status'] + (int) $keys['resources'];
        }

        if (count($missing) < 2 || $nodeServerCount > $requests) {
            return;
        }

        // Match the existing cache lifetime, measured from the start of retrieval.
        $expiresAt = now()->addSeconds(15);
        try {
            $details = $this->repository->setNode($node)->getNodeDetails();
        } catch (ConnectionException|RequestException) {
            $details = null;
        }

        if ($details === null) {
            // A bulk failure alone does not establish that individual endpoints are
            // unreachable. Temporarily skip only this optional optimization.
            cache()->put("nodes.$node->id.bulk-server-data-backoff", true, now()->addSeconds(15));

            return;
        }

        $entries = [];
        foreach ($details as $entry) {
            $uuid = is_array($entry) && is_array($entry['configuration'] ?? null) ? ($entry['configuration']['uuid'] ?? null) : null;
            if (!is_string($uuid) || !isset($missing[$uuid])) {
                continue;
            }

            // Ambiguous duplicates must use the original individual lookup.
            $entries[$uuid] = array_key_exists($uuid, $entries) ? null : $entry;
        }

        // A transfer or deletion may have completed while the Wings request was in flight.
        $currentUuids = $node->servers()->whereIn('uuid', array_keys($entries))->pluck('uuid');
        foreach ($currentUuids as $uuid) {
            $entry = $entries[$uuid] ?? null;
            if ($entry === null) {
                continue;
            }

            $keys = $missing[$uuid];
            $state = $entry['state'] ?? null;
            $status = is_string($state) ? ContainerStatus::tryFrom($state) : null;
            $resources = $entry['utilization'] ?? null;

            // Missing or unusable fields are left uncached so the existing lookup
            // can determine their value. Keep every field of a usable resource array.
            // Never replace a value written by a Wings callback or another request.
            if ($keys['status'] && $status !== null && $status !== ContainerStatus::Missing) {
                cache()->add("servers.$uuid.status", $status, $expiresAt);
            }

            if ($keys['resources'] && is_array($resources) && ($resources === [] || !array_is_list($resources))) {
                foreach (['cpu_absolute', 'memory_bytes', 'disk_bytes', 'uptime'] as $field) {
                    if (array_key_exists($field, $resources) && !is_numeric($resources[$field])) {
                        continue 2;
                    }
                }

                cache()->add("servers.$uuid.resources", $resources, $expiresAt);
            }
        }
    }
}
