<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Lunar;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\Providers\AiConnectorLunarServiceProvider;
use App\Infrastructure\AiConnector\StaffPrincipalPolicy;
use App\Infrastructure\Models\Staff;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Contracts\OAuthenticatable;
use Lunar\Admin\Models\Staff as LunarStaff;
use Tests\Support\AiConnector\InteractsWithLunarStaff;
use Tests\Support\Architecture\ConnectorToolRules;
use Tests\TestCase;

final class PanelWiringTest extends TestCase
{
    use InteractsWithLunarStaff;

    public function test_the_principals_are_the_staff_not_the_customers(): void
    {
        self::assertSame('staff', config('ai-connector.web_guard'));
        self::assertSame('staff', AiConnector::userProvider());
        self::assertInstanceOf(StaffPrincipalPolicy::class, app(ConnectorPrincipalPolicy::class));
    }

    public function test_the_defaults_are_the_lines_of_env_example(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));
        $variables = [
            'ai-connector.web_guard' => 'AI_CONNECTOR_WEB_GUARD',
            'ai-connector.user_provider' => 'AI_CONNECTOR_USER_PROVIDER',
            'ai-connector.principal_policy' => 'AI_CONNECTOR_PRINCIPAL_POLICY',
        ];

        foreach (AiConnectorLunarServiceProvider::DEFAULTS as $key => $default) {
            preg_match('/^' . $variables[$key] . '=(\S+)$/m', $example, $matches);

            self::assertSame($default, $matches[1] ?? null, "{$variables[$key]} of .env.example is not the default of {$key}.");
        }
    }

    public function test_the_staff_provider_finds_the_model_with_tokens_and_the_panel_signs_it_in(): void
    {
        $staff = $this->staff();
        $provider = app('auth')->createUserProvider('staff');

        self::assertSame(Staff::class, config('auth.providers.staff.model'));
        self::assertInstanceOf(Staff::class, $provider?->retrieveById($staff->id));
        self::assertInstanceOf(OAuthenticatable::class, $provider->retrieveById($staff->id));
        self::assertSame('staff', config('auth.guards.staff.provider'));
        self::assertTrue(Route::has('filament.lunar.auth.login'));
    }

    public function test_the_customer_user_is_no_oauth_principal(): void
    {
        self::assertNotInstanceOf(OAuthenticatable::class, $this->customer());
    }

    public function test_the_staff_model_keeps_the_morph_name_lunar_stores_roles_and_activity_under(): void
    {
        self::assertSame('staff', new Staff()->getMorphClass());
        self::assertSame('staff', new LunarStaff()->getMorphClass());
    }

    public function test_the_tools_may_name_the_staff_and_not_the_customer(): void
    {
        self::assertSame([Staff::class], ConnectorToolRules::allowedModels());
    }
}
