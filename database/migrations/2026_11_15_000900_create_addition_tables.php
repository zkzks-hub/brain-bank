<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The review app, part 2 (S7, system plan B3 and B5, switch R2; architecture doc section 7,
| step 6 "Add"; docs/KNOWLEDGE.md "Review app, part 2").
| additions: text a person of the company wrote about a product family (or one of its products, or
|   one family question). AI splits it into statements (task split_added_text); the person sees them
|   and sends the ones they keep for review. status: queued, running, ready (back to the person),
|   sent, discarded, failed, waiting (AI cannot take the task now). The text is the source: every
|   statement must quote it, and every figure of a statement must be in its quote.
| addition_statements: what the split returned, checked in code: kept or dropped (with the reason).
|   keep: the person's choice before sending. card_id: the card made when it was sent.
| cards gain the addition and its author: kind "added" cards never reach their own author.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('additions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('user_id');                         // the author
            $table->unsignedBigInteger('catalog_family_id');
            $table->unsignedBigInteger('site_id')->nullable();             // one product of the family, or the whole family
            $table->string('question', 32)->nullable();                    // App\Knowledge\Questions key, or anything
            $table->text('text');                                          // at most App\Knowledge\Adding::TEXT_MAX characters
            $table->string('status', 12);                                  // App\Models\Addition::STATUSES
            $table->unsignedTinyInteger('found')->default(0);              // statements the split returned
            $table->unsignedTinyInteger('kept')->default(0);
            $table->unsignedTinyInteger('dropped')->default(0);
            $table->unsignedTinyInteger('sent')->default(0);               // cards made
            $table->decimal('cost', 12, 6)->default(0);
            $table->string('last_run', 36)->nullable();                    // ai_calls.run
            $table->string('prompt_version', 16)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'catalog_family_id', 'id']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::create('addition_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('addition_id');
            $table->unsignedTinyInteger('position');
            $table->string('statement', 600);
            $table->string('quote', 600)->nullable();                      // the author's own words it rests on
            $table->char('topic', 2)->nullable();                          // T1 to T7
            $table->string('question', 32)->nullable();
            $table->unsignedBigInteger('site_id')->nullable();             // the product it is about, when one
            $table->string('result', 8);                                   // kept, dropped
            $table->string('reason', 24)->nullable();                      // why it was dropped (App\Knowledge\Adding::REASONS)
            $table->boolean('keep')->default(true);
            $table->unsignedBigInteger('card_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'addition_id', 'position']);
            $table->index(['tenant_id', 'card_id']);
        });

        Schema::table('cards', function (Blueprint $table) {
            $table->unsignedBigInteger('addition_id')->nullable()->after('draft_id');
            $table->unsignedBigInteger('added_by')->nullable()->after('addition_id');   // users.id: never shown the card
            $table->index(['tenant_id', 'addition_id']);
        });
    }

    public function down(): void
    {
        // Cards of added text cannot stand without their addition: they go, with their decisions.
        $added = DB::table('cards')->where('kind', 'added')->pluck('id');
        foreach ($added->chunk(500) as $ids) {
            DB::table('reviews')->whereIn('card_id', $ids)->delete();
            DB::table('review_sessions')->whereIn('card_id', $ids)->update(['card_id' => null, 'shown_at' => null]);
            DB::table('cards')->whereIn('id', $ids)->delete();
        }
        Schema::table('cards', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'addition_id']);
            $table->dropColumn(['addition_id', 'added_by']);
        });
        Schema::dropIfExists('addition_statements');
        Schema::dropIfExists('additions');
    }
};
