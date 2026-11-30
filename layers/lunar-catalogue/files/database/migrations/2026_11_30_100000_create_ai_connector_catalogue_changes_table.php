<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The pending changes of the Lunar catalogue: what an assistant proposed for a product, waiting for a person with the permission
        // `catalog:manage-products`. A product has at most one open change; a later proposal is merged into it. No foreign key to the
        // product (Lunar's table has a configurable prefix and soft deletes), and the people are plain values named by auth provider and id,
        // like the audit log of the connector: the history outlives both.
        Schema::create('ai_connector_catalogue_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id')->index();
            // The product while the change is open, null once it is decided: unique, so two proposals cannot open two changes of one product.
            $table->unsignedBigInteger('open_product_id')->nullable()->unique();
            $table->string('status', 16);
            // Per field and language (`name:cs`) and for the collections: the value the assistant saw (`from`) and the proposed one (`to`).
            $table->json('changes');
            // Counts the writes of `changes`: a person decides on the revision they were shown, so a proposal that merged in meanwhile is not
            // applied or discarded unseen.
            $table->unsignedInteger('revision')->default(1);
            $table->string('author_provider', 64);
            $table->unsignedBigInteger('author_id');
            $table->string('author_name');
            $table->string('assistant')->nullable();
            $table->string('decided_by_provider', 64)->nullable();
            $table->unsignedBigInteger('decided_by_id')->nullable();
            $table->string('decided_by_name')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_connector_catalogue_changes');
    }
};
