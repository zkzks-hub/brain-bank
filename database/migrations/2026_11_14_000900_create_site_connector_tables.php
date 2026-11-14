<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Catalog intake, receiving end (S4 part 1, system plan 12 and 17). docs/CONNECTOR.md.
| site_connectors: one per company. The client site calls in with public_id and signs every
|   request with the secret (HMAC-SHA256, encrypted with APP_KEY here, shown once when made).
| connector_nonces: request ids seen in the last minutes, so a signed request cannot be replayed.
| catalog_exports: one push of one family from the site, sent in numbered chunks, then finished.
| catalog_export_chunks: which chunks arrived, with a hash of each body (a resent chunk must match).
| catalog_items: the products as the site sent them in one export. Exports are never changed
|   after they finish; a new export of the family is a new set of rows.
| catalog_item_bodies: the full fields of each product (big text in its own table).
| catalog_export_id has no foreign key, so every index of these tables starts with tenant_id;
|   exports are not deleted.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_connectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('public_id', 24)->unique();             // sent by the site in every request
            $table->text('secret')->nullable();                     // encrypted; never rendered after it is made
            $table->string('secret_hint', 4)->nullable();
            $table->timestamp('secret_set_at')->nullable();
            $table->string('site_url', 255)->nullable();
            $table->boolean('active')->default(false);
            $table->timestamp('last_contact_at')->nullable();
            $table->string('last_contact_ip', 45)->nullable();
            $table->timestamp('last_refused_at')->nullable();
            $table->string('last_refused_reason', 120)->nullable();
            $table->timestamps();

            $table->unique('tenant_id');
        });

        Schema::create('connector_nonces', function (Blueprint $table) {
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('nonce', 64);
            $table->timestamp('seen_at');

            $table->primary(['tenant_id', 'nonce']);
        });

        Schema::create('catalog_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('export_key', 36);                       // made by the site; a retried start finds the same export
            $table->unsignedBigInteger('family_site_id')->nullable(); // the family's term id on the site
            $table->string('family_slug', 200);
            $table->string('family_name', 200);
            $table->string('status', 16);                            // receiving, complete, failed
            $table->unsignedInteger('chunks_expected');
            $table->unsignedInteger('chunks_received')->default(0);
            $table->unsignedInteger('items_expected');
            $table->unsignedInteger('items_received')->default(0);
            $table->string('site_user', 120)->nullable();            // who started it on the site
            $table->string('site_url', 255)->nullable();
            $table->string('plugin_version', 20)->nullable();
            $table->timestamp('last_chunk_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('failed_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'export_key']);
            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'family_slug', 'id']);
        });

        Schema::create('catalog_export_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_export_id'); // no key: indexes here start with tenant_id
            $table->unsignedInteger('number');
            $table->unsignedInteger('items');
            $table->char('body_sha256', 64);
            $table->timestamp('received_at');

            $table->unique(['tenant_id', 'catalog_export_id', 'number']);
        });

        Schema::create('catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_export_id'); // no key: indexes here start with tenant_id
            $table->unsignedInteger('chunk');
            $table->unsignedBigInteger('site_id');                   // the post id on the site
            $table->string('kind', 24);                              // product
            $table->string('sku', 100)->nullable();
            $table->string('title', 255);
            $table->string('status', 20);                            // the site's post status
            $table->string('url', 500)->nullable();
            $table->timestamp('site_modified_at')->nullable();
            $table->char('fields_sha256', 64);

            $table->unique(['tenant_id', 'catalog_export_id', 'site_id']);
            $table->index(['tenant_id', 'sku']);
            $table->index(['tenant_id', 'site_id']);
        });

        Schema::create('catalog_item_bodies', function (Blueprint $table) {
            $table->foreignId('catalog_item_id')->primary()->constrained('catalog_items')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->longText('fields');                              // JSON, as the site sent it
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_item_bodies');
        Schema::dropIfExists('catalog_items');
        Schema::dropIfExists('catalog_export_chunks');
        Schema::dropIfExists('catalog_exports');
        Schema::dropIfExists('connector_nonces');
        Schema::dropIfExists('site_connectors');
    }
};
