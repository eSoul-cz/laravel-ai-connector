<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Domain\Catalogue\PendingChangeModified;
use App\Domain\Catalogue\PendingChangeNotPending;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Domain\Catalogue\StaleProposal;
use App\Domain\CQRS\Command\Catalogue\ApplyPendingChangeCommand;
use App\Domain\CQRS\Command\Catalogue\DiscardPendingChangeCommand;
use App\Infrastructure\Models\CataloguePendingChange;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Auth\Access\AuthorizationException;
use Lunar\Admin\Database\Factories\StaffFactory;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Product;

/** Applying and discarding what an assistant proposed: the right language only, one decision, recorded, refused when stale or not allowed. */
final class PendingChangeDecisionTest extends CatalogueToolTestCase
{
    public function test_applying_writes_the_proposed_language_only_and_records_who_decided_and_when(): void
    {
        $this->connect();
        $product = $this->product(['cs' => 'Kolo', 'en' => 'Bike'], ['cs' => 'Silniční kolo', 'en' => 'A road bike']);
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo', 'description' => 'Nový popis']));
        $decider = $this->catalogueStaff(firstName: 'Petr', lastName: 'Schvalovatel');
        $change = CataloguePendingChange::query()->sole();
        $this->travelTo('2026-12-01 10:00:00');

        $applied = CommandBus::dispatch(new ApplyPendingChangeCommand($decider, $change->id, $this->revision($change->id)));

        self::assertSame(['name:cs', 'description:cs'], $applied->keys);
        self::assertSame('Nové kolo', $this->text($product, 'name', 'cs'));
        self::assertSame('<p>Nový popis</p>', $this->text($product, 'description', 'cs'));
        self::assertSame('Bike', $this->text($product, 'name', 'en'), 'the other language is not touched');
        self::assertSame('A road bike', $this->text($product, 'description', 'en'));

        $change->refresh();
        self::assertSame(PendingChangeStatus::Applied, $change->status);
        self::assertNull($change->open_product_id);
        self::assertSame('staff', $change->decided_by_provider);
        self::assertSame($decider->id, $change->decided_by_id);
        self::assertSame('Petr Schvalovatel', $change->decided_by_name);
        self::assertSame('2026-12-01 10:00:00', $change->decided_at?->format('Y-m-d H:i:s'));
    }

    public function test_applying_a_proposal_for_another_language_keeps_the_default_language(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'language' => 'en', 'name' => 'New bike']));

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));

        self::assertSame('New bike', $this->text($product, 'name', 'en'));
        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));
    }

    public function test_applying_writes_a_language_the_product_did_not_have_and_keeps_the_other_attributes(): void
    {
        $this->connect();
        $product = $this->product(['cs' => 'Kolo'], ['cs' => 'Popis']);
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'language' => 'en', 'name' => 'Bike', 'description' => 'A bike']));

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));

        self::assertSame(['cs' => 'Kolo', 'en' => 'Bike'], $product->refresh()->attribute_data?->get('name')?->getValue()->map(static fn ($text) => $text->getValue())->all());
        self::assertSame('Popis', $this->text($product, 'description', 'cs'));
    }

    public function test_applying_collections_makes_the_product_belong_to_exactly_the_proposed_ones(): void
    {
        $this->connect();
        $product = $this->product();
        $old = $this->shopCollection(['cs' => 'Staré']);
        $new = $this->shopCollection(['cs' => 'Nové']);
        $product->collections()->attach($old->id);
        $this->structured($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'collection_ids' => [$new->id]]));

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));

        self::assertSame([$new->id], $product->collections()->pluck('lunar_collections.id')->all());
    }

    public function test_an_empty_description_clears_the_language(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'description' => '']));

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));

        self::assertNull($this->text($product, 'description', 'cs'));
        self::assertSame('A road bike', $this->text($product, 'description', 'en'));
    }

    public function test_discarding_leaves_the_product_and_records_who_decided(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $decider = $this->catalogueStaff();
        $change = CataloguePendingChange::query()->sole();

        CommandBus::dispatch(new DiscardPendingChangeCommand($decider, $change->id, $this->revision($change->id)));

        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));
        $change->refresh();
        self::assertSame(PendingChangeStatus::Discarded, $change->status);
        self::assertNull($change->open_product_id);
        self::assertSame($decider->id, $change->decided_by_id);
        self::assertNotNull($change->decided_at);

        // After a discard the product has no open change: the next proposal opens a new one.
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Jiné kolo']));
        self::assertSame(2, CataloguePendingChange::query()->count());
    }

    public function test_a_proposal_merged_in_after_the_person_opened_the_change_is_not_decided_unseen(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $change = CataloguePendingChange::query()->sole();
        $shown = $change->revision;

        // The assistant proposes more, into the same change, while the person has the modal open.
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'description' => 'Nový popis']));
        self::assertGreaterThan($shown, $change->refresh()->revision, 'every write of the change moves its revision');

        foreach ([new ApplyPendingChangeCommand($this->catalogueStaff(), $change->id, $shown), new DiscardPendingChangeCommand($this->catalogueStaff(), $change->id, $shown)] as $command) {
            try {
                CommandBus::dispatch($command);
                self::fail('A change that was modified after it was shown must not be decided.');
            } catch (PendingChangeModified) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(PendingChangeStatus::Pending, $change->refresh()->status);
        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));
        self::assertSame('Silniční kolo', $this->text($product, 'description', 'cs'));

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), $change->id, $change->revision));
        self::assertSame('<p>Nový popis</p>', $this->text($product, 'description', 'cs'));
    }

    public function test_a_decision_is_not_recorded_under_the_provider_of_the_connector_for_staff_who_are_not_its_principals(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $change = CataloguePendingChange::query()->sole();
        // Lunar's own staff model, as the panel would sign in under a provider the connector does not use.
        $foreign = StaffFactory::new()->create(['admin' => true]);

        try {
            CommandBus::dispatch(new ApplyPendingChangeCommand($foreign, $change->id, $change->revision));
            self::fail('A decider of another provider must be refused, not recorded under the connector\'s.');
        } catch (AuthorizationException $refused) {
            self::assertStringContainsString('auth provider', $refused->getMessage());
        }

        self::assertSame(PendingChangeStatus::Pending, $change->refresh()->status);
        self::assertNull($change->decided_by_provider);
    }

    public function test_a_change_is_decided_once(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $decider = $this->catalogueStaff();
        $id = CataloguePendingChange::query()->sole()->id;
        CommandBus::dispatch(new ApplyPendingChangeCommand($decider, $id, $this->revision($id)));

        foreach ([new ApplyPendingChangeCommand($decider, $id, $this->revision($id)), new DiscardPendingChangeCommand($decider, $id, $this->revision($id)), new ApplyPendingChangeCommand($decider, 999, $this->revision(999))] as $command) {
            try {
                CommandBus::dispatch($command);
                self::fail('A decided change must not be decided again.');
            } catch (PendingChangeNotPending) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(PendingChangeStatus::Applied, CataloguePendingChange::query()->sole()->status);
    }

    public function test_a_text_that_changed_in_the_shop_since_the_proposal_is_not_overwritten(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo', 'description' => 'Nový popis']));
        // A person edits the name in the panel meanwhile.
        $edited = Product::query()->findOrFail($product->id);
        $edited->attribute_data = $edited->attribute_data?->put('name', new TranslatedText(collect(['cs' => new Text('Kolo od člověka'), 'en' => new Text('Bike')])));
        $edited->save();
        $change = CataloguePendingChange::query()->sole();

        try {
            CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), $change->id, $this->revision($change->id)));
            self::fail('A stale proposal must be refused.');
        } catch (StaleProposal $stale) {
            self::assertStringContainsString('name in cs changed since the proposal', $stale->getMessage());
            self::assertStringContainsString('Nothing was applied', $stale->getMessage());
        }

        self::assertSame('Kolo od člověka', $this->text($product, 'name', 'cs'));
        self::assertSame('Silniční kolo', $this->text($product, 'description', 'cs'), 'not even the entry that was not stale is applied');
        self::assertSame(PendingChangeStatus::Pending, $change->refresh()->status);

        // The new proposal of the same field is based on what the shop holds now, and can be applied.
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), $change->id, $this->revision($change->id)));
        self::assertSame('Nové kolo', $this->text($product, 'name', 'cs'));
    }

    public function test_collections_that_changed_since_the_proposal_are_not_overwritten(): void
    {
        $this->connect();
        $product = $this->product();
        $target = $this->shopCollection();
        $this->structured($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'collection_ids' => [$target->id]]));
        $product->collections()->attach($this->shopCollection(['cs' => 'Jiná'])->id);

        $this->expectException(StaleProposal::class);

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));
    }

    public function test_a_change_of_a_deleted_product_is_not_applied(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $product->delete();

        $this->expectExceptionMessage('no longer exists');

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->catalogueStaff(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));
    }

    public function test_staff_without_the_permission_decide_nothing_but_an_administrator_and_a_holder_of_the_permission_do(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $id = CataloguePendingChange::query()->sole()->id;

        foreach ([new ApplyPendingChangeCommand($this->catalogueStaff(false, 'Bez', 'Práv'), $id, $this->revision($id)), new DiscardPendingChangeCommand($this->catalogueStaff(false, 'Bez', 'Práv'), $id, $this->revision($id))] as $command) {
            try {
                CommandBus::dispatch($command);
                self::fail('Staff without catalog:manage-products must be refused.');
            } catch (AuthorizationException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(PendingChangeStatus::Pending, CataloguePendingChange::query()->sole()->status);
        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->staff(firstName: 'Admin'), $id, $this->revision($id)));
        self::assertSame('Nové kolo', $this->text($product, 'name', 'cs'));
    }

    public function test_a_customer_decides_nothing(): void
    {
        $this->connect();
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));

        $this->expectException(AuthorizationException::class);

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->customer(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));
    }
}
