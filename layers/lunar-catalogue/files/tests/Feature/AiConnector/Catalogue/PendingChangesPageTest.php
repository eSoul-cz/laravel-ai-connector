<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Domain\Catalogue\PendingChangeStatus;
use App\Infrastructure\Filament\Pages\CataloguePendingChanges;
use App\Infrastructure\Models\CataloguePendingChange;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Support\Facades\LunarPanel;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Product;

/** "Pending changes" in the Lunar panel (`/admin/catalogue-pending-changes`, guard `staff`): who sees it, the diff, apply and discard. */
final class PendingChangesPageTest extends CatalogueToolTestCase
{
    public function test_the_page_is_one_of_the_lunar_panel_in_the_catalogue_group(): void
    {
        self::assertContains(CataloguePendingChanges::class, LunarPanel::getPanel()->getPages());
        self::assertSame('/admin/catalogue-pending-changes', route('filament.lunar.pages.catalogue-pending-changes', absolute: false));
        self::assertSame(__('lunarpanel::global.sections.catalog'), CataloguePendingChanges::getNavigationGroup());
    }

    public function test_staff_with_the_permission_to_manage_products_and_administrators_open_it_and_see_it_in_the_navigation(): void
    {
        $this->actingAs($this->catalogueStaff(), 'staff')->get('/admin/catalogue-pending-changes')->assertOk()->assertSee('Pending changes');
        self::assertTrue(CataloguePendingChanges::shouldRegisterNavigation());
    }

    public function test_an_administrator_has_every_permission_so_they_open_it_too(): void
    {
        $this->actingAs($this->staff(), 'staff')->get('/admin/catalogue-pending-changes')->assertOk();
    }

    public function test_staff_without_the_permission_do_not_get_in_and_do_not_see_it_in_the_navigation(): void
    {
        $this->actingAs($this->catalogueStaff(false), 'staff')->get('/admin/catalogue-pending-changes')->assertForbidden();
        self::assertFalse(CataloguePendingChanges::shouldRegisterNavigation());
    }

    public function test_a_customer_does_not_get_in_the_panel_at_all(): void
    {
        $admin = $this->staff();

        $this->actingAs($this->customer('Zákazník', $admin->id))->get('/admin/catalogue-pending-changes')->assertRedirect(route('filament.lunar.auth.login'));
    }

    public function test_the_page_is_there_while_the_connector_is_switched_off_so_nothing_proposed_is_lost(): void
    {
        self::assertFalse(config('ai-connector.enabled'));

        $this->actingAs($this->catalogueStaff(), 'staff')->get('/admin/catalogue-pending-changes')->assertOk();
    }

    public function test_the_page_lists_the_waiting_changes_with_who_proposed_them_and_shows_the_old_and_the_new_value_per_language(): void
    {
        $this->connect(assistant: 'Claude');
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'language' => 'en', 'name' => 'New bike']));
        $this->structured($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'collection_ids' => [$this->shopCollection(['cs' => 'Akce'])->id]]));
        $id = CataloguePendingChange::query()->sole()->id;

        $page = Livewire::actingAs($this->catalogueStaff(), 'staff')->test(CataloguePendingChanges::class)
            ->assertSee('Kolo')
            ->assertSee('Name (en)')
            ->assertSee('Collections')
            ->assertSee('Jana Nováková via Claude')
            ->assertSee('Pending');
        [$heading, $content] = $this->modal($page, 'view', $id);

        self::assertSame('Proposed changes of Kolo', $heading);
        self::assertStringContainsString('In the shop now', $content);
        self::assertStringContainsString('Name (en)', $content);
        self::assertStringContainsString('Bike', $content, 'what the shop holds in that language');
        self::assertStringContainsString('New bike', $content, 'what is proposed');
        self::assertStringContainsString('Akce', $content, 'the proposed collection by name');
        self::assertStringNotContainsString('The assistant saw', $content);
    }

    public function test_applying_from_the_page_writes_the_change_and_records_the_decider(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $id = CataloguePendingChange::query()->sole()->id;
        $decider = $this->catalogueStaff();

        Livewire::actingAs($decider, 'staff')->test(CataloguePendingChanges::class)
            ->callTableAction('apply', (string) $id)
            ->assertNotified('The change was applied.')
            ->assertDontSee('Nové kolo');

        self::assertSame('Nové kolo', $this->text($product, 'name', 'cs'));
        self::assertSame(PendingChangeStatus::Applied, CataloguePendingChange::query()->sole()->status);
        self::assertSame($decider->id, CataloguePendingChange::query()->sole()->decided_by_id);
    }

    public function test_a_proposal_that_merges_in_after_the_modal_was_opened_is_not_applied_unseen(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $id = CataloguePendingChange::query()->sole()->id;

        $decider = $this->catalogueStaff();
        $page = Livewire::actingAs($decider, 'staff')->test(CataloguePendingChanges::class)->mountTableAction('apply', (string) $id);
        $content = (string) $page->instance()->getMountedAction()?->getModalContent();
        self::assertStringContainsString('Nové kolo', $content, 'the confirmation shows what is applied');

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'description' => 'Nový popis']));
        // The call of the assistant is another request: the person is still signed in on the page.
        $this->actingAs($decider, 'staff');
        $page->callMountedTableAction()->assertNotified('The change was modified after you opened it, so nothing was done. Review it again and decide.');

        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));
        self::assertSame(PendingChangeStatus::Pending, CataloguePendingChange::query()->sole()->status);

        // Opened again, it shows both entries and can be applied.
        $page->callTableAction('apply', (string) $id)->assertNotified('The change was applied.');
        self::assertSame('Nové kolo', $this->text($product, 'name', 'cs'));
        self::assertSame('<p>Nový popis</p>', $this->text($product, 'description', 'cs'));
    }

    public function test_discarding_from_the_page_leaves_the_product_and_the_history_shows_it(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $id = CataloguePendingChange::query()->sole()->id;

        Livewire::actingAs($this->catalogueStaff(firstName: 'Petr', lastName: 'Schvalovatel'), 'staff')->test(CataloguePendingChanges::class)
            ->callTableAction('discard', (string) $id)
            ->assertNotified('The change was discarded.')
            ->filterTable('status', 'discarded')
            ->assertSee('Discarded')
            ->assertSee('Petr Schvalovatel');

        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));
        self::assertSame(PendingChangeStatus::Discarded, CataloguePendingChange::query()->sole()->status);
    }

    public function test_a_change_that_went_stale_is_marked_and_cannot_be_applied_from_the_page(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $edited = Product::query()->findOrFail($product->id);
        $edited->attribute_data = $edited->attribute_data?->put('name', new TranslatedText(collect(['cs' => new Text('Kolo od člověka')])));
        $edited->save();
        $id = CataloguePendingChange::query()->sole()->id;

        $page = Livewire::actingAs($this->catalogueStaff(), 'staff')->test(CataloguePendingChanges::class)
            ->assertSee('The shop has changed since')
            ->assertTableActionDisabled('apply', (string) $id);
        [, $content] = $this->modal($page, 'view', $id);

        self::assertStringContainsString('Kolo od člověka', $content, 'what the shop holds now');
        self::assertStringContainsString('The assistant saw', $content);
        self::assertStringContainsString('Nové kolo', $content);

        self::assertSame('Kolo od člověka', $this->text($product, 'name', 'cs'));
        self::assertSame(PendingChangeStatus::Pending, CataloguePendingChange::query()->sole()->status);
    }

    public function test_staff_without_the_permission_cannot_decide_even_when_they_call_the_action(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));

        Livewire::actingAs($this->catalogueStaff(false), 'staff')->test(CataloguePendingChanges::class)->assertForbidden();

        self::assertSame(PendingChangeStatus::Pending, CataloguePendingChange::query()->sole()->status);
        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));
    }

    public function test_the_page_is_in_czech_and_english(): void
    {
        $english = require base_path('lang/en/ai-connector-catalogue.php');
        $czech = require base_path('lang/cs/ai-connector-catalogue.php');

        self::assertSame(array_keys($english['page']), array_keys($czech['page']));
        self::assertSame(array_keys($english['statuses']), array_keys($czech['statuses']));
        self::assertSame(array_keys($english['fields']), array_keys($czech['fields']));

        app()->setLocale('cs');
        $this->actingAs($this->catalogueStaff(), 'staff')->get('/admin/catalogue-pending-changes')->assertOk()->assertSee('Čekající změny');
    }

    /**
     * The heading and the content of the modal of a table action, as the panel renders them.
     *
     * @param  Testable  $page
     * @return array{0: string, 1: string}
     */
    private function modal($page, string $action, int $id): array
    {
        $action = $page->mountTableAction($action, (string) $id)->instance()->getMountedAction();
        self::assertNotNull($action);

        return [(string) $action->getModalHeading(), (string) $action->getModalContent()];
    }
}
