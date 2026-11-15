<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Points (S10 part 1, system plan 15; docs/REWARDS.md).
|
| points_rules: a company's own value for a rule (App\Rewards\Points::RULES)
| or a limit (App\Rewards\Points::LIMITS). A row only once someone changed it;
| the defaults live in code.
|
| points_ledger: every point is one row tied to the logged action that earned
| it (activity_id). A reversal is a row of its own with the opposite points
| and reverses_id; the unique index means a row is reversed once at most.
| Totals are always sums of this table, so they match it by construction.
| fact_id, card_id and task_id say what the points were for, so a fact found
| wrong later takes back what it earned. ref ties the rows of one review
| decision together ("session:S:card:C"), so undoing it reverses exactly those.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('points_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('rule', 24);
            $table->unsignedSmallInteger('value');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'rule']);
        });

        Schema::create('points_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('user_id');                      // who the points are for
            $table->string('rule', 24);                                 // App\Rewards\Points::RULES
            $table->smallInteger('points');                             // negative on a reversal
            $table->unsignedBigInteger('activity_id');                  // the logged action
            $table->unsignedBigInteger('fact_id')->nullable();
            $table->unsignedBigInteger('card_id')->nullable();
            $table->unsignedBigInteger('task_id')->nullable();
            $table->string('ref', 64)->nullable();                      // one review decision
            $table->unsignedBigInteger('reverses_id')->nullable();
            $table->string('reason', 16)->nullable();                   // reversals: App\Rewards\Points::REASONS
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'activity_id']);
            $table->unique(['tenant_id', 'reverses_id']);
            $table->index(['tenant_id', 'user_id', 'created_at']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'id']);
            $table->index(['tenant_id', 'fact_id']);
            $table->index(['tenant_id', 'ref']);
            $table->index(['tenant_id', 'card_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('points_ledger');
        Schema::dropIfExists('points_rules');
    }
};
