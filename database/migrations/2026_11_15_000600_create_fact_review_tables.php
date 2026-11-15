<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The knowledge desk, part 1 (S6, system plan screens A7 and A8, switches K1 to K3;
| docs/KNOWLEDGE.md "Knowledge desk").
| facts gain what a person decided: the status (approved, corrected, rejected, or "changed"
|   when the sources moved after a review), the person's own value when they corrected it,
|   who reviewed it and when, and its visibility (internal until someone with K3 makes it
|   public; the publish gate of S9 checks the signed policy again before anything leaves).
| fact_events: the history of each fact, never edited: what the cross-check found or changed,
|   and every decision a person made, with the value before and after and the reason. A bulk
|   approval shares one batch id, so it can be undone as one.
| Facts that exist already get a "found" event, so every fact has a history from the start.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facts', function (Blueprint $table) {
            $table->string('visibility', 8)->default('internal')->after('status');   // internal, public
            $table->string('own_value', 500)->nullable()->after('unit');             // a person's correction
            $table->string('own_unit', 40)->nullable()->after('own_value');
            $table->unsignedBigInteger('reviewed_by')->nullable()->after('changed_at');
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');

            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'visibility', 'id']);
        });

        Schema::create('fact_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('fact_id');
            $table->string('action', 24);                             // App\Models\FactEvent::ACTIONS
            $table->unsignedBigInteger('user_id')->nullable();        // null: Brain Bank's cross-check
            $table->char('batch', 36)->nullable();                    // a bulk approval
            $table->json('before')->nullable();                       // value, unit, agreement, sources, status, visibility
            $table->json('after')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'fact_id', 'id']);
            $table->index(['tenant_id', 'batch']);
        });

        DB::statement(
            "INSERT INTO fact_events (tenant_id, fact_id, action, after, created_at)
             SELECT tenant_id, id, 'found', JSON_OBJECT('value', value, 'unit', unit, 'agreement', agreement, 'sources', sources), created_at FROM facts"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('fact_events');
        Schema::table('facts', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status', 'id']);
            $table->dropIndex(['tenant_id', 'visibility', 'id']);
            $table->dropColumn(['visibility', 'own_value', 'own_unit', 'reviewed_by', 'reviewed_at']);
        });
    }
};
