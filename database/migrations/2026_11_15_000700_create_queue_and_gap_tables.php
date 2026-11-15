<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The review queue and gaps on the knowledge desk (S6 part 3, system plan A10 and A11;
| docs/KNOWLEDGE.md "Knowledge desk, part 3").
| cards.assignee_id: a person the card was given to (users.id). Empty: the card reaches everyone
|   who holds its topic (App\Knowledge\Routing). An assignee who can no longer review cards
|   (left, paused, lost R1) does not hold the card: it goes back to the topic's people.
| gaps: what the knowledge does not cover yet, and where it came from: a family question the facts
|   cannot answer (from drafts.notes), a fact with no source left, a product without a stored
|   datasheet. Found and closed without AI after each build of the cards; a person may dismiss one.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->unsignedBigInteger('assignee_id')->nullable()->after('status');
            $table->unsignedBigInteger('assigned_by')->nullable()->after('assignee_id');
            $table->timestamp('assigned_at')->nullable()->after('assigned_by');
            $table->string('assign_note', 255)->nullable()->after('assigned_at');

            $table->index(['tenant_id', 'assignee_id', 'status']);
        });

        Schema::create('gaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_family_id');
            $table->char('gap_key', 64);                               // sha256 of kind, family and what it is about
            $table->string('kind', 16);                                // question, no_source, no_datasheet (App\Models\Gap::KINDS)
            $table->string('question', 32)->nullable();                // App\Knowledge\Questions key
            $table->unsignedBigInteger('site_id')->nullable();         // the product
            $table->unsignedBigInteger('fact_id')->nullable();
            $table->string('detail', 300)->nullable();                 // what is missing, in words
            $table->string('status', 16)->default('open');             // open, dismissed, closed
            $table->timestamp('found_at');                             // found, or found again after it was closed
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('dismissed_by')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->string('reason', 300)->nullable();                 // why it is not a gap
            $table->timestamps();

            $table->unique(['tenant_id', 'gap_key']);
            $table->index(['tenant_id', 'status', 'kind', 'id']);
            $table->index(['tenant_id', 'catalog_family_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gaps');
        Schema::table('cards', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'assignee_id', 'status']);
            $table->dropColumn(['assignee_id', 'assigned_by', 'assigned_at', 'assign_note']);
        });
    }
};
