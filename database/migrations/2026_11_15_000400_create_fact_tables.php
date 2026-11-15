<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Facts and the cross-check (S5 part 2, system plan module 7; architecture doc section 6,
| step 5 "Cross-check" and section 5 "Fact fields"; docs/KNOWLEDGE.md).
| facts: what the sources say about one attribute of one product, after names and units
|   are made comparable: the value (from the highest-ranked source), the agreement across
|   sources (single, agree, conflict) and how the value was chosen. Status "draft" until a
|   person reviews it (S6). Rebuilt without AI whenever a reading of the product ends.
| fact_sources: the verified statements behind a fact, each with its source's kind and
|   rank and whether it says the fact's value.
| fact_checks: one row per product: whether its facts must be built again (due), and the
|   result of the last build. "version" grows with every request, so a build that started
|   before a newer request leaves the row due.
| attribute_synonyms: the company's own list of attribute names that mean the same thing.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('site_id');                    // the product's id on the site
            $table->char('fact_key', 64);                             // sha256 of kind, attribute key and (not for specs) value key
            $table->string('kind', 16);                               // as statements.kind
            $table->string('attribute_key', 120);                     // the name as grouped (App\Knowledge\Attributes)
            $table->string('attribute', 120);                         // as the chosen source wrote it
            $table->string('value', 500);
            $table->string('unit', 40)->nullable();
            $table->json('compared')->nullable();                     // how each chosen value was compared, e.g. ["-40, 85 °C"]
            $table->string('agreement', 16);                          // single, agree, conflict, none (no source left)
            $table->string('basis', 8);                               // only, all, rank, tie, none
            $table->unsignedSmallInteger('sources')->default(0);      // distinct sources
            $table->unsignedTinyInteger('top_rank')->default(0);      // rank of the best source (CatalogSource::RANKS)
            $table->string('status', 16)->default('draft');
            $table->char('signature', 64);                            // what the build produced; unchanged builds write nothing
            $table->timestamp('changed_at')->nullable();              // the value or the agreement last changed
            $table->timestamps();

            $table->unique(['tenant_id', 'site_id', 'fact_key']);
            $table->index(['tenant_id', 'site_id', 'agreement', 'id']);
            $table->index(['tenant_id', 'agreement', 'id']);
        });

        Schema::create('fact_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('fact_id');
            $table->unsignedBigInteger('statement_id');
            $table->unsignedBigInteger('catalog_source_id');
            $table->string('source_kind', 16);                        // page, datasheet, manufacturer
            $table->unsignedTinyInteger('rank');
            $table->boolean('agrees');                                // says the fact's value
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'fact_id', 'statement_id']);
            $table->index(['tenant_id', 'statement_id']);
            $table->index(['tenant_id', 'catalog_source_id']);
        });

        Schema::create('fact_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('site_id');
            $table->string('status', 8);                              // due, done, failed
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('statements')->default(0);        // verified statements read by the last build
            $table->unsignedInteger('facts')->default(0);
            $table->unsignedInteger('conflicts')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'site_id']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::create('attribute_synonyms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('alias_key', 120);                         // Attributes::base() of the name as sources write it
            $table->string('target_key', 120);                        // the key it is grouped under
            $table->string('alias', 120);                             // as typed
            $table->string('target', 120);
            $table->unsignedBigInteger('added_by')->nullable();       // user id
            $table->timestamps();

            $table->unique(['tenant_id', 'alias_key']);
            $table->index(['tenant_id', 'target_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attribute_synonyms');
        Schema::dropIfExists('fact_checks');
        Schema::dropIfExists('fact_sources');
        Schema::dropIfExists('facts');
    }
};
