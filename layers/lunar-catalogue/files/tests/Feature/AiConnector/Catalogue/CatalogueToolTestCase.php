<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Domain\AiConnector\ConnectorLevel;
use App\Infrastructure\Models\CataloguePendingChange;
use App\Infrastructure\Models\Staff;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AiConnector\InteractsWithLunarCatalogue;
use Tests\TestCase;

/** What the tests of the catalogue tools share: a shop, an administrator whose assistant is connected at a level, and the two ways a tool answers. */
abstract class CatalogueToolTestCase extends TestCase
{
    use InteractsWithLunarCatalogue {
        callConnectorTool as protected callConnectorToolWithoutVersion;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop();
    }

    /**
     * Calls a tool of the connection. A proposal for a product sends the `version` that `get_product` returns, as an assistant has to: the
     * helper reads it first (a test that sends its own `version`, or calls callConnectorToolWithoutVersion(), is left as it is).
     *
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    protected function callConnectorTool(string $tool, array $arguments = [], ?string $token = null): TestResponse
    {
        if (in_array($tool, ['propose_product_texts', 'propose_product_collections'], true) && isset($arguments['product_id']) && ! array_key_exists('version', $arguments)) {
            $version = $this->callConnectorToolWithoutVersion('get_product', ['product_id' => $arguments['product_id']], $token)->json('result.structuredContent.version');

            if (is_string($version)) {
                $arguments['version'] = $version;
            }
        }

        return $this->callConnectorToolWithoutVersion($tool, $arguments, $token);
    }

    /** The revision of a pending change, which a person decides on. */
    protected function revision(int $changeId): int
    {
        return CataloguePendingChange::query()->whereKey($changeId)->value('revision') ?? 1;
    }

    protected function connect(ConnectorLevel $level = ConnectorLevel::Propose, string $assistant = 'Claude'): Staff
    {
        $admin = $this->staff(firstName: 'Jana', lastName: 'Nováková');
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
