<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Statements read from the sources (S5 part 1, system plan module 7; architecture doc
| section 6, steps 3 "Extract" and 4 "Verify the quote"; docs/KNOWLEDGE.md).
| source_texts: the plain text of one stored file, made once per content (sha256) and
|   company, kept on the tenant_files disk next to the file. The quote check reads it.
| extractions: one reading of one source copy (snapshot) for one product: its parts,
|   progress, result counts and AI cost. A new copy of the source is a new reading.
| statements: what the reading found, each with its quote. "verified" when the quote is
|   in the source text and holds the value; "dropped" with the reason otherwise. Dropped
|   rows are kept so the pass rate can be measured; nothing after this step reads them.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->char('sha256', 64);                               // the file's content
            $table->string('status', 16);                             // ok, empty, failed
            $table->string('method', 8);                              // pdf, html, text
            $table->unsignedInteger('chars')->default(0);
            $table->unsignedSmallInteger('pages')->nullable();        // PDFs only
            $table->boolean('cut')->default(false);                   // longer than Text::MAX_CHARS
            $table->string('path', 255)->nullable();                  // on the tenant_files disk
            $table->string('error', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'sha256']);
        });

        Schema::create('extractions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('site_id');                    // the product's id on the site
            $table->unsignedBigInteger('catalog_source_id');
            $table->unsignedBigInteger('catalog_snapshot_id');
            $table->string('status', 16);                             // queued, running, done, skipped, failed, waiting
            $table->unsignedSmallInteger('parts')->nullable();        // parts the text is read in
            $table->unsignedSmallInteger('parts_done')->default(0);
            $table->boolean('partial')->default(false);               // long source: only the parts about the product
            $table->json('plan')->nullable();                         // [start, length] of each part, in bytes of the text
            $table->unsignedInteger('found')->default(0);
            $table->unsignedInteger('verified')->default(0);
            $table->unsignedInteger('dropped')->default(0);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_at')->nullable();                 // a failed part is tried again after this
            $table->decimal('cost', 12, 6)->default(0);               // USD, from the AI ledger
            $table->char('last_run', 36)->nullable();                 // ai_calls.run of the last request
            $table->string('prompt_version', 16)->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();   // user id
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'catalog_source_id', 'catalog_snapshot_id'], 'extractions_unit');
            $table->index(['tenant_id', 'status', 'next_at', 'id'], 'extractions_queue');
            $table->index(['tenant_id', 'site_id', 'status']);
        });

        Schema::create('statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('extraction_id');
            $table->unsignedBigInteger('site_id');
            $table->unsignedBigInteger('catalog_source_id');
            $table->unsignedBigInteger('catalog_snapshot_id');
            $table->unsignedSmallInteger('part');
            $table->string('kind', 16);                               // spec, application, limitation, compatibility, other
            $table->string('attribute', 120);
            $table->string('value', 500);
            $table->string('unit', 40)->nullable();
            $table->string('quote', 1000);
            $table->string('result', 16);                             // verified, dropped
            $table->string('match_kind', 16)->nullable();             // exact, spacing (verified only)
            $table->string('reason', 24)->nullable();                 // why it was dropped
            $table->unsignedInteger('offset')->nullable();            // where the quote starts in the checked text
            $table->unsignedSmallInteger('page')->nullable();         // PDFs
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'extraction_id', 'id']);
            $table->index(['tenant_id', 'site_id', 'result', 'attribute']);
            $table->index(['tenant_id', 'result', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statements');
        Schema::dropIfExists('extractions');
        Schema::dropIfExists('source_texts');
    }
};
