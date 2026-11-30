<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectorLevel;
use App\Infrastructure\AiConnector\StaffPrincipalPolicy;
use App\Infrastructure\Models\CataloguePendingChange;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\Staff;
use Illuminate\Contracts\Auth\Authenticatable;
use Lunar\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;

/** Who may call the catalogue tools, which tools exist and what they promise the assistant. */
final class AccessTest extends CatalogueToolTestCase
{
    private const array READ = ['list_products', 'get_product', 'list_collections', 'list_product_types', 'list_languages', 'list_pending_changes'];

    private const array PROPOSE = ['propose_product_texts', 'propose_product_collections', 'create_product_draft'];

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function calls(): array
    {
        return [
            'list_products' => ['list_products', []],
            'get_product' => ['get_product', ['product_id' => 1]],
            'list_collections' => ['list_collections', []],
            'list_product_types' => ['list_product_types', []],
            'list_languages' => ['list_languages', []],
            'list_pending_changes' => ['list_pending_changes', []],
            'propose_product_texts' => ['propose_product_texts', ['product_id' => 1, 'version' => 'abc', 'name' => 'X']],
            'propose_product_collections' => ['propose_product_collections', ['product_id' => 1, 'version' => 'abc', 'collection_ids' => []]],
            'create_product_draft' => ['create_product_draft', ['name' => 'X', 'product_type_id' => 1, 'tax_class_id' => 1]],
        ];
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('calls')]
    public function test_staff_who_are_not_administrators_cannot_call_any_tool_even_with_the_permission_to_manage_products(string $tool, array $arguments): void
    {
        $this->product();
        $member = $this->catalogueStaff();
        $this->actingAsConnector($member, ConnectorLevel::Propose);

        $this->refusal($this->callConnectorTool($tool, $arguments));

        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => $tool, 'user_provider' => 'staff', 'user_id' => $member->id, 'status' => 'denied', 'detail' => 'not_permitted']);
        self::assertSame(0, CataloguePendingChange::query()->count());
        self::assertSame(1, Product::query()->count());
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('calls')]
    public function test_a_customer_never_calls_a_tool_even_with_the_id_of_an_administrator(string $tool, array $arguments): void
    {
        $this->product();
        $admin = $this->staff();
        $customer = $this->customer('Zákazník', $admin->id);
        $this->actingAsConnector($customer, ConnectorLevel::Propose);
        $this->issuedForCustomers();

        $this->callConnectorTool($tool, $arguments)->assertUnauthorized();

        self::assertSame(0, ConnectorToolCall::query()->count());
        self::assertSame(0, CataloguePendingChange::query()->count());
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('calls')]
    public function test_where_a_project_lets_more_staff_connect_the_catalogue_still_needs_the_permission_to_manage_products(string $tool, array $arguments): void
    {
        $product = $this->product();
        $this->useConnectorPrincipalPolicy($this->everyStaffMayConnect());
        $member = $this->catalogueStaff(false);
        $this->actingAsConnector($member, ConnectorLevel::Propose);
        $arguments = array_map(static fn (mixed $value): mixed => $value, [...$arguments, ...(isset($arguments['product_id']) ? ['product_id' => $product->id] : [])]);

        $this->refusal($this->callConnectorTool($tool, $arguments));

        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => $tool, 'user_id' => $member->id, 'status' => 'denied', 'detail' => 'policy']);
        self::assertSame(0, CataloguePendingChange::query()->count());
        self::assertSame(1, Product::query()->count());
    }

    public function test_where_a_project_lets_more_staff_connect_one_with_the_permission_may_use_the_tools(): void
    {
        $product = $this->product();
        $this->useConnectorPrincipalPolicy($this->everyStaffMayConnect());
        $this->actingAsConnector($this->catalogueStaff(), ConnectorLevel::Propose);

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));

        self::assertSame(1, CataloguePendingChange::query()->count());
    }

    public function test_a_connection_that_may_only_read_can_call_every_read_tool_and_none_that_proposes(): void
    {
        $this->connect(ConnectorLevel::Read);
        $product = $this->product();
        $arguments = ['get_product' => ['product_id' => $product->id]];

        foreach (self::READ as $tool) {
            $this->structured($this->callConnectorTool($tool, $arguments[$tool] ?? []));
            $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => $tool, 'effect' => 'read', 'status' => 'succeeded']);
        }

        foreach (self::PROPOSE as $tool) {
            self::assertStringContainsString('read only', $this->refusal($this->callConnectorTool($tool, self::calls()[$tool][1])));
            $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => $tool, 'status' => 'denied', 'detail' => 'read_only']);
        }
    }

    public function test_a_user_who_is_no_longer_an_administrator_is_refused_by_the_catalogue_tools(): void
    {
        $admin = $this->connect();
        $product = $this->product();
        $admin->forceFill(['admin' => false])->save();

        $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'X']));

        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'propose_product_texts', 'status' => 'denied', 'detail' => 'not_permitted']);
        self::assertSame(0, CataloguePendingChange::query()->count());
    }

    public function test_the_server_offers_the_catalogue_tools_with_the_annotations_of_their_effect_and_nothing_that_sets_a_price_or_publishes(): void
    {
        $this->connect();

        $tools = collect($this->connectorRequest('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        self::assertEqualsCanonicalizing(['whoami', ...self::READ, ...self::PROPOSE], $tools->keys()->all());

        foreach ($tools->keys() as $name) {
            self::assertDoesNotMatchRegularExpression('/price|stock|image|publish|delete|remove|approve|apply|discard|order|customer|status/i', (string) $name, "{$name} must not exist");
        }

        foreach (self::READ as $name) {
            self::assertTrue($tools[$name]['annotations']['readOnlyHint'], $name);
        }

        foreach (self::PROPOSE as $name) {
            self::assertFalse($tools[$name]['annotations']['readOnlyHint'], $name);
            self::assertSame([], array_values(array_intersect(['price', 'prices', 'stock', 'status', 'image', 'images', 'sku', 'tax_class', 'brand_id'], array_keys($tools[$name]['inputSchema']['properties']))), $name);
        }

        foreach ($tools as $name => $tool) {
            self::assertFalse($tool['annotations']['destructiveHint'], $name);
            self::assertFalse($tool['annotations']['openWorldHint'], $name);
            self::assertNotSame('', $tool['description']);
        }
    }

    public function test_no_response_of_a_read_tool_carries_a_price_a_stock_level_an_order_or_a_customer(): void
    {
        $this->connect(ConnectorLevel::Read);
        $product = $this->product();
        $product->collections()->attach($this->shopCollection()->id);

        foreach (self::READ as $tool) {
            $body = (string) $this->callConnectorTool($tool, $tool === 'get_product' ? ['product_id' => $product->id] : [])->assertOk()->getContent();

            self::assertDoesNotMatchRegularExpression('/\\\\?"(price|prices|stock|backorder|order|orders|customer|customers|email)\\\\?"\s*:/i', $body, $tool);
        }
    }

    public function test_the_audit_log_of_a_draft_holds_no_text(): void
    {
        $this->connect();

        $this->structured($this->callConnectorTool('create_product_draft', ['name' => 'A very private product', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id]));

        $call = ConnectorToolCall::query()->where('tool', 'create_product_draft')->sole();
        self::assertStringNotContainsString('private', json_encode($call->getAttributes(), JSON_THROW_ON_ERROR));
    }

    /** What a project that lets every staff member connect would write: administrators as before, and anyone who is Lunar staff. */
    private function everyStaffMayConnect(): ConnectorPrincipalPolicy
    {
        return new class(new StaffPrincipalPolicy()) implements ConnectorPrincipalPolicy
        {
            public function __construct(private readonly StaffPrincipalPolicy $staff) {}

            public function mayConnect(Authenticatable $principal): bool
            {
                return $principal instanceof Staff;
            }

            public function isAdministrator(Authenticatable $principal): bool
            {
                return $this->staff->isAdministrator($principal);
            }

            public function displayName(Authenticatable $principal): string
            {
                return $this->staff->displayName($principal);
            }

            public function find(int $id): ?Authenticatable
            {
                return $this->staff->find($id);
            }

            public function findByEmail(string $email): ?Authenticatable
            {
                return $this->staff->findByEmail($email);
            }

            public function displayNames(array $ids): array
            {
                return $this->staff->displayNames($ids);
            }

            public function displayNamesExcept(array $ids): array
            {
                return $this->staff->displayNamesExcept($ids);
            }
        };
    }
}
