<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use PDO;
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

    /**
     * A plain connection that is tried once. The normal connection of Laravel tries four times, and
     * every try waits for a dead server, so this check would hang longer than Docker asks.
     */
    private function database(): bool
    {
        try {
            $config = config('database.connections.'.config('database.health'));
            $pdo = new PDO(
                "pgsql:host={$config['host']};port={$config['port']};dbname={$config['database']};connect_timeout=2;sslmode={$config['sslmode']}",
                $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pdo->exec('SET statement_timeout = 2000');

            // The table exists only after the migrations.
            return (bool) $pdo->query("SELECT to_regclass('public.businesses') IS NOT NULL")->fetchColumn();
        } catch (Throwable $e) {
            logger()->error('Health check: the database does not answer.', ['error' => $e::class]);

            return false;
        }
    }
}
