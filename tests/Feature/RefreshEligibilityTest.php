<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** A connection is renewed only while its user exists and may still connect, the rule of the consent screen. */
final class RefreshEligibilityTest extends TestCase
{
    public function test_an_eligible_user_gets_new_tokens(): void {
        $this->connect($this->user());

        $this->refresh()->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_a_user_who_may_no_longer_connect_gets_no_new_tokens(): void {
        $this->connect($this->user());
        AiConnector::authorizeUsing(static fn (): bool => false);

        $this->refresh()->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        self::assertSame(1, DB::table('oauth_access_tokens')->count());
        self::assertSame(1, DB::table('oauth_refresh_tokens')->count());
    }

    public function test_the_rule_receives_the_user_of_the_connection(): void {
        $alice = $this->user('Alice');
        $this->connect($alice);
        $seen = null;
        AiConnector::authorizeUsing(static function (Authenticatable $candidate) use (&$seen): bool {
            $seen = $candidate->getAuthIdentifier();

            return true;
        });

        $this->refresh()->assertOk();

        self::assertSame($alice->getKey(), $seen);
    }

    public function test_a_deleted_user_gets_no_new_tokens(): void {
        $user = $this->user();
        $this->connect($user);
        $user->delete();

        $this->refresh()->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        self::assertSame(1, DB::table('oauth_access_tokens')->count());
    }

    public function test_a_failing_user_provider_is_a_server_error_not_the_end_of_the_connection(): void {
        $this->connect($this->user());
        Schema::drop('users');

        $this->refresh()->assertServerError();

        self::assertSame(0, DB::table('oauth_refresh_tokens')->where('revoked', 1)->count());
    }

    public function test_a_user_who_may_connect_again_can_use_the_same_refresh_token(): void {
        $this->connect($this->user());
        AiConnector::authorizeUsing(static fn (): bool => false);
        $this->refresh()->assertStatus(400);

        AiConnector::authorizeUsing(static fn (): bool => true);

        $this->refresh()->assertOk();
    }

    /** @return TestResponse<Response> */
    private function refresh(): TestResponse {
        return $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken]);
    }
}
