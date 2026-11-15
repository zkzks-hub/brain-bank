<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The review app, part 1 (S7, system plan B2 and B4, sections 5.6, 7 and 15;
| docs/KNOWLEDGE.md "Review app, part 1").
| review_sessions: one sitting of one person: at most App\Knowledge\Review::MAX_CARDS cards or
|   MAX_SECONDS of work, over the whole queue or one family. card_id / shown_at: the card on the
|   person's screen now, so a second reviewer of the same topic is not shown it at the same time.
|   on_behalf: the Super Admin or a platform team account reviewing for the company (plan 5.6),
|   with the reason they gave once at the start.
| reviews: every decision of a session, never edited except to mark it undone: approve, correct,
|   reject (not true), internal (true, staff only), forward (to a person), skip. What the card and
|   its fact were before and after, so an undo puts them back only when nothing changed since.
|   seconds: time on the card; fast: an approval in under App\Knowledge\Review::FAST_SECONDS.
| cards gain who decided and what (outcome), and the corrected text of a drafted answer.
| facts gain a hold: a reviewer asked to keep the fact internal; the desk shows it before
|   anyone makes the fact public.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('catalog_family_id')->nullable();   // one family, or the whole queue
            $table->string('status', 8)->default('open');                  // open, ended
            $table->string('end_reason', 16)->nullable();                  // cards, time, empty, stopped, idle
            $table->boolean('on_behalf')->default(false);
            $table->string('on_behalf_reason', 300)->nullable();
            $table->unsignedBigInteger('card_id')->nullable();             // on the screen now
            $table->timestamp('shown_at')->nullable();
            $table->unsignedSmallInteger('decided')->default(0);           // decisions that count (not skips, not undone)
            $table->unsignedInteger('seconds')->default(0);                // time spent on cards
            $table->timestamp('started_at');
            $table->timestamp('last_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'status']);
            $table->index(['tenant_id', 'user_id', 'started_at']);
            $table->index(['tenant_id', 'status', 'card_id']);
        });

        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('review_session_id');
            $table->unsignedBigInteger('card_id');
            $table->unsignedBigInteger('user_id');
            $table->string('action', 12);                                  // App\Models\Review::ACTIONS
            $table->unsignedBigInteger('fact_id')->nullable();
            $table->unsignedBigInteger('fact_event_id')->nullable();       // the history line this decision wrote
            $table->unsignedBigInteger('forwarded_to')->nullable();        // users.id
            $table->json('before')->nullable();                            // the card (and fact) before
            $table->json('after')->nullable();
            $table->string('statement', 600)->nullable();                  // a drafted answer as corrected
            $table->string('reason', 500)->nullable();
            $table->string('reach', 8);                                    // topic, given, outside, behalf
            $table->unsignedSmallInteger('seconds')->default(0);
            $table->boolean('fast')->default(false);
            $table->timestamp('undone_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'review_session_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'card_id', 'id']);
        });

        Schema::table('cards', function (Blueprint $table) {
            $table->unsignedBigInteger('reviewed_by')->nullable()->after('reviewed_at');
            $table->string('outcome', 12)->nullable()->after('reviewed_by');      // approved, corrected, rejected, internal
            $table->string('final_statement', 600)->nullable()->after('outcome'); // a drafted answer as corrected
        });

        Schema::table('facts', function (Blueprint $table) {
            $table->unsignedBigInteger('held_internal_by')->nullable()->after('visibility');
            $table->timestamp('held_internal_at')->nullable()->after('held_internal_by');
        });
    }

    public function down(): void
    {
        Schema::table('facts', function (Blueprint $table) {
            $table->dropColumn(['held_internal_by', 'held_internal_at']);
        });
        Schema::table('cards', function (Blueprint $table) {
            $table->dropColumn(['reviewed_by', 'outcome', 'final_statement']);
        });
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('review_sessions');
    }
};
