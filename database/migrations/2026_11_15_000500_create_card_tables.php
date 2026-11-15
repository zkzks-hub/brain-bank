<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Drafts and review cards (S5 part 3, system plan 5.3 and 13; architecture doc section 6,
| steps 6 "Draft tier B" and 7 "Queue"; docs/KNOWLEDGE.md, part 3).
| drafts: the drafting of a family's questions (tier B), one row per family: one AI request
|   per question, its progress, the answers kept and dropped, and the cost.
| cards: one thing a person reviews. Built without AI from the facts (a conflict, a claim only
|   the site's page makes) or from a drafted answer. Each has a topic (T1 to T7) that decides
|   who it reaches, and a lane that orders the queue: conflicts first, then drafts, then claims.
| card_facts: the facts a card rests on (the evidence: every fact has verified quotes).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_family_id');
            $table->unsignedBigInteger('catalog_export_id');           // the export whose facts were sent
            $table->string('status', 16);                              // queued, running, done, failed, waiting
            $table->json('plan');                                      // question keys, in order
            $table->unsignedTinyInteger('questions_done')->default(0);
            $table->unsignedSmallInteger('facts')->default(0);         // facts sent with each question
            $table->unsignedSmallInteger('found')->default(0);         // answers the model gave
            $table->unsignedSmallInteger('kept')->default(0);
            $table->unsignedSmallInteger('dropped')->default(0);
            $table->json('notes')->nullable();                         // per question: what is missing, answers dropped and why
            $table->decimal('cost', 12, 6)->default(0);
            $table->string('last_run', 36)->nullable();                // ai_calls.run
            $table->string('prompt_version', 16)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'catalog_family_id']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::create('cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_family_id');
            $table->char('card_key', 64);                              // sha256: one card per fact, or per drafted answer
            $table->string('kind', 16);                                // conflict, claim, draft
            $table->char('topic', 2);                                  // T1 to T7 (App\Access\Permissions)
            $table->unsignedTinyInteger('lane');                       // queue order (App\Models\Card::LANES)
            $table->unsignedBigInteger('site_id')->nullable();         // the product (fact cards)
            $table->unsignedBigInteger('fact_id')->nullable();         // the fact (fact cards)
            $table->string('question', 32)->nullable();                // App\Knowledge\Questions key (drafts)
            $table->string('statement', 600)->nullable();              // the drafted answer (drafts)
            $table->string('status', 16)->default('open');             // open, changed, done, retired
            $table->string('note', 255)->nullable();                   // why it changed
            $table->char('signature', 64);                             // what the card shows; a change re-opens a reviewed card
            $table->unsignedBigInteger('draft_id')->nullable();
            $table->timestamp('opened_at')->nullable();                // made, or opened again after a change
            $table->timestamp('reviewed_at')->nullable();              // a person decided (the review app, S7)
            $table->timestamps();

            $table->unique(['tenant_id', 'card_key']);
            $table->index(['tenant_id', 'catalog_family_id', 'status', 'lane', 'id']);
            $table->index(['tenant_id', 'status', 'topic', 'lane', 'id']);
            $table->index(['tenant_id', 'fact_id']);
        });

        Schema::create('card_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('card_id');
            $table->unsignedBigInteger('fact_id');

            $table->unique(['tenant_id', 'card_id', 'fact_id']);
            $table->index(['tenant_id', 'fact_id']);
        });

        Schema::table('catalog_families', function (Blueprint $table) {
            $table->timestamp('cards_at')->nullable();                 // the cards were last built
        });
    }

    public function down(): void
    {
        Schema::table('catalog_families', function (Blueprint $table) {
            $table->dropColumn('cards_at');
        });
        Schema::dropIfExists('card_facts');
        Schema::dropIfExists('cards');
        Schema::dropIfExists('drafts');
    }
};
