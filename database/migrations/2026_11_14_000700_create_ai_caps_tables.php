<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Monthly spending caps and the running spend they are checked against (S3 part 3, system plan 8.5).
| ai_caps: one row per cap. scope overall (ref ''), provider (ref = ai_providers.id),
|   task (ref = App\Ai\Tasks name) or company (ref = tenants.id). No row: no cap.
| ai_spend: this month's spend per cap scope, added to in the same transaction as each
|   ledger row (App\Ai\Caps::add), so a check before a request reads one small row
|   instead of summing the ledger. Only rows that cost something are added.
| Months are calendar months in the app's time zone (UTC).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_caps', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 16);                         // overall, provider, task, company
            $table->string('ref', 48)->default('');
            $table->decimal('monthly_usd', 10, 2);
            $table->timestamps();

            $table->unique(['scope', 'ref']);
        });

        Schema::create('ai_spend', function (Blueprint $table) {
            $table->id();
            $table->char('month', 7);                            // 2026-11
            $table->string('scope', 16);
            $table->string('ref', 48)->default('');
            $table->decimal('cost', 14, 6)->default(0);          // US dollars
            $table->unsignedInteger('calls')->default(0);

            $table->unique(['month', 'scope', 'ref']);
        });

        // The usage screen reads a month of the whole ledger.
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->index('created_at');
        });

        // Calls made before this part (tries) count toward this month's caps.
        $month = "date_format(created_at, '%Y-%m')";
        DB::statement("insert into ai_spend (month, scope, ref, cost, calls)
            select {$month}, 'overall', '', sum(cost), count(*) from ai_calls where cost > 0 group by {$month}
            union all
            select {$month}, 'provider', cast(ai_provider_id as char), sum(cost), count(*) from ai_calls
                where cost > 0 and ai_provider_id is not null group by {$month}, ai_provider_id
            union all
            select {$month}, 'task', task, sum(cost), count(*) from ai_calls where cost > 0 group by {$month}, task
            union all
            select {$month}, 'company', cast(tenant_id as char), sum(cost), count(*) from ai_calls
                where cost > 0 and tenant_id is not null group by {$month}, tenant_id");
    }

    public function down(): void
    {
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });
        Schema::dropIfExists('ai_spend');
        Schema::dropIfExists('ai_caps');
    }
};
