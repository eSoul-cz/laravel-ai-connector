<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

/** A refresh token has at most one successor, and tokens are issued under the lock the revocation of a connection takes. */
final class RefreshRotationTest extends TestCase
{
    public function test_a_refresh_token_that_a_concurrent_request_consumed_after_it_was_checked_gives_no_second_pair(): void {
        $this->connect($this->user());
        $consumed = false;

        // The refresh token is checked, then the start of its connection is read, then it is revoked. The other request gets in between.
        DB::listen(static function (QueryExecuted $query) use (&$consumed): void {
            if ($consumed || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'connected_at')) {
                return;
            }

            $consumed = true;
            DB::table('oauth_refresh_tokens')->update(['revoked' => 1]);
        });

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        self::assertTrue($consumed);
        self::assertSame(1, DB::table('oauth_access_tokens')->count(), 'no access token was issued to the loser');
        self::assertSame(1, DB::table('oauth_refresh_tokens')->count(), 'no refresh token was issued to the loser');
    }

    public function test_a_refresh_token_works_once_whoever_asks_first(): void {
        $this->connect($this->user());
        $request = ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken];

        $this->postJson('/oauth/token', $request)->assertOk();
        $this->postJson('/oauth/token', $request)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        self::assertSame(2, DB::table('oauth_access_tokens')->count());
        self::assertSame(2, DB::table('oauth_refresh_tokens')->count(), 'the second request got no token');
    }

    public function test_tokens_are_issued_in_a_transaction_on_the_connection_of_passport(): void {
        $this->connect($this->user());
        $connection = DB::connection(Passport::client()->getConnectionName());
        $outside = $connection->transactionLevel();
        $inside = null;

        Event::listen(AccessTokenCreated::class, static function () use ($connection, &$inside): void {
            $inside = $connection->transactionLevel();
        });

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken, 'resource' => AiConnector::mcpUrl()])
            ->assertOk();

        self::assertSame($outside + 1, $inside);
    }

    public function test_a_client_named_by_the_basic_header_is_locked_as_well(): void {
        $this->connect($this->user());
        $connection = DB::connection(Passport::client()->getConnectionName());
        $outside = $connection->transactionLevel();
        $inside = null;

        Event::listen(AccessTokenCreated::class, static function () use ($connection, &$inside): void {
            $inside = $connection->transactionLevel();
        });

        // league takes the client from the header when the body has none: the lock must follow the same rule.
        $this->postJson(
            '/oauth/token',
            ['grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken, 'resource' => AiConnector::mcpUrl()],
            ['Authorization' => 'Basic ' . base64_encode($this->clientId . ':')],
        )->assertOk();

        self::assertSame($outside + 1, $inside);
    }

    public function test_the_client_lock_runs_its_callback_in_a_transaction_and_hands_back_the_result(): void {
        $connection = DB::connection(Passport::client()->getConnectionName());
        $outside = $connection->transactionLevel();

        $level = AiConnector::withClientLock(null, static fn (): int => $connection->transactionLevel());

        self::assertSame($outside + 1, $level);
        self::assertSame($outside, $connection->transactionLevel());
    }
}
