<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\Registration\RedirectUriPolicy;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

final class DynamicRegistrationTest extends TestCase
{
    public function test_a_public_client_is_registered(): void {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [self::REDIRECT_URI],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('client_name', 'Claude')
            ->assertJsonPath('redirect_uris', [self::REDIRECT_URI])
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonMissingPath('client_secret');

        $id = self::str($response->json('client_id'));
        self::assertTrue(Str::isUuid($id));

        $row = DB::table('oauth_clients')->where('id', $id)->first();
        self::assertNotNull($row);
        self::assertSame('ai-connector', $row->provider);
        self::assertSame('dcr', $row->registration);
        self::assertNull($row->secret);
        self::assertNull($row->metadata_url);
        self::assertFalse((bool) $row->revoked);
    }

    public function test_the_defaults_are_a_public_authorization_code_client(): void {
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])
            ->assertCreated()
            ->assertJsonPath('client_name', 'MCP client')
            ->assertJsonPath('grant_types', ['authorization_code', 'refresh_token']);
    }

    /** @return array<string, array{string}> */
    public static function allowedRedirectUris(): array {
        return [
            'claude' => ['https://claude.ai/api/mcp/auth_callback'],
            'chatgpt platform' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'chatgpt connector' => ['https://chatgpt.com/connector/oauth/abc123'],
            'chatgpt connector with plain marks' => ['https://chatgpt.com/connector/oauth/aB3_x-9.z~1'],
            'loopback localhost with a port' => ['http://localhost:6274/oauth/callback'],
            'loopback ip' => ['http://127.0.0.1:33418/callback'],
            'loopback ipv6' => ['http://[::1]:8080/callback'],
            'loopback without a path' => ['http://127.0.0.1:33418'],
            'loopback with a query' => ['http://localhost:6274/callback?from=a%2Fb'],
        ];
    }

    #[DataProvider('allowedRedirectUris')]
    public function test_an_allowlisted_or_loopback_redirect_uri_is_accepted(string $uri): void {
        $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])->assertCreated();
    }

    /** @return array<string, array{string}> */
    public static function refusedRedirectUris(): array {
        return [
            'other host' => ['https://evil.example/callback'],
            'claude look-alike' => ['https://claude.ai.evil.example/api/mcp/auth_callback'],
            'claude other path' => ['https://claude.ai/other'],
            'chatgpt other path' => ['https://chatgpt.com/other'],
            'chatgpt prefix without slash' => ['https://chatgpt.com/connector/oauthx'],
            'http claude' => ['http://claude.ai/api/mcp/auth_callback'],
            'loopback look-alike' => ['http://localhost.evil.example/callback'],
            'ip look-alike' => ['http://127.0.0.1.evil.example/callback'],
            'custom scheme' => ['myapp://callback'],
            'javascript' => ['javascript:alert(1)'],
            'fragment' => ['https://claude.ai/api/mcp/auth_callback#x'],
            'credentials' => ['https://user@claude.ai/api/mcp/auth_callback'],
            'wildcard' => ['*'],
            'empty' => [''],
            'spaces' => ['https://claude.ai/api/mcp/auth_callback x'],
            'wildcard with a parent segment' => ['https://chatgpt.com/connector/oauth/../../evil'],
            'wildcard with dots only' => ['https://chatgpt.com/connector/oauth/..'],
            'wildcard with an encoded dot' => ['https://chatgpt.com/connector/oauth/%2e%2e/evil'],
            'wildcard with an upper-case encoded dot' => ['https://chatgpt.com/connector/oauth/%2E%2E/evil'],
            'wildcard with an encoded slash' => ['https://chatgpt.com/connector/oauth/a%2fb'],
            'wildcard with a backslash' => ['https://chatgpt.com/connector/oauth/a\\..\\evil'],
            'wildcard with a query' => ['https://chatgpt.com/connector/oauth/abc?next=https://evil.example'],
            'wildcard with a single-dot segment' => ['https://chatgpt.com/connector/oauth/./abc'],
            'wildcard that ends with a single dot' => ['https://chatgpt.com/connector/oauth/.'],
            'wildcard with a dot segment after another' => ['https://chatgpt.com/connector/oauth/abc/../../../other'],
            'wildcard with a double-encoded dot' => ['https://chatgpt.com/connector/oauth/%252e%252e/other'],
            'wildcard with a half-encoded dot' => ['https://chatgpt.com/connector/oauth/.%2e/other'],
            'wildcard with a double-encoded slash' => ['https://chatgpt.com/connector/oauth/a%252fb'],
            'wildcard with an encoded backslash' => ['https://chatgpt.com/connector/oauth/a%5cb'],
            'loopback with a dot segment' => ['http://localhost:6274/oauth/../other'],
            'loopback with an encoded dot segment' => ['http://127.0.0.1:33418/%2E%2e/other'],
            'loopback with a double-encoded dot segment' => ['http://127.0.0.1:33418/a/%252e%252e'],
            'loopback with an encoded slash' => ['http://localhost:6274/a%2Fb'],
            'loopback with a double-encoded slash' => ['http://localhost:6274/a%252Fb'],
            'loopback with a backslash' => ['http://localhost:6274/a\\b'],
            'loopback with an encoded backslash' => ['http://localhost:6274/a%5Cb'],
        ];
    }

    #[DataProvider('refusedRedirectUris')]
    public function test_any_other_redirect_uri_is_refused(string $uri): void {
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI, $uri]])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');

        self::assertSame(0, DB::table('oauth_clients')->count());
    }

    public function test_the_allowlist_never_means_everything_even_when_configured_so(): void {
        config(['ai-connector.redirect_uris.allowed' => ['*'], 'ai-connector.redirect_uris.allow_loopback' => false]);
        $this->laravel()->forgetInstance(RedirectUriPolicy::class);

        $this->postJson('/oauth/register', ['redirect_uris' => ['https://evil.example/cb']])->assertStatus(400);
        $this->postJson('/oauth/register', ['redirect_uris' => ['http://localhost:1/cb']])->assertStatus(400);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badRequests(): array {
        return [
            'no redirect uris' => [['client_name' => 'x']],
            'redirect uris not a list' => [['redirect_uris' => self::REDIRECT_URI]],
            'empty redirect uris' => [['redirect_uris' => []]],
            'non-string redirect uri' => [['redirect_uris' => [['x']]]],
            'too many redirect uris' => [['redirect_uris' => array_fill(0, 11, self::REDIRECT_URI)]],
            'confidential client' => [['redirect_uris' => [self::REDIRECT_URI], 'token_endpoint_auth_method' => 'client_secret_basic']],
            'implicit grant' => [['redirect_uris' => [self::REDIRECT_URI], 'grant_types' => ['implicit']]],
            'password grant' => [['redirect_uris' => [self::REDIRECT_URI], 'grant_types' => ['authorization_code', 'password']]],
            'client credentials grant' => [['redirect_uris' => [self::REDIRECT_URI], 'grant_types' => ['client_credentials']]],
            'token response type' => [['redirect_uris' => [self::REDIRECT_URI], 'response_types' => ['token']]],
        ];
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('badRequests')]
    public function test_a_request_that_is_not_a_public_authorization_code_client_is_refused(array $payload): void {
        $this->postJson('/oauth/register', $payload)->assertStatus(400);

        self::assertSame(0, DB::table('oauth_clients')->count());
    }

    public function test_a_client_registers_a_few_short_redirect_uris_only(): void {
        $uris = array_map(static fn (int $port): string => "http://127.0.0.1:{$port}/callback", range(4001, 4005));
        $longest = str_pad('http://localhost:6274/', 255, 'a');

        $this->postJson('/oauth/register', ['redirect_uris' => $uris])->assertCreated();
        $this->postJson('/oauth/register', ['redirect_uris' => [...$uris, self::REDIRECT_URI]])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        $this->postJson('/oauth/register', ['redirect_uris' => [$longest]])->assertCreated();
        $this->postJson('/oauth/register', ['redirect_uris' => [$longest . 'a']])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');

        self::assertSame(2, DB::table('oauth_clients')->count());
    }

    public function test_the_number_and_the_length_of_redirect_uris_are_configurable(): void {
        config(['ai-connector.registration.max_redirect_uris' => 1, 'ai-connector.registration.max_redirect_uri_length' => 40]);

        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI, 'http://localhost/cb']])->assertStatus(400);
        $this->postJson('/oauth/register', ['redirect_uris' => [str_pad('http://localhost:6274/', 40, 'a')]])->assertCreated();
        $this->postJson('/oauth/register', ['redirect_uris' => [str_pad('http://localhost:6274/', 41, 'a')]])->assertStatus(400);
    }

    public function test_a_configuration_published_before_the_limits_existed_gets_their_defaults(): void {
        config(['ai-connector.registration' => ['enabled' => true, 'throttle_per_minute' => 100, 'prune_after_days' => 30]]);
        $uris = array_map(static fn (int $port): string => "http://127.0.0.1:{$port}/callback", range(4001, 4006));

        $this->postJson('/oauth/register', ['redirect_uris' => $uris])->assertStatus(400);

        for ($i = 1; $i < 20; $i++) {
            $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();
        }

        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertTooManyRequests();
        DB::table('oauth_clients')->update(['created_at' => now()->subHours(25)]);

        self::assertSame(0, Artisan::call('ai-connector:prune-clients'));
        self::assertSame(0, DB::table('oauth_clients')->count());
    }

    public function test_the_client_name_is_cleaned_and_limited(): void {
        $this->postJson('/oauth/register', ['client_name' => "<script>x</script>\n" . str_repeat('a', 300), 'redirect_uris' => [self::REDIRECT_URI]])
            ->assertCreated();

        $name = self::str(DB::table('oauth_clients')->value('name'));
        self::assertStringNotContainsString('<', $name);
        self::assertSame(100, mb_strlen($name));
    }

    public function test_registration_is_throttled_per_ip_address(): void {
        config(['ai-connector.registration.throttle_per_minute' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();
        }

        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertTooManyRequests();
        self::assertSame(3, DB::table('oauth_clients')->count());
    }

    public function test_registration_has_a_total_limit_across_ip_addresses(): void {
        config(['ai-connector.registration.max_per_hour' => 2]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.3'])->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertTooManyRequests();

        self::assertSame(2, DB::table('oauth_clients')->count());
    }

    public function test_one_address_has_an_hourly_limit_below_the_total(): void {
        config(['ai-connector.registration.throttle_per_minute' => 100, 'ai-connector.registration.max_per_hour_per_ip' => 2]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();
        $this->travel(2)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();
        $this->travel(2)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertCreated();

        self::assertSame(3, DB::table('oauth_clients')->count());
    }

    public function test_a_client_that_never_got_a_token_is_pruned_after_a_day(): void {
        $neverUsed = $this->registerClient('never used');
        $fresh = $this->registerClient('fresh');
        $used = $this->registerClient('used');
        DB::table('oauth_clients')->whereIn('id', [$neverUsed, $used])->update(['created_at' => now()->subHours(25)]);
        DB::table('oauth_clients')->where('id', $used)->update(['last_used_at' => now()->subHours(25)]);
        DB::table('oauth_clients')->where('id', $fresh)->update(['created_at' => now()->subHours(23)]);

        self::assertSame(0, Artisan::call('ai-connector:prune-clients'));

        self::assertSame([$fresh, $used], DB::table('oauth_clients')->orderBy('name')->pluck('id')->all());
    }

    public function test_the_hours_for_a_client_that_never_got_a_token_can_be_given_on_the_command_line(): void {
        $this->registerClient();
        DB::table('oauth_clients')->update(['created_at' => now()->subHours(3)]);

        self::assertSame(0, Artisan::call('ai-connector:prune-clients', ['--unused-hours' => 2]));

        self::assertSame(0, DB::table('oauth_clients')->count());
    }

    public function test_an_unused_registration_that_is_old_enough_is_pruned(): void {
        $unusedOld = $this->registerClient('unused old');
        $usedOld = $this->registerClient('used old');
        $recent = $this->registerClient('recent');
        DB::table('oauth_clients')->whereIn('id', [$unusedOld, $usedOld])->update(['created_at' => now()->subDays(40)]);
        DB::table('oauth_clients')->where('id', $usedOld)->update(['last_used_at' => now()->subDays(2)]);
        DB::table('oauth_clients')->insert([
            'id' => (string) Str::uuid(), 'name' => 'cimd', 'provider' => 'ai-connector', 'redirect_uris' => '[]', 'grant_types' => '[]',
            'revoked' => 0, 'registration' => 'cimd', 'metadata_url' => 'https://claude.ai/x.json', 'created_at' => now()->subDays(90),
        ]);
        DB::table('oauth_access_tokens')->insert(['id' => 'tok1', 'client_id' => $unusedOld, 'user_id' => 1, 'revoked' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('oauth_refresh_tokens')->insert(['id' => 'ref1', 'access_token_id' => 'tok1', 'revoked' => 1]);

        self::assertSame(0, Artisan::call('ai-connector:prune-clients'));
        self::assertStringContainsString('Removed 1 unused client(s).', Artisan::output());

        self::assertSame(0, DB::table('oauth_clients')->where('id', $unusedOld)->count());
        self::assertSame(1, DB::table('oauth_clients')->where('id', $usedOld)->count());
        self::assertSame(1, DB::table('oauth_clients')->where('id', $recent)->count());
        self::assertSame(1, DB::table('oauth_clients')->where('registration', 'cimd')->count());
        self::assertSame(0, DB::table('oauth_access_tokens')->count());
        self::assertSame(0, DB::table('oauth_refresh_tokens')->count());
    }

    public function test_a_client_that_got_a_token_just_now_is_not_pruned(): void {
        $this->connect($this->user());
        DB::table('oauth_clients')->update(['created_at' => now()->subDays(90)]);

        self::assertSame(0, Artisan::call('ai-connector:prune-clients'));

        self::assertSame(1, DB::table('oauth_clients')->count());
    }

    public function test_the_age_can_be_given_on_the_command_line(): void {
        $this->registerClient();
        DB::table('oauth_clients')->update(['created_at' => now()->subDays(5)]);

        self::assertSame(0, Artisan::call('ai-connector:prune-clients', ['--days' => 3]));

        self::assertSame(0, DB::table('oauth_clients')->count());
    }

    public function test_the_token_purge_is_scheduled_daily_and_the_pruning_hourly(): void {
        $commands = collect($this->laravel()->make(Schedule::class)->events())
            ->mapWithKeys(static fn ($event): array => [str_contains((string) $event->command, 'passport:purge') ? 'purge' : (str_contains((string) $event->command, 'ai-connector:prune-clients') ? 'prune' : 'other') => $event->expression]);

        self::assertSame('0 0 * * *', $commands['purge'] ?? null);
        self::assertSame('0 * * * *', $commands['prune'] ?? null);
    }
}
