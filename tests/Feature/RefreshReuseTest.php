<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** A refresh token that was already exchanged ends the connection: every active token of its user and assistant is revoked. */
final class RefreshReuseTest extends TestCase
{
    public function test_using_an_exchanged_refresh_token_again_ends_the_connection(): void {
        $this->connect($this->user());
        $first = $this->refreshToken;

        $renewed = $this->refresh($first)->assertOk();
        $accessToken = self::str($renewed->json('access_token'));
        $this->mcp($accessToken, 'tools/list')->assertOk();

        $this->refresh($first)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->refresh(self::str($renewed->json('refresh_token')))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcp($accessToken, 'tools/list')->assertUnauthorized();
        self::assertSame(0, $this->active('oauth_access_tokens'));
        self::assertSame(0, $this->active('oauth_refresh_tokens'));
    }

    public function test_it_is_recognised_after_the_purge_deleted_its_row(): void {
        $this->connect($this->user());
        $first = $this->refreshToken;
        $second = self::str($this->refresh($first)->assertOk()->json('refresh_token'));

        self::assertSame(0, Artisan::call('passport:purge'));
        self::assertSame(1, DB::table('oauth_refresh_tokens')->count());

        $this->refresh($first)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->refresh($second)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_the_connections_of_other_users_and_of_other_assistants_stay(): void {
        $this->connect($this->user('Bob'));
        [$clientId, $bob] = [$this->clientId, $this->refreshToken];
        $this->connect($this->user('Alice'));
        [$otherClientId, $otherAssistant] = [$this->clientId, $this->refreshToken];
        $this->connect($this->user('Alice'), clientId: $clientId);
        $first = $this->refreshToken;

        $this->refresh($first)->assertOk();
        $this->refresh($first)->assertStatus(400);

        $this->refresh($bob)->assertOk();
        $this->refresh($otherAssistant, $otherClientId)->assertOk();
    }

    public function test_of_two_requests_at_the_same_time_one_is_refused_and_the_connection_stays(): void {
        $this->connect($this->user());
        $concurrent = $this->refreshToken;
        $id = DB::table('oauth_refresh_tokens')->value('id');
        $this->connect($this->user(), clientId: $this->clientId);
        $live = $this->refreshToken;
        $consumed = false;

        // The token was live when this request arrived; the other request exchanges it while this one waits for the lock.
        DB::listen(static function (QueryExecuted $query) use (&$consumed, $id): void {
            if ($consumed || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'oauth_refresh_tokens')) {
                return;
            }

            $consumed = true;
            DB::table('oauth_refresh_tokens')->where('id', $id)->update(['revoked' => 1]);
        });

        $this->refresh($concurrent)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        self::assertTrue($consumed);
        $this->refresh($live)->assertOk();
    }

    public function test_a_refresh_token_that_was_never_exchanged_ends_no_other_connection(): void {
        $this->connect($this->user());
        $refused = $this->refreshToken;
        $accessTokenId = DB::table('oauth_access_tokens')->value('id');
        $this->connect($this->user(), clientId: $this->clientId);
        $live = $this->refreshToken;
        DB::table('oauth_access_tokens')->where('id', $accessTokenId)->update(['revoked' => 1]);

        $this->refresh($refused)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->refresh($live)->assertOk();
    }

    public function test_an_exchanged_refresh_token_sent_by_another_client_ends_nothing(): void {
        $this->connect($this->user());
        $first = $this->refreshToken;
        $second = self::str($this->refresh($first)->assertOk()->json('refresh_token'));

        $this->refresh($first, $this->registerClient('Other'))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->refresh($second)->assertOk();
    }

    public function test_a_refresh_token_that_is_no_string_is_an_invalid_request(): void {
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->registerClient(), 'refresh_token' => ['x']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_request');
    }

    /** @return TestResponse<Response> */
    private function refresh(string $refreshToken, ?string $clientId = null): TestResponse {
        return $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId ?? $this->clientId, 'refresh_token' => $refreshToken]);
    }

    private function active(string $table): int {
        return DB::table($table)->where('revoked', 0)->count();
    }
}
