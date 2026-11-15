<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Site sync (S9 part 2, system plan A13, W1 and W2; docs/SITE-SYNC.md). The
| company's site pulls change batches made from the public copy, a person on
| the site applies them, and can undo the latest one. Brain Bank never calls
| the site: the connector plugin asks.
|
| site_products: what Brain Bank knows the site shows for each product: the
|   public facts the site applied (as written on the site), with their sha256.
|   Only the reports of the site change it. No row: the site shows nothing.
|   missing: the site said it no longer has the product; it is sent again
|   only when its public facts change.
| site_batches: one change batch: the products whose public facts differ from
|   what the site shows. ready (waiting for the site; a newer one replaces it),
|   applying, applied, undoing, undone, replaced. full: every product is sent
|   again and the site clears products the batch does not name.
| site_batch_items: one product of a batch: set (its whole list of facts) or
|   clear, what the site showed before, what the site was sent when applying
|   (sent) and when undoing (restore). Facts no longer public are never sent.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('site_id');
            $table->json('facts');                                     // [{id, kind, attribute, value, unit}] by id
            $table->char('hash', 64);
            $table->unsignedInteger('facts_count')->default(0);
            $table->boolean('missing')->default(false);                // the site no longer has the product
            $table->unsignedInteger('batch_number');                   // the batch that wrote it on the site
            $table->timestamp('updated_at')->nullable();

            $table->unique(['tenant_id', 'site_id']);
        });

        Schema::create('site_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('status', 12);                              // App\Models\SiteBatch::STATUSES
            $table->boolean('full')->default(false);
            $table->unsignedInteger('products_set')->default(0);       // products whose list is written
            $table->unsignedInteger('products_cleared')->default(0);   // products that lose every fact
            $table->unsignedInteger('facts')->default(0);              // facts in the lists written
            $table->unsignedInteger('facts_removed')->default(0);      // facts the site shows that leave or change value
            $table->unsignedInteger('more')->default(0);               // products left for the next batch
            $table->unsignedInteger('public_batch')->default(0);       // the public copy's batch when prepared
            $table->char('digest', 64);
            $table->unsignedBigInteger('prepared_by')->nullable();     // null: prepared by Brain Bank itself
            $table->string('site_user', 120)->nullable();              // who applied it on the site
            $table->timestamp('started_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->unsignedInteger('written')->default(0);
            $table->unsignedInteger('missing')->default(0);            // products the site no longer has
            $table->string('undo_user', 120)->nullable();
            $table->timestamp('undo_started_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->unsignedInteger('restored')->default(0);           // facts put back by the undo
            $table->unsignedInteger('left_out')->default(0);           // facts the undo could not put back (no longer public)
            $table->string('plugin_version', 20)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::create('site_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('site_batch_id');
            $table->unsignedBigInteger('site_id');
            $table->string('action', 8);                               // set, clear
            $table->json('facts')->nullable();                         // set: the list as prepared
            $table->json('before')->nullable();                        // what the site showed (null: nothing)
            $table->json('sent')->nullable();                          // what the site was sent to write
            $table->timestamp('sent_at')->nullable();
            $table->json('restore')->nullable();                       // what the undo puts back
            $table->timestamp('restore_at')->nullable();

            $table->unique(['tenant_id', 'site_batch_id', 'site_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_batch_items');
        Schema::dropIfExists('site_batches');
        Schema::dropIfExists('site_products');
    }
};
