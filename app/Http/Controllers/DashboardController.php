<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Scheduler\Services\TaskRegistry;

class DashboardController extends Controller
{
    public function index(): View
    {
        return view('dashboard.index', [
            'nodeId' => (string) config('scheduler.node_id'),
        ]);
    }

    public function data(TaskRegistry $registry): JsonResponse
    {
        $now = now('UTC');
        $staleAfter = (int) config('scheduler.heartbeat_stale_after', 30);
        $offlineAfter = (int) config('scheduler.heartbeat_offline_after', 90);

        $nodes = DB::table('scheduler_nodes')->orderBy('node_id')->get()->map(function ($n) use ($now, $staleAfter, $offlineAfter) {
            $last = $n->last_heartbeat_at ? \Carbon\Carbon::parse($n->last_heartbeat_at, 'UTC') : null;
            $age = $last ? $last->diffInSeconds($now) : null;
            $status = 'offline';
            if ($age !== null) {
                $status = $age <= $staleAfter ? 'online' : ($age <= $offlineAfter ? 'stale' : 'offline');
            }
            $stats = DB::table('scheduler_runs')
                ->selectRaw("count(*) as total, sum(case when status='success' then 1 else 0 end) as ok, sum(case when status='failed' then 1 else 0 end) as failed")
                ->where('node_id', $n->node_id)->first();
            $running = DB::table('scheduler_runs')->where('node_id', $n->node_id)->where('status', 'running')->count();
            return [
                'node_id' => $n->node_id,
                'status' => $status,
                'last_heartbeat_at' => $n->last_heartbeat_at,
                'last_scheduler_tick_at' => $n->last_scheduler_tick_at,
                'heartbeat_age_seconds' => $age,
                'processed' => (int) ($stats->total ?? 0),
                'successful' => (int) ($stats->ok ?? 0),
                'failed' => (int) ($stats->failed ?? 0),
                'running' => $running,
                'hostname' => $n->hostname,
                'app_version' => $n->app_version,
            ];
        })->values();

        $events = DB::table('scheduler_events')->orderByDesc('occurred_at')->limit(60)->get()->map(fn($e) => [
            'event_id' => $e->event_id,
            'occurred_at' => $e->occurred_at,
            'node_id' => $e->node_id,
            'task_id' => $e->task_id,
            'run_id' => $e->run_id,
            'event_type' => $e->event_type,
            'metadata' => json_decode((string) $e->metadata, true),
        ])->values();

        $tasks = collect($registry->all())->map(function ($t) {
            $last = DB::table('scheduler_runs')->where('task_id', $t->id)->orderByDesc('started_at')->first();
            $next = $this->nextRun($t->cronExpression, $t->timezone ?? 'UTC');
            return [
                'id' => $t->id,
                'job_class' => $t->jobClass,
                'cron_expression' => $t->cronExpression,
                'timezone' => $t->timezone ?? 'UTC',
                'enabled' => $t->enabled,
                'last_execution' => $last->started_at ?? null,
                'last_status' => $last->status ?? null,
                'last_node' => $last->node_id ?? null,
                'next_execution' => $next,
            ];
        })->values();

        $runsQuery = DB::table('scheduler_runs')->orderByDesc('started_at');
        // filters
        $request = request();
        if ($request->filled('node')) $runsQuery->where('node_id', $request->string('node'));
        if ($request->filled('task')) $runsQuery->where('task_id', $request->string('task'));
        if ($request->filled('status')) $runsQuery->where('status', $request->string('status'));
        if ($request->filled('from')) $runsQuery->where('started_at', '>=', $request->string('from'));
        if ($request->filled('to')) $runsQuery->where('started_at', '<=', $request->string('to'));
        $runs = $runsQuery->limit(100)->get()->map(fn($r) => [
            'run_id' => $r->run_id,
            'task_id' => $r->task_id,
            'node_id' => $r->node_id,
            'scheduled_slot' => $r->scheduled_slot,
            'started_at' => $r->started_at,
            'finished_at' => $r->finished_at,
            'duration_ms' => $r->duration_ms,
            'status' => $r->status,
            'lock_acquired' => (bool) $r->lock_acquired,
            'error_class' => $r->error_class,
            'error_message' => $r->error_message,
        ])->values();

        $locks = $this->activeLocks();

        return response()->json([
            'generated_at' => $now->toIso8601String(),
            'nodes' => $nodes,
            'events' => $events,
            'tasks' => $tasks,
            'runs' => $runs,
            'locks' => $locks,
        ]);
    }

    public function runDetail(string $runId): JsonResponse
    {
        $run = DB::table('scheduler_runs')->where('run_id', $runId)->first();
        abort_if(!$run, 404);
        $events = DB::table('scheduler_events')->where('run_id', $runId)->orderBy('occurred_at')->get()->map(fn($e) => [
            'event_id' => $e->event_id,
            'occurred_at' => $e->occurred_at,
            'node_id' => $e->node_id,
            'task_id' => $e->task_id,
            'event_type' => $e->event_type,
            'metadata' => json_decode((string) $e->metadata, true),
        ])->values();
        return response()->json(['run' => $run, 'events' => $events]);
    }

    /** @return array{slot:list<array<string,mixed>>, overlap:list<array<string,mixed>>} */
    private function activeLocks(): array
    {
        $prefix = (string) config('scheduler.lock_prefix', 'scheduler:');
        $redis = app('redis')->connection(config('scheduler.redis_connection', 'default'));
        $result = ['slot' => [], 'overlap' => []];
        try {
            // Use SCAN to avoid blocking Redis. Support both phpredis and predis signatures.
            $keys = [];
            if (method_exists($redis, 'scan')) {
                $cursor = 0;
                do {
                    $resp = $redis->scan($cursor, ['match' => $prefix . '*', 'count' => 100]);
                    // phpredis: scan(&$cursor, pattern, count) returns array|false and updates cursor
                    if (is_array($resp) && array_key_exists(0, $resp) && array_key_exists(1, $resp)) {
                        $cursor = (int) $resp[0];
                        $keys = array_merge($keys, $resp[1] ?: []);
                    } elseif (is_array($resp)) {
                        // Some clients return just keys and update cursor by ref (handled below)
                        $keys = array_merge($keys, $resp);
                        $cursor = 0;
                    } else {
                        // Fallback: try phpredis-style reference call
                        $it = null;
                        $found = $redis->scan($it, $prefix . '*', 100);
                        $keys = array_merge($keys, $found ?: []);
                        $cursor = 0;
                    }
                } while ($cursor !== 0);
            }
            if (empty($keys)) {
                // Fallback for small demo keyspace.
                $keys = $redis->keys($prefix . '*');
            }
            $keys = array_values(array_unique($keys));
            foreach ($keys as $key) {
                $ttl = (int) $redis->ttl($key);
                if ($ttl < 0) continue;
                $type = str_contains((string)$key, ':slot:') ? 'slot' : (str_contains((string)$key, ':overlap:') ? 'overlap' : null);
                if ($type === null) continue;
                // We intentionally do NOT expose the token/owner secret.
                $ownerNode = $this->ownerNodeFromValue((string) $redis->get($key));
                $result[$type][] = [
                    'key' => (string) $key,
                    'owner_node' => $ownerNode,
                    'ttl_seconds_remaining' => $ttl,
                    'expires_at' => now('UTC')->addSeconds($ttl)->toIso8601String(),
                    'acquired_at_estimate' => null,
                ];
            }
        } catch (\Throwable $e) {
            // Dashboard should degrade gracefully without leaking internal errors.
            report($e);
            $result['error'] = 'Unable to read lock status.';
        }
        // Sort for stable display
        usort($result['slot'], fn($a,$b)=>strcmp($a['key'],$b['key']));
        usort($result['overlap'], fn($a,$b)=>strcmp($a['key'],$b['key']));
        return $result;
    }

    private function ownerNodeFromValue(string $value): string
    {
        // token format: nodeId:uuid:randomhex
        $parts = explode(':', $value, 2);
        return $parts[0] !== '' ? $parts[0] : 'unknown';
    }

    private function nextRun(string $cron, string $tz): ?string
    {
        try {
            $expr = new \Cron\CronExpression($cron);
            $dt = $expr->getNextRunDate('now', 0, false, $tz);
            return \Carbon\Carbon::instance($dt)->utc()->toIso8601String();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
