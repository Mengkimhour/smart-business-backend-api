<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use App\Logging\RedactSecrets;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** PRA-004, 009, 011, 017, 026: proxies, rate limits, health checks, logs, headers and the scheduler. */
class ServerRulesTest extends TestCase
{
    // Proxies

    private function addressSeen(string $sender, array $headers): array
    {
        Route::get('test/address', fn () => ['ip' => request()->ip(), 'secure' => request()->isSecure(), 'host' => request()->getHost()]);

        return $this->withServerVariables(['REMOTE_ADDR' => $sender])->getJson('http://shop.test/test/address', $headers)->json();
    }

    public function test_only_a_trusted_proxy_may_tell_the_address_of_a_visitor(): void
    {
        config(['trustedproxy.proxies' => '172.30.0.0/24']);
        $headers = ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.test'];

        $this->assertSame(['ip' => '203.0.113.7', 'secure' => true, 'host' => 'shop.test'], $this->addressSeen('172.30.0.5', $headers));
        $this->assertSame(['ip' => '198.51.100.9', 'secure' => false, 'host' => 'shop.test'], $this->addressSeen('198.51.100.9', $headers));
        // A visitor can write anything in front. Only the last address, written by the proxy, counts.
        $this->assertSame('203.0.113.7', $this->addressSeen('172.30.0.5', ['X-Forwarded-For' => '1.2.3.4, 203.0.113.7'])['ip']);

        config(['trustedproxy.proxies' => '']);
        $this->assertSame('172.30.0.5', $this->addressSeen('172.30.0.5', $headers)['ip']);
    }

    public function test_the_list_of_proxies_accepts_no_wildcard(): void
    {
        $this->assertSame(['10.0.0.1', '172.30.0.0/24', '2400:cb00::/32'], TrustProxies::parse('10.0.0.1, 172.30.0.0/24,*,**,0.0.0.0/0,::/0,proxy.local,10.0.0.0/33, 2400:cb00::/32'));
    }

    public function test_users_have_their_own_limit_and_an_address_has_a_higher_one(): void
    {
        config(['sbs.requests_per_minute' => 3, 'sbs.requests_per_minute_per_address' => 5]);
        $ask = fn () => $this->getJson('/api/v1/auth/me')->status();

        $this->actingAsRole('sokha@sbs.com');
        $this->assertSame([200, 200, 200, 429], [$ask(), $ask(), $ask(), $ask()]);
        // The next person in the same shop still works, until the whole address is at its limit
        $this->actingAsRole('dara@sbs.com');
        $this->assertSame([200, 200, 429], [$ask(), $ask(), $ask()]);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50']);
        $this->assertSame(200, $ask());
    }

    public function test_sign_in_is_limited_for_each_real_address_behind_the_proxy(): void
    {
        config(['trustedproxy.proxies' => '172.30.0.0/24']);
        $this->withServerVariables(['REMOTE_ADDR' => '172.30.0.5']);
        $try = fn (string $address, int $i) => $this->postJson('/api/v1/auth/login', ['email' => "a{$i}@example.test", 'password' => 'wrong-password'], ['X-Forwarded-For' => $address])->status();

        for ($i = 0; $i < config('sbs.sign_in_requests_per_minute'); $i++) {
            $this->assertNotSame(429, $try('203.0.113.1', $i));
        }
        $this->assertSame(429, $try('203.0.113.1', 99));
        $this->assertNotSame(429, $try('203.0.113.2', 100));
    }

    // Health

    public function test_ready_says_503_when_the_database_is_away_and_live_does_not(): void
    {
        $this->getJson('/health/live')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->getJson('/health/ready')->assertOk()->assertExactJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'storage' => 'ok']]);

        config(['database.connections.pgsql_health.host' => '127.0.0.1', 'database.connections.pgsql_health.port' => 1]);
        $start = microtime(true);
        $answer = $this->getJson('/health/ready')->assertStatus(503)->assertExactJson(['status' => 'unavailable', 'checks' => ['database' => 'failed', 'storage' => 'ok']]);
        $this->assertLessThan(4, microtime(true) - $start);
        $this->assertStringNotContainsString('127.0.0.1', $answer->getContent());
        $this->getJson('/health/live')->assertOk();
    }

    public function test_ready_says_503_before_the_migrations(): void
    {
        config(['database.connections.pgsql_health.database' => 'postgres']);
        $this->getJson('/health/ready')->assertStatus(503);
    }

    // Logs

    public function test_logs_hold_no_secrets(): void
    {
        $handler = new TestHandler;
        $logger = new Logger(new Monolog('test', [$handler]));
        (new RedactSecrets)($logger);

        $hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);
        $token = '12|'.str_repeat('a1B2', 12);
        $logger->error("Bearer {$token} password=hunter2 {$hash}", [
            'password' => 'hunter2', 'nested' => ['api_token' => 'hunter2', 'note' => "token: {$token}"], 'order' => 'ORD-10001',
            'exception' => new RuntimeException("insert into users (password) values ({$hash})"),
        ]);

        $line = json_encode([$handler->getRecords()[0]->message, $handler->getRecords()[0]->context]);
        foreach (['hunter2', $hash, $token, str_repeat('a1B2', 12)] as $secret) {
            $this->assertStringNotContainsString(trim(json_encode($secret), '"'), $line);
        }
        $this->assertStringContainsString('ORD-10001', $line);
        $this->assertStringContainsString('RuntimeException', $line);
    }

    public function test_log_files_change_every_day_and_old_ones_are_removed(): void
    {
        $this->assertSame('daily', config('logging.channels.daily.driver'));
        $this->assertGreaterThan(0, config('logging.channels.daily.days'));
        $this->assertLessThanOrEqual(90, config('logging.channels.daily.days'));
        $this->assertContains(RedactSecrets::class, config('logging.channels.daily.tap'));
        $this->assertContains(RedactSecrets::class, config('logging.channels.stderr.tap'));
    }

    // Headers

    /** @return array<int, array{string}> */
    public static function answers(): array
    {
        return [['/api/v1/health'], ['/health/live'], ['/api/v1/auth/me'], ['/api/v1/does-not-exist']];
    }

    #[DataProvider('answers')]
    public function test_every_answer_has_the_security_headers(string $path): void
    {
        $answer = $this->getJson($path);
        $answer->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')->assertHeader('Permissions-Policy')
            // Only the web server knows if HTTPS works
            ->assertHeaderMissing('Strict-Transport-Security')->assertHeaderMissing('X-Powered-By');
        $this->assertStringContainsString("default-src 'none'", $answer->headers->get('Content-Security-Policy'));
    }

    // Scheduler

    public function test_no_scheduled_command_can_run_twice_at_the_same_time(): void
    {
        $events = app(Schedule::class)->events();
        $this->assertCount(5, $events);
        foreach ($events as $event) {
            $this->assertTrue($event->onOneServer && $event->withoutOverlapping, (string) $event->command);
        }
    }

    public function test_a_number_that_is_too_large_for_the_database_is_an_input_error(): void
    {
        $this->actingAsRole();
        Route::middleware('api')->get('api/test/overflow', fn () => DB::transaction(fn () => DB::select('SELECT 1e20::numeric(15,2)')));
        $this->getJson('/api/test/overflow')->assertStatus(422);
        $this->assertGreaterThan(0, Sale::count());
    }

    public function test_everybody_can_be_signed_out_without_tinker(): void
    {
        User::query()->firstOrFail()->createToken('till');
        $this->artisan('auth:sign-out-everybody')->expectsConfirmation('End 1 sign-in(s)?', 'no')->assertSuccessful();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->artisan('auth:sign-out-everybody', ['--force' => true])->assertSuccessful();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
