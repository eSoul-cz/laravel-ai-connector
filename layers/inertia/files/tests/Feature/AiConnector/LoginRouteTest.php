<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class LoginRouteTest extends TestCase
{
    use InteractsWithConnector;

    public function test_a_guest_at_the_authorize_step_is_sent_to_the_sign_in_of_the_application(): void
    {
        $this->guestAtAuthorizeStepWithTheLoginOfEnvExample()->assertRedirect(route('login'));
    }
}
