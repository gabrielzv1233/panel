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
            if ($server instanceof Server && !$server->node->isUnderMaintenance() && !$server->node->isUnreachable()) {
                $groups[$server->node_id][$server->uuid] = $server;
            }
        }

        foreach ($groups as $servers) {
            if (count($this->missingKeys($servers)) < 2) {
                continue;
            }

            $node = $servers[array_key_first($servers)]->node;

            try {
                cache()->lock("nodes.$node->id.server-data-lock", 20)->block(6, function () use ($node, $servers) {
                    if (!$node->isUnderMaintenance() && !$node->isUnreachable()) {
                        $this->refresh($node, $servers);
                    }
                });
            } catch (LockTimeoutException) {
                // A different request is refreshing this node. Let normal lookups handle any remaining misses.
            }
        }
    }

    /**
     * @param array<string, Server> $servers
     * @return array<string, array{status: bool, resources: bool}>
     */
    private function missingKeys(array $servers): array
    {
        $missing = [];
        foreach (array_keys($servers) as $uuid) {
            $status = !cache()->has("servers.$uuid.status");
            $resources = !cache()->has("servers.$uuid.resources");

            if ($status || $resources) {
                $missing[$uuid] = ['status' => $status, 'resources' => $resources];
            }
        }

        return $missing;
    }

    /**
     * @param array<string, Server> $servers
     */
    private function refresh(Node $node, array $servers): void
    {
        $missing = $this->missingKeys($servers);
        if (count($missing) < 2) {
            return;
        }

        try {
            $details = $this->repository->setNode($node)->getNodeDetails();
        } catch (ConnectionException) {
            $node->markUnreachable();

            return;
        } catch (RequestException $exception) {
            // Older or incompatible Wings versions may not expose this endpoint.
            if (!$exception->response->notFound()) {
                $node->markUnreachable();
            }

            return;
        }

        // Fall back to individual requests for an unexpected response, not a false empty node.
        if ($details === null) {
            return;
        }

        $entries = [];
        $complete = true;
        foreach ($details as $entry) {
            $uuid = is_array($entry) && is_array($entry['configuration'] ?? null) ? ($entry['configuration']['uuid'] ?? null) : null;
            if (!is_string($uuid) || $uuid === '') {
                $complete = false;

                continue;
            }

            if (!isset($missing[$uuid])) {
                continue;
            }

            // Do not trust duplicate entries for the same server.
            $entries[$uuid] = array_key_exists($uuid, $entries) ? null : $entry;
        }

        // A transfer or deletion may have completed while the Wings request was in flight.
        $currentUuids = $node->servers()->whereIn('uuid', array_keys($missing))->pluck('uuid');
        $expiresAt = now()->addSeconds(15);
        foreach ($currentUuids as $uuid) {
            $keys = $missing[$uuid];
            if (!array_key_exists($uuid, $entries)) {
                if (!$complete) {
                    continue;
                }

                $status = ContainerStatus::Missing;
                $resources = [];
            } elseif ($entries[$uuid] === null) {
                continue;
            } else {
                $entry = $entries[$uuid];
                $state = $entry['state'] ?? null;
                $status = is_string($state) ? ContainerStatus::tryFrom($state) : null;
                $resources = $entry['utilization'] ?? null;

                if (!is_array($resources) || ($resources !== [] && array_is_list($resources))) {
                    $resources = null;
                } else {
                    foreach (['cpu_absolute', 'memory_bytes', 'disk_bytes', 'uptime'] as $field) {
                        if (array_key_exists($field, $resources) && !is_int($resources[$field]) && !is_float($resources[$field])) {
                            $resources = null;

                            break;
                        }
                    }
                }
            }

            // A Wings callback or another request may have cached newer data while we waited.
            // Never replace an existing value, even if the other cache key was missing.
            if ($keys['status'] && $status !== null) {
                cache()->add("servers.$uuid.status", $status, $expiresAt);
            }

            if ($keys['resources'] && $resources !== null) {
                cache()->add("servers.$uuid.resources", $resources, $expiresAt);
            }
        }
    }
}
