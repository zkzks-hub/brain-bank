<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The public copy (S9 part 1; architecture doc section 8; docs/PUBLISHING.md),
| in the PUBLIC database, which has its own user. The public advisor (S11)
| gets the credentials of this database only, so it can never read internal
| knowledge. Written only by App\Publishing\PublicCopy: a signed publish batch,
| its roll back, and withdrawals. There is no foreign key to the core database.
|
| public_facts: one approved public fact (the company's value: its correction
|   when it made one), keyed by the core fact id.
| public_entities: the products that have at least one public fact: title,
|   code, address on the company's site, and its product families.
| public_meta: per company, the batch the copy comes from.
*/
return new class extends Migration
{
    protected $connection = 'public';

    public function up(): void
    {
        Schema::connection('public')->create('public_facts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('fact_id');
            $table->unsignedBigInteger('site_id');
            $table->string('kind', 16);
            $table->string('attribute', 120);
            $table->string('value', 500);
            $table->string('unit', 40)->nullable();
            $table->unsignedInteger('batch_number');
            $table->timestamp('published_at')->nullable();

            $table->unique(['tenant_id', 'fact_id']);
            $table->index(['tenant_id', 'site_id', 'id']);
            $table->index(['tenant_id', 'kind', 'id']);
        });

        Schema::connection('public')->create('public_entities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('site_id');
            $table->string('title', 255);
            $table->string('sku', 100)->nullable();
            $table->string('url', 500)->nullable();
            $table->json('families');
            $table->unsignedInteger('facts')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->unique(['tenant_id', 'site_id']);
        });

        Schema::connection('public')->create('public_meta', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->unique();
            $table->unsignedInteger('batch_number');
            $table->unsignedInteger('policy_version');
            $table->unsignedInteger('facts')->default(0);
            $table->unsignedInteger('entities')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('public')->dropIfExists('public_meta');
        Schema::connection('public')->dropIfExists('public_entities');
        Schema::connection('public')->dropIfExists('public_facts');
    }
};
