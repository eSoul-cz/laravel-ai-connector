<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Cms;

use App\Domain\AiConnector\ConnectorLevel;
use App\Infrastructure\Models\User;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

/** What the tests of the content tools share: an admin whose assistant is connected at a level, and the two ways a tool answers. */
abstract class CmsToolTestCase extends TestCase
{
    use InteractsWithConnector;

    protected function connect(ConnectorLevel $level = ConnectorLevel::Propose, string $assistant = 'Claude'): User
    {
        $admin = User::factory()->create(['is_admin' => true, 'name' => 'Jana Nováková']);
        $this->actingAsConnector($admin, $level, $assistant);

        return $admin;
    }

    /**
     * The structured content of a call that succeeded.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    protected function structured(TestResponse $response): array
    {
        $response->assertOk();
        self::assertFalse($this->connectorCallFailed($response), 'The tool answered an error: ' . $response->getContent());

        $content = $response->json('result.structuredContent');
        self::assertIsArray($content);

        return $content;
    }

    /**
     * The message of a call that the tool refused.
     *
     * @param  TestResponse<Response>  $response
     */
    protected function refusal(TestResponse $response): string
    {
        $response->assertOk();
        self::assertTrue($this->connectorCallFailed($response), 'The tool should have refused: ' . $response->getContent());

        return (string) $response->json('result.content.0.text');
    }
}
