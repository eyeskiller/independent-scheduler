<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = ['app' => true];
        $ok = true;
        try {
            DB::select('select 1');
            $checks['db'] = true;
        } catch (\Throwable $e) {
            $checks['db'] = false;
            $ok = false;
        }
        try {
            Redis::connection(config('scheduler.redis_connection', 'default'))->ping();
            $checks['redis'] = true;
        } catch (\Throwable $e) {
            $checks['redis'] = false;
            $ok = false;
        }

        $status = $ok ? 200 : 503;
        return response()->json([
            'status' => $ok ? 'ok' : 'degraded',
            'node_id' => (string) config('scheduler.node_id'),
            'checks' => $checks,
            'time' => now('UTC')->toIso8601String(),
        ], $status)->header('X-Node-ID', (string) config('scheduler.node_id'));
    }
}
