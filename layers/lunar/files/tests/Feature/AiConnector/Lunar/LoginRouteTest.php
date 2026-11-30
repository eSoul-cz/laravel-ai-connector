<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Lunar;

use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class LoginRouteTest extends TestCase
{
    use InteractsWithConnector;

    public function test_a_guest_at_the_authorize_step_is_sent_to_the_login_of_the_lunar_panel(): void
    {
        $this->guestAtAuthorizeStepWithTheLoginOfEnvExample()->assertRedirect(route('filament.lunar.auth.login'));
    }
}
