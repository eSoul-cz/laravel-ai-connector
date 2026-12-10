<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\Oauth\ClientRepository;
use ESoul\LaravelAiConnector\Oauth\Server;
use ESoul\LaravelAiConnector\Registration\ClientMetadataResolver;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use ESoul\LaravelAiConnector\Registration\RedirectUriPolicy;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClientMetadataTest extends TestCase
{
    private const string CLIENT_ID = 'https://claude.ai/oauth/client.json';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function document(array $overrides = []): array {
        return [...[
            'client_id' => self::CLIENT_ID,
            'client_name' => 'Claude',
            'redirect_uris' => [self::REDIRECT_URI, 'https://evil.example/callback', 'http://localhost:6274/oauth/callback'],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
        ], ...$overrides];
    }

    private function resolver(): ClientMetadataResolver {
        return $this->laravel()->make(ClientMetadataResolver::class);
    }

    public function test_a_metadata_client_completes_the_whole_flow_and_keeps_only_allowed_redirect_uris(): void {
        Http::fake([self::CLIENT_ID => Http::response($this->document())]);
        $user = $this->user();

        $token = $this->connect($user, clientId: self::CLIENT_ID);

        $this->mcp($token, 'tools/list')->assertOk();

        $row = DB::table('oauth_clients')->where('metadata_url', self::CLIENT_ID)->first();
        self::assertNotNull($row);
        self::assertSame('cimd', $row->registration);
        self::assertSame('ai-connector', $row->provider);
        self::assertNull($row->secret);
        self::assertSame([self::REDIRECT_URI, 'http://localhost:6274/oauth/callback'], json_decode(self::str($row->redirect_uris), true));
        self::assertSame($row->id, DB::table('oauth_access_tokens')->value('client_id'));
    }

    public function test_the_consent_screen_shows_the_clients_url_and_the_redirect_host(): void {
        Http::fake([self::CLIENT_ID => Http::response($this->document())]);

        $this->actingAs($this->user())
            ->get($this->authorizeUrl(self::CLIENT_ID, 'verifier'))
            ->assertOk()
            ->assertViewHas('clientUrl', self::CLIENT_ID)
            ->assertViewHas('clientName', 'Claude')
            ->assertViewHas('registration', 'cimd')
            ->assertViewHas('redirectHost', 'claude.ai');
    }

    public function test_the_document_is_cached(): void {
        Http::fake([self::CLIENT_ID => Http::response($this->document())]);

        $first = $this->resolver()->resolve(self::CLIENT_ID);
        $second = $this->resolver()->resolve(self::CLIENT_ID);

        self::assertNotNull($first);
        self::assertSame($first->id, $second?->id);
        Http::assertSentCount(1);
    }

    public function test_the_cache_expires(): void {
        Http::fake([self::CLIENT_ID => Http::response($this->document())]);
        config(['ai-connector.client_metadata.cache_ttl_seconds' => 60]);
        $this->laravel()->forgetInstance(ClientMetadataResolver::class);

        $this->resolver()->resolve(self::CLIENT_ID);
        $this->travel(2)->minutes();
        $this->resolver()->resolve(self::CLIENT_ID);

        Http::assertSentCount(2);
    }

    public function test_the_fetch_asks_for_json_and_never_lets_the_http_client_follow_redirects(): void {
        $options = [];
        Http::fake(function (Request $request, array $given) use (&$options) {
            $options = $given;

            return Http::response($this->document());
        });

        $this->resolver()->resolve(self::CLIENT_ID);

        self::assertFalse($options['allow_redirects'] ?? null);
        self::assertSame(5, $options['timeout'] ?? null);
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::CLIENT_ID && $request->hasHeader('Accept', 'application/json'));
    }

    public function test_a_host_that_is_not_allowlisted_is_never_fetched(): void {
        Http::fake();

        self::assertNull($this->resolver()->resolve('https://evil.example/client.json'));
        self::assertNull($this->resolver()->resolve('https://claude.ai.evil.example/client.json'));
        self::assertNull($this->resolver()->resolve('https://evilclaude.ai/client.json'));

        Http::assertNothingSent();
    }

    public function test_the_authorize_endpoint_refuses_such_a_client_without_fetching(): void {
        Http::fake();

        $this->actingAs($this->user())
            ->getJson($this->authorizeUrl('https://evil.example/client.json', 'verifier'))
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_client');

        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function badUrls(): array {
        return [
            'http' => ['http://claude.ai/oauth/client.json'],
            'port' => ['https://claude.ai:8443/oauth/client.json'],
            'credentials' => ['https://user:pw@claude.ai/oauth/client.json'],
            'query' => ['https://claude.ai/oauth/client.json?x=1'],
            'fragment' => ['https://claude.ai/oauth/client.json#x'],
            'no path' => ['https://claude.ai'],
            'root path' => ['https://claude.ai/'],
            'dot segments' => ['https://claude.ai/oauth/../client.json'],
            'backslash' => ['https://claude.ai\\@evil.example/client.json'],
            'uppercase scheme tricks' => ['HTTP://claude.ai/oauth/client.json'],
            'other scheme' => ['ftp://claude.ai/oauth/client.json'],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_a_malformed_or_unsafe_client_url_is_refused(string $url): void {
        Http::fake();

        self::assertFalse($this->resolver()->isAllowedUrl($url));
        self::assertNull($this->resolver()->resolve($url));
        Http::assertNothingSent();
    }

    public function test_a_url_longer_than_255_characters_is_refused(): void {
        self::assertFalse($this->resolver()->isAllowedUrl('https://claude.ai/' . str_repeat('a', 250)));
    }

    public function test_the_default_port_and_the_host_case_are_fine(): void {
        self::assertTrue($this->resolver()->isAllowedUrl('https://CLAUDE.ai:443/oauth/client.json'));
        self::assertTrue($this->resolver()->isAllowedUrl('https://chatgpt.com/oauth/client.json'));
    }

    public function test_a_redirect_to_another_host_is_not_followed(): void {
        Http::fake([
            self::CLIENT_ID => Http::response('', 302, ['Location' => 'https://evil.example/client.json']),
            'https://evil.example/*' => Http::response($this->document()),
        ]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));

        Http::assertSentCount(1);
    }

    public function test_a_redirect_to_a_host_outside_the_allowlist_on_the_same_name_is_refused(): void {
        Http::fake([self::CLIENT_ID => Http::response('', 302, ['Location' => 'http://claude.ai/client.json'])]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_a_redirect_within_the_same_host_is_followed(): void {
        Http::fake([
            self::CLIENT_ID => Http::response('', 301, ['Location' => 'https://claude.ai/oauth/moved.json']),
            'https://claude.ai/oauth/moved.json' => Http::response($this->document()),
        ]);

        self::assertNotNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_a_document_over_the_size_limit_is_refused(): void {
        config(['ai-connector.client_metadata.max_bytes' => 200]);
        $this->laravel()->forgetInstance(ClientMetadataResolver::class);
        Http::fake([self::CLIENT_ID => Http::response($this->document(['client_name' => str_repeat('x', 500)]))]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_a_document_that_announces_a_large_body_is_refused(): void {
        config(['ai-connector.client_metadata.max_bytes' => 200_000]);
        $this->laravel()->forgetInstance(ClientMetadataResolver::class);
        Http::fake([self::CLIENT_ID => Http::response($this->document(), 200, ['Content-Length' => '9999999'])]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_a_timeout_means_no_client(): void {
        Http::fake(static fn (): never => throw new ConnectionException('cURL error 28: Operation timed out'));

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_the_timeout_comes_from_the_configuration(): void {
        config(['ai-connector.client_metadata.timeout_seconds' => 3]);
        $this->laravel()->forgetInstance(ClientMetadataResolver::class);
        $options = [];
        Http::fake(function (Request $request, array $given) use (&$options) {
            $options = $given;

            return Http::response($this->document());
        });

        $this->resolver()->resolve(self::CLIENT_ID);

        self::assertSame(3, $options['timeout'] ?? null);
    }

    public function test_a_client_that_was_valid_stays_valid_for_its_stored_data_during_an_outage(): void {
        $network = new class {
            public bool $down = false;
        };
        Http::fake(function () use ($network) {
            if ($network->down) {
                throw new ConnectionException('down');
            }

            return Http::response($this->document());
        });
        $first = $this->resolver()->resolve(self::CLIENT_ID);

        Cache::flush();
        $network->down = true;
        $second = $this->resolver()->resolve(self::CLIENT_ID);

        self::assertNotNull($first);
        self::assertSame($first->id, $second?->id);
        self::assertSame($first->redirectUris, $second->redirectUris);
    }

    public function test_a_document_that_is_refused_is_never_replaced_by_the_stored_client(): void {
        $document = $this->document();
        Http::fake(static function () use (&$document) {
            return Http::response($document);
        });
        self::assertNotNull($this->resolver()->resolve(self::CLIENT_ID));

        Cache::flush();
        $document = $this->document(['redirect_uris' => []]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_a_server_error_is_an_outage_and_any_other_error_is_a_refusal(): void {
        $host = new class {
            public int $status = 200;
        };
        Http::fake(function () use ($host) {
            return $host->status === 200 ? Http::response($this->document()) : Http::response('', $host->status);
        });
        $first = $this->resolver()->resolve(self::CLIENT_ID);
        self::assertNotNull($first);

        Cache::flush();
        $host->status = 503;
        self::assertSame($first->id, $this->resolver()->resolve(self::CLIENT_ID)?->id);

        $host->status = 404;
        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_the_redirect_policy_of_today_applies_to_a_stored_and_a_cached_client(): void {
        Http::fake([self::CLIENT_ID => Http::response($this->document())]);
        $first = $this->resolver()->resolve(self::CLIENT_ID);
        self::assertNotNull($first);
        self::assertContains('http://localhost:6274/oauth/callback', $first->redirectUris);

        $this->switchLoopbackOff();

        // The cached document and the stored row both still hold the loopback address.
        $second = $this->resolver()->resolve(self::CLIENT_ID);
        self::assertSame([self::REDIRECT_URI], $second?->redirectUris);
        self::assertSame([self::REDIRECT_URI], $this->laravel()->make(ClientStore::class)->find($first->id)?->redirectUris);
    }

    public function test_a_registered_client_with_no_allowed_redirect_uri_left_is_unknown(): void {
        $clientId = self::str($this->postJson('/oauth/register', ['client_name' => 'Desktop', 'redirect_uris' => ['http://localhost:6274/cb']])->assertCreated()->json('client_id'));
        self::assertNotNull($this->laravel()->make(ClientStore::class)->find($clientId));

        $this->switchLoopbackOff();

        self::assertNull($this->laravel()->make(ClientStore::class)->find($clientId));
    }

    public function test_two_first_requests_for_one_metadata_client_end_with_one_client(): void {
        $winner = (string) Str::uuid();
        $fired = false;
        $model = Passport::clientModel();
        // The other request stores the client between the lookup and the insert of this one.
        $model::creating(static function () use (&$fired, $winner): void {
            if ($fired) {
                return;
            }

            $fired = true;
            DB::table('oauth_clients')->insert([
                'id' => $winner, 'name' => 'Winner', 'secret' => null, 'provider' => 'ai-connector', 'redirect_uris' => json_encode([self::REDIRECT_URI]),
                'grant_types' => json_encode(['authorization_code', 'refresh_token']), 'revoked' => 0, 'registration' => 'cimd',
                'metadata_url' => self::CLIENT_ID, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $client = $this->laravel()->make(ClientStore::class)->upsertMetadataClient(self::CLIENT_ID, 'Loser', [self::REDIRECT_URI]);

        self::assertTrue($fired);
        self::assertSame($winner, $client?->id);
        self::assertSame('Loser', $client->name);
        self::assertSame(1, DB::table('oauth_clients')->count());
    }

    public function test_a_revoked_metadata_client_stays_revoked_and_is_not_returned(): void {
        $document = $this->document();
        Http::fake(static function () use (&$document) {
            return Http::response($document);
        });
        $first = $this->resolver()->resolve(self::CLIENT_ID);
        self::assertNotNull($first);
        DB::table('oauth_clients')->update(['revoked' => 1]);

        Cache::flush();
        $document = $this->document(['client_name' => 'Renamed']);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
        self::assertTrue(DB::table('oauth_clients')->where('revoked', 1)->exists());
        self::assertSame('Claude', DB::table('oauth_clients')->value('name'), 'a revoked client is not described again');
    }

    /** The services that hold the policy of the configuration are singletons: let the next call build them again. */
    private function switchLoopbackOff(): void {
        config(['ai-connector.redirect_uris.allow_loopback' => false]);

        foreach ([RedirectUriPolicy::class, ClientStore::class, ClientMetadataResolver::class, ClientRepository::class, Server::class] as $service) {
            $this->laravel()->forgetInstance($service);
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badDocuments(): array {
        return [
            'other client_id' => [['client_id' => 'https://claude.ai/other.json']],
            'no client_id' => [['client_id' => null]],
            'shared secret method' => [['token_endpoint_auth_method' => 'client_secret_basic']],
            'a secret' => [['client_secret' => 'x']],
            'jwks' => [['jwks_uri' => 'https://claude.ai/jwks']],
            'no redirect uris' => [['redirect_uris' => []]],
            'no allowed redirect uris' => [['redirect_uris' => ['https://evil.example/cb', 'myapp://callback']]],
            'redirect uris not a list' => [['redirect_uris' => 'https://claude.ai/api/mcp/auth_callback']],
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    #[DataProvider('badDocuments')]
    public function test_a_document_that_does_not_describe_a_safe_public_client_is_refused(array $overrides): void {
        Http::fake([self::CLIENT_ID => Http::response($this->document($overrides))]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
        self::assertSame(0, DB::table('oauth_clients')->count());
    }

    public function test_a_document_that_is_not_json_is_refused(): void {
        Http::fake([self::CLIENT_ID => Http::response('<html>nope</html>', 200)]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_an_error_status_is_refused(): void {
        Http::fake([self::CLIENT_ID => Http::response('', 500)]);

        self::assertNull($this->resolver()->resolve(self::CLIENT_ID));
    }

    public function test_the_name_is_cleaned_and_falls_back_to_the_host(): void {
        $document = $this->document(['client_name' => "<b>Claude</b>\n"]);
        Http::fake(function () use (&$document) {
            return Http::response($document);
        });
        $named = $this->resolver()->resolve(self::CLIENT_ID);
        self::assertNotNull($named);
        self::assertSame('bClaude/b', $named->name);

        Cache::flush();
        $document = $this->document(['client_name' => 123]);
        $fallback = $this->resolver()->resolve(self::CLIENT_ID);
        self::assertNotNull($fallback);
        self::assertSame('claude.ai', $fallback->name);
    }

    public function test_the_stored_client_is_updated_when_the_document_changes(): void {
        $document = $this->document();
        Http::fake(function () use (&$document) {
            return Http::response($document);
        });
        $first = $this->resolver()->resolve(self::CLIENT_ID);

        Cache::flush();
        $document = $this->document(['client_name' => 'Claude 2']);
        $second = $this->resolver()->resolve(self::CLIENT_ID);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame($first->id, $second->id);
        self::assertSame('Claude 2', $second->name);
        self::assertSame(1, DB::table('oauth_clients')->count());
    }

    public function test_a_metadata_client_cannot_use_a_secret(): void {
        Http::fake([self::CLIENT_ID => Http::response($this->document())]);

        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_ID,
            'client_secret' => 'guess',
            'refresh_token' => 'x',
        ])->assertStatus(400);
    }
}
