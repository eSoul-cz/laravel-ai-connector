<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/** A connection ends `tokens.connection_ttl_days` after its approval, however often its tokens are renewed. */
final class ConnectionLifetimeTest extends TestCase
{
    public function test_a_renewed_refresh_token_keeps_the_start_of_the_connection_and_never_outlives_it(): void {
        $this->connect($this->user());
        $start = now()->subDays(80)->startOfSecond();
        DB::table('oauth_refresh_tokens')->update(['connected_at' => $start]);

        $this->refresh()->assertOk();

        $renewed = DB::table('oauth_refresh_tokens')->where('revoked', 0)->first();
        self::assertNotNull($renewed);
        self::assertSame($start->getTimestamp(), self::timestamp($renewed->connected_at));
        self::assertSame($start->addDays(90)->getTimestamp(), self::timestamp($renewed->expires_at));
    }

    public function test_the_last_access_token_ends_with_the_connection(): void {
        $this->connect($this->user());
        DB::table('oauth_refresh_tokens')->update(['connected_at' => now()->subDays(90)->addMinutes(10)]);

        $renewed = $this->refresh()->assertOk();

        self::assertEqualsWithDelta(600, $renewed->json('expires_in'), 5);
        $expiresAt = self::timestamp(DB::table('oauth_access_tokens')->where('revoked', 0)->value('expires_at'));
        self::assertEqualsWithDelta(now()->addMinutes(10)->getTimestamp(), $expiresAt, 5);
    }

    public function test_a_young_connection_gets_the_whole_refresh_lifetime(): void {
        $this->connect($this->user());

        $this->refresh()->assertOk();

        $expiresAt = self::timestamp(DB::table('oauth_refresh_tokens')->where('revoked', 0)->value('expires_at'));
        self::assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $expiresAt, 5);
    }

    /** @return array<string, array{array<string, int>, int, bool}> */
    public static function lifetimes(): array {
        // The array of an application that published the configuration before the key existed replaces the package's whole one.
        $published = ['access_ttl_minutes' => 60, 'refresh_ttl_days' => 30, 'auth_code_ttl_minutes' => 5];

        return [
            'published without the key, before the end' => [$published, 89, true],
            'published without the key, after the end' => [$published, 91, false],
            'configured, before the end' => [[...$published, 'connection_ttl_days' => 7], 6, true],
            'configured, after the end' => [[...$published, 'connection_ttl_days' => 7], 8, false],
        ];
    }

    /** @param  array<string, int>  $tokens */
    #[DataProvider('lifetimes')]
    public function test_a_connection_is_renewed_until_its_end_only(array $tokens, int $days, bool $renewed): void {
        config(['ai-connector.tokens' => $tokens]);
        $this->connect($this->user());
        DB::table('oauth_refresh_tokens')->update(['connected_at' => now()->subDays($days)]);

        $response = $this->refresh();

        if ($renewed) {
            $response->assertOk();

            return;
        }

        $response->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        self::assertSame(1, DB::table('oauth_refresh_tokens')->count());
    }

    public function test_a_connection_from_before_the_column_counts_from_its_next_renewal(): void {
        $this->connect($this->user());
        DB::table('oauth_refresh_tokens')->update(['connected_at' => null]);

        $this->refresh()->assertOk();

        $start = self::timestamp(DB::table('oauth_refresh_tokens')->where('revoked', 0)->value('connected_at'));
        self::assertEqualsWithDelta(now()->getTimestamp(), $start, 5);
    }

    /** @return TestResponse<Response> */
    private function refresh(): TestResponse {
        return $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken]);
    }
}
