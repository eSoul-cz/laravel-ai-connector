<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Domain\AiConnector\ConnectorLevel;
use App\Infrastructure\Models\User;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class RateLimitTest extends TestCase
{
    use InteractsWithConnector;

    public function test_calls_are_limited_per_connection(): void
    {
        config()->set('ai-connector.rate_limits', ['per_token_per_minute' => 2, 'per_user_per_minute' => 100]);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAsConnector($admin, ConnectorLevel::Read, 'Claude');
        $this->callConnectorTool('whoami')->assertOk();
        $this->callConnectorTool('whoami')->assertOk();
        $this->callConnectorTool('whoami')->assertTooManyRequests();

        // Another assistant of the same person has a bucket of its own.
        $this->actingAsConnector($admin, ConnectorLevel::Read, 'ChatGPT');
        $this->callConnectorTool('whoami')->assertOk();
    }

    public function test_calls_are_limited_per_user_over_all_their_assistants(): void
    {
        config()->set('ai-connector.rate_limits', ['per_token_per_minute' => 100, 'per_user_per_minute' => 2]);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAsConnector($admin, ConnectorLevel::Read, 'Claude');
        $this->callConnectorTool('whoami')->assertOk();
        $this->actingAsConnector($admin, ConnectorLevel::Read, 'ChatGPT');
        $this->callConnectorTool('whoami')->assertOk();
        $this->callConnectorTool('whoami')->assertTooManyRequests();

        // Somebody else is not affected.
        $this->actingAsConnector(User::factory()->create(['is_admin' => true]));
        $this->callConnectorTool('whoami')->assertOk();
    }

    public function test_the_per_minute_limits_come_from_the_environment_setting(): void
    {
        self::assertSame(config('ai-connector.rate_limits.per_token_per_minute') * 2, config('ai-connector.rate_limits.per_user_per_minute'));
    }
}
