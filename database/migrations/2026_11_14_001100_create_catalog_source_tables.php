<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Sources and their snapshots (S4 part 4, system plan A9, architecture doc section 6 step 2,
| docs/CATALOG.md "Sources and snapshots").
| source_hosts: the company's allowed outside sources (manufacturer sites, standards bodies,
|   the regulator). Brain Bank fetches nothing from a host that is not on this list.
| catalog_sources: one address that says something about one product (by the product's id on
|   the site): its page, a datasheet, a manufacturer page. Kept across exports, so a source's
|   history survives a new send. origin "site" = the site's own files, sent by the connector
|   (Brain Bank never calls the site); "outside" = fetched by Brain Bank from an allowed host.
| catalog_snapshots: one stored copy of a source, on the tenant_files disk, named by its
|   sha256. A new row only when the content changed.
| The family gets the state of its last "find sources" run.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_hosts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('host', 191);
            $table->unsignedBigInteger('added_by')->nullable();             // user id; no key, so the only index starts with tenant_id
            $table->timestamps();

            $table->unique(['tenant_id', 'host']);
        });

        Schema::create('catalog_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('site_id');                    // the product's id on the site
            $table->string('kind', 16);                               // page, datasheet, manufacturer
            $table->string('origin', 8);                              // site, outside
            $table->string('url', 1000);
            $table->char('url_hash', 64);                             // sha256 of url, for the unique key
            $table->string('host', 191);
            $table->string('status', 16);                             // waiting, stored, failed, blocked
            $table->unsignedBigInteger('latest_snapshot_id')->nullable();
            $table->unsignedInteger('snapshots')->default(0);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('checked_at')->nullable();              // content last confirmed
            $table->string('error', 255)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'site_id', 'url_hash']);
            $table->index(['tenant_id', 'status', 'origin', 'last_attempt_at'], 'catalog_sources_queue');
            $table->index(['tenant_id', 'host', 'status']);
            $table->index(['tenant_id', 'url_hash']);
        });

        Schema::create('catalog_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_source_id');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('bytes');
            $table->string('mime', 100);
            $table->string('path', 255);                              // on the tenant_files disk
            $table->unsignedSmallInteger('http_status')->nullable();  // outside fetches only
            $table->string('final_url', 1000)->nullable();            // after redirects
            $table->string('received_from', 8);                       // site, outside
            $table->timestamp('fetched_at');

            $table->index(['tenant_id', 'catalog_source_id', 'id']);
            $table->index(['tenant_id', 'sha256']);
        });

        Schema::table('catalog_families', function (Blueprint $table) {
            $table->string('sources_status', 16)->nullable()->after('defect_counts');   // queued, running, done, failed
            $table->unsignedBigInteger('sources_export_id')->nullable()->after('sources_status');
            $table->timestamp('sources_at')->nullable()->after('sources_export_id');
            $table->string('sources_error', 255)->nullable()->after('sources_at');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_families', function (Blueprint $table) {
            $table->dropColumn(['sources_status', 'sources_export_id', 'sources_at', 'sources_error']);
        });
        Schema::dropIfExists('catalog_snapshots');
        Schema::dropIfExists('catalog_sources');
        Schema::dropIfExists('source_hosts');
    }
};
