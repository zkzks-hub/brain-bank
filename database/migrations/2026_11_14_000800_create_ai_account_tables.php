<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Model, effort and budget per account, and boosts (S3 part 4, system plan 8.7).
| settings: platform settings, one JSON value per key (App\Models\Setting).
| departments.ai_*: the AI defaults of the people in a department. ai_model_id has no foreign
|   key here or on memberships, so every index of these tables still starts with tenant_id;
|   models are switched off, never deleted, and the router skips a switched-off model.
| memberships.ai_*: a person's own AI settings in one company; used when ai_custom is on,
|   otherwise the department's defaults apply. Model null: the task's routing.
|   Effort null: the task's step. Ceiling null: no ceiling. Budget null: no budget.
| ai_boosts: more effort for one person, for one task or all their AI features, with a reason,
|   an expiry and a cost limit. A member can ask; the CEO or the Super Admin grants.
| ai_calls.personal: the request came from a person's own AI feature and counts toward
|   their monthly budget, unless it ran under a boost (ai_boost_id), which has its own limit.
| ai_spend gets scope "account" (ref "tenant_id:user_id") for the monthly budgets.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value');
            $table->timestamp('updated_at')->nullable();
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->unsignedBigInteger('ai_model_id')->nullable()->after('platform_team'); // no key: indexes here start with tenant_id
            $table->string('ai_effort', 16)->nullable()->after('ai_model_id');
            $table->string('ai_effort_ceiling', 16)->nullable()->after('ai_effort');
            $table->decimal('ai_monthly_usd', 10, 2)->nullable()->after('ai_effort_ceiling');
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->boolean('ai_custom')->default(false)->after('permissions');
            $table->unsignedBigInteger('ai_model_id')->nullable()->after('ai_custom');
            $table->string('ai_effort', 16)->nullable()->after('ai_model_id');
            $table->string('ai_effort_ceiling', 16)->nullable()->after('ai_effort');
            $table->decimal('ai_monthly_usd', 10, 2)->nullable()->after('ai_effort_ceiling');
        });

        Schema::create('ai_boosts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('membership_id')->constrained('memberships')->restrictOnDelete();
            $table->string('task', 48)->nullable();                  // null: all of the person's AI features
            $table->string('effort', 16);                            // App\Ai\Providers::EFFORT
            $table->foreignId('ai_model_id')->nullable()->constrained('ai_models')->restrictOnDelete(); // Super Admin only
            $table->decimal('cost_limit', 10, 2)->nullable();        // US dollars; set when granted
            $table->timestamp('expires_at')->nullable();             // set when granted
            $table->string('status', 16);                            // requested, granted, declined, revoked
            $table->string('request_reason', 500)->nullable();       // the person's words when they asked
            $table->string('reason', 500)->nullable();               // the granter's reason, or why it was declined
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['membership_id', 'status']);
        });

        Schema::table('ai_calls', function (Blueprint $table) {
            $table->boolean('personal')->default(false)->after('user_id');
            $table->foreignId('ai_boost_id')->nullable()->after('personal')->constrained('ai_boosts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('ai_spend')->where('scope', 'account')->delete();
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->dropForeign(['ai_boost_id']);
            $table->dropColumn(['personal', 'ai_boost_id']);
        });
        Schema::dropIfExists('ai_boosts');
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn(['ai_custom', 'ai_model_id', 'ai_effort', 'ai_effort_ceiling', 'ai_monthly_usd']);
        });
        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn(['ai_model_id', 'ai_effort', 'ai_effort_ceiling', 'ai_monthly_usd']);
        });
        Schema::dropIfExists('settings');
    }
};
