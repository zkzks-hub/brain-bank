<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Task routing, company consent and the call ledger (S3 part 2, system plan 8.1, 8.4, 8.5).
| ai_routes: platform level, one row per task (App\Ai\Tasks): main model, fallback, effort, output limit.
| ai_consents: a company's word that a provider may receive its internal knowledge. The router
|   sends internal work only to a provider whose own switch is on AND that the company allowed.
| ai_calls: the ledger, one row per request sent to a provider (retries, repairs and fallbacks
|   each get their own row, grouped by run). tenant_id is null for platform work (a try on the
|   task's sample input). Append only, like the activity log.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_routes', function (Blueprint $table) {
            $table->id();
            $table->string('task', 48)->unique();
            $table->foreignId('ai_model_id')->nullable()->constrained('ai_models')->restrictOnDelete();
            $table->foreignId('fallback_model_id')->nullable()->constrained('ai_models')->restrictOnDelete();
            $table->string('effort', 16)->default('standard');       // App\Ai\Providers::EFFORT
            $table->unsignedInteger('max_output_tokens')->nullable();   // null: the task's own default
            $table->timestamps();
        });

        Schema::create('ai_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('ai_provider_id')->constrained('ai_providers')->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'ai_provider_id']);
        });

        Schema::create('ai_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $table->uuid('run');                                     // every row of one run() shares it
            $table->unsignedTinyInteger('attempt');                  // 1, 2, ... within the run
            $table->string('task', 48);
            $table->string('prompt_version', 16);
            $table->string('route', 16);                             // main, fallback, chosen (a try on one model)
            $table->string('step', 16);                              // first, retry, repair
            $table->foreignId('ai_provider_id')->nullable()->constrained('ai_providers')->restrictOnDelete();
            $table->foreignId('ai_model_id')->nullable()->constrained('ai_models')->restrictOnDelete();
            $table->string('model', 128)->nullable();                // the model id the provider says answered
            $table->string('effort', 16)->nullable();                // our step: light, standard, deep, maximum
            $table->unsignedInteger('input_tokens')->default(0);     // every input token, cached ones included
            $table->unsignedInteger('cached_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost', 12, 6)->default(0);              // US dollars, from the model's prices at the time
            $table->unsignedInteger('milliseconds')->default(0);
            $table->string('stop', 16)->nullable();                  // App\Ai\AiResult::STOPS
            $table->string('outcome', 16);                           // App\Ai\AiCall::OUTCOMES
            $table->string('error', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'task', 'created_at']);
            $table->index(['ai_provider_id', 'created_at']);
            $table->index('run');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_calls');
        Schema::dropIfExists('ai_consents');
        Schema::dropIfExists('ai_routes');
    }
};
