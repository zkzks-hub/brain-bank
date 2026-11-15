<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The public advisor (S11 part 1; architecture doc section 9; docs/ADVISOR.md),
| in the PUBLIC database, next to the public copy it answers from. Nothing
| here points into the core database; user ids are plain numbers.
|
| advisor_settings: per company, whether the advisor answers and its limits.
| advisor_conversations: one visitor's conversation on the company's site.
|   public_id is the only handle the site ever sees; the visitor is a keyed
|   hash of the id the site gives, never the id itself.
| advisor_messages: one question and its checked answer.
| advisor_days: per company and day, turns and spend, for the daily caps.
*/
return new class extends Migration
{
    protected $connection = 'public';

    public function up(): void
    {
        Schema::connection('public')->create('advisor_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->unique();
            $table->boolean('enabled')->default(false);
            $table->unsignedSmallInteger('conversation_turns');
            $table->unsignedInteger('daily_turns');
            $table->decimal('daily_spend', 8, 2);
            $table->unsignedSmallInteger('retention_days');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::connection('public')->create('advisor_conversations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->char('public_id', 32)->unique();
            $table->char('visitor', 64);
            $table->string('page', 500)->nullable();
            $table->unsignedSmallInteger('turns')->default(0);
            $table->unsignedTinyInteger('unanswered_streak')->default(0);
            $table->json('families')->nullable();
            $table->json('need')->nullable();
            $table->json('products')->nullable();
            $table->string('handoff_reason', 24)->nullable();
            $table->timestamp('handoff_at')->nullable();
            $table->timestamp('lead_at')->nullable();
            $table->decimal('cost', 10, 6)->default(0);
            $table->timestamp('started_at');
            $table->timestamp('last_at');

            $table->index(['tenant_id', 'id']);
            $table->index(['tenant_id', 'last_at']);
            $table->index(['tenant_id', 'visitor', 'started_at']);
            $table->index(['tenant_id', 'handoff_at', 'id']);
        });

        Schema::connection('public')->create('advisor_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedSmallInteger('turn');
            $table->string('question', 500);
            $table->string('status', 16);
            $table->json('answer')->nullable();
            $table->json('sources')->nullable();
            $table->json('products')->nullable();
            $table->json('removed')->nullable();
            $table->string('clarify', 300)->nullable();
            $table->string('missing', 300)->nullable();
            $table->string('handoff_reason', 24)->nullable();
            $table->string('error', 255)->nullable();
            $table->string('rating', 8)->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->decimal('cost', 10, 6)->default(0);
            $table->unsignedInteger('ms')->nullable();
            $table->char('ai_run', 36)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('done_at')->nullable();

            $table->unique(['tenant_id', 'conversation_id', 'turn']);
            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'rating', 'id']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::connection('public')->create('advisor_days', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->date('day');
            $table->unsignedInteger('conversations')->default(0);
            $table->unsignedInteger('turns')->default(0);
            $table->decimal('spend', 10, 6)->default(0);
            $table->string('capped', 16)->nullable();

            $table->unique(['tenant_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::connection('public')->dropIfExists('advisor_days');
        Schema::connection('public')->dropIfExists('advisor_messages');
        Schema::connection('public')->dropIfExists('advisor_conversations');
        Schema::connection('public')->dropIfExists('advisor_settings');
    }
};
