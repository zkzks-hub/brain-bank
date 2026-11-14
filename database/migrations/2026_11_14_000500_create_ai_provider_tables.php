<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| AI providers and their models (S3 part 1, system plan 8.2, 8.5).
| Platform tables: the Super Admin connects providers once for every company,
| so there is no tenant_id (docs/TENANCY.md). Which provider a company's
| internal knowledge may reach is decided per company later, with the routes.
| Providers and models are switched off, never deleted: the ledger refers to them.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('kind', 32);                          // App\Ai\Providers::KINDS
            $table->string('base_url', 255);
            $table->text('api_key')->nullable();                 // encrypted with APP_KEY, never sent to the browser
            $table->string('key_hint', 8)->nullable();           // last four characters, for the screen
            $table->json('options')->nullable();                 // request field names for OpenAI-compatible services, timeout
            $table->boolean('internal_knowledge')->default(false); // may receive internal knowledge (plan 8.4)
            $table->boolean('active')->default(true);
            $table->timestamp('tested_at')->nullable();
            $table->boolean('test_ok')->nullable();
            $table->string('test_note', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('ai_models', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_provider_id')->constrained()->restrictOnDelete();
            $table->string('model', 128);                        // the provider's model id
            $table->string('label', 64);
            // US dollars per million tokens, typed in from the provider's price page.
            $table->decimal('input_price', 10, 4)->default(0);
            $table->decimal('cached_input_price', 10, 4)->nullable();
            $table->decimal('output_price', 10, 4)->default(0);
            $table->unsignedInteger('max_output_tokens')->default(8000);
            $table->json('effort');                              // Light, Standard, Deep, Maximum => the provider's setting
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['ai_provider_id', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_models');
        Schema::dropIfExists('ai_providers');
    }
};
