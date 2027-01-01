<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * live  = the process answers. It asks nothing else, so a database problem does not restart the app.
 * ready = the app can work: the database answers and files can be saved. Otherwise 503.
 *
 * The answers hold no addresses, versions or error texts. The reason is in the log.
 */
class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok'])->header('Cache-Control', 'no-store');
    }

    public function ready(): JsonResponse
    {
        $checks = ['database' => $this->database(), 'storage' => is_writable(storage_path('app')) && is_writable(storage_path('framework'))];
        $ready = ! in_array(false, $checks, true);

        return response()->json([
            'status' => $ready ? 'ok' : 'unavailable',
            'checks' => array_map(fn ($ok) => $ok ? 'ok' : 'failed', $checks),
        ], $ready ? 200 : 503)->header('Cache-Control', 'no-store');
    }

    /** An own connection with a short limit (config/database.php), so this check never hangs. */
    private function database(): bool
    {
        try {
            $connection = DB::connection(config('database.health'));
            // The table exists only after the migrations.
            $ready = $connection->selectOne('SELECT to_regclass(\'public.businesses\') IS NOT NULL AS ready')->ready;

            return (bool) $ready;
        } catch (Throwable $e) {
            logger()->error('Health check: the database does not answer.', ['error' => $e::class]);

            return false;
        } finally {
            DB::purge(config('database.health'));
        }
    }
}
