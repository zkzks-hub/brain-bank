<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Publishing (S9 part 1, system plan A12 and the CEO's sign-off; architecture
| doc section 8; docs/PUBLISHING.md). The core side; the public copy itself is
| in the public database (next migration).
|
| publish_policies: the policy table, one row per version. A proposal (draft)
|   is signed by a company member with K5; signing replaces the version before.
|   rules: fact kind => public | internal.
| publish_batches: one publish batch: what would change in the public copy,
|   prepared (K4), signed (K5, never by the person who prepared it), published
|   by a background job, and rolled back while it is the latest one.
|   digest: what the list held when prepared; signing refuses a list that the
|   knowledge has changed since.
| publish_items: one fact of a batch: add, change or remove, with the public
|   row before and after, and what happened to it (outcome).
| publish_withdrawals: a fact taken out of the public copy at once, without a
|   batch, because it may no longer be shown (made internal, not approved any
|   more, held, its kind internal, its value changed, or gone).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publish_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 12);                              // draft, signed, replaced, discarded
            $table->json('rules');                                     // kind => public | internal
            $table->unsignedBigInteger('proposed_by')->nullable();
            $table->unsignedBigInteger('signed_by')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->unsignedBigInteger('ended_by')->nullable();        // discarded by
            $table->timestamps();

            $table->unique(['tenant_id', 'version']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::create('publish_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('status', 16);                              // App\Models\PublishBatch::STATUSES
            $table->unsignedBigInteger('publish_policy_id');
            $table->unsignedInteger('added')->default(0);
            $table->unsignedInteger('changed')->default(0);
            $table->unsignedInteger('removed')->default(0);
            $table->unsignedInteger('more')->default(0);              // differences left for the next batch
            $table->unsignedInteger('skipped')->default(0);           // left out when published: no longer allowed
            $table->unsignedInteger('restored')->default(0);          // removals put back by the roll back
            $table->unsignedInteger('left_out')->default(0);          // changes and removals the roll back could not put back
            $table->char('digest', 64);
            $table->unsignedBigInteger('prepared_by')->nullable();
            $table->unsignedBigInteger('signed_by')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('rolled_back_by')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->string('reason', 500)->nullable();                 // why it was rolled back
            $table->unsignedBigInteger('ended_by')->nullable();        // discarded by
            $table->string('error', 255)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::create('publish_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('publish_batch_id');
            $table->unsignedBigInteger('fact_id');
            $table->unsignedBigInteger('site_id');
            $table->string('action', 8);                               // add, change, remove
            $table->json('before')->nullable();                        // the public row as it was (change, remove)
            $table->json('after')->nullable();                         // the public row to write (add, change)
            $table->string('outcome', 12)->nullable();                 // published, skipped, undone, restored, left_out

            $table->unique(['tenant_id', 'publish_batch_id', 'fact_id']);
            $table->index(['tenant_id', 'publish_batch_id', 'action', 'id']);
            $table->index(['tenant_id', 'fact_id']);
        });

        Schema::create('publish_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('fact_id');
            $table->unsignedBigInteger('site_id');
            $table->string('reason', 16);                              // App\Publishing\PublicCopy::REASONS
            $table->json('row');                                       // the public row taken out
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'id']);
            $table->index(['tenant_id', 'fact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publish_withdrawals');
        Schema::dropIfExists('publish_items');
        Schema::dropIfExists('publish_batches');
        Schema::dropIfExists('publish_policies');
    }
};
