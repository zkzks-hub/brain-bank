<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Product families and the defect report (S4 part 3, system plan A5 and A6, docs/CATALOG.md).
| catalog_families: one row per family a company's site has sent, by the family's slug on the
|   site. current_export_id is the latest complete export (the one the pipeline reads);
|   latest_export_id is the latest export of any state (to show one arriving or failed).
|   The check_* columns describe the defect report of checked_export_id.
| catalog_defects: what the reconcile step found in one export, one row per problem and product.
|   Written again from scratch each time the export is checked. No foreign keys, so every index
|   starts with tenant_id.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_families', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('slug', 200);
            $table->string('name', 200);
            $table->unsignedBigInteger('site_term_id')->nullable();
            $table->unsignedBigInteger('current_export_id')->nullable();
            $table->unsignedBigInteger('latest_export_id')->nullable();
            $table->string('check_status', 16)->nullable();          // queued, running, done, failed
            $table->unsignedBigInteger('checked_export_id')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('check_error', 255)->nullable();
            $table->unsignedInteger('defects')->default(0);
            $table->unsignedInteger('products_with_defects')->default(0);
            $table->json('defect_counts')->nullable();               // kind => number of defects
            $table->timestamps();

            $table->unique(['tenant_id', 'slug']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('catalog_defects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_export_id');
            $table->unsignedBigInteger('catalog_item_id');
            $table->unsignedBigInteger('site_id');
            $table->string('kind', 24);
            $table->string('field', 191)->nullable();
            $table->string('detail', 500);
            $table->text('sample')->nullable();                      // the text around the problem, as stored

            $table->index(['tenant_id', 'catalog_export_id', 'kind'], 'catalog_defects_export_kind');
            $table->index(['tenant_id', 'catalog_export_id', 'catalog_item_id'], 'catalog_defects_export_item');
        });

        // Families of exports that arrived before this table existed. Their reports are made
        // from the Families screen ("Check now").
        $exports = DB::table('catalog_exports')->orderBy('id')->get(['id', 'tenant_id', 'family_slug', 'family_name', 'family_site_id', 'status', 'created_at']);
        $families = [];
        foreach ($exports as $export) {
            $key = $export->tenant_id.'|'.$export->family_slug;
            $families[$key] = array_merge($families[$key] ?? ['current_export_id' => null, 'created_at' => $export->created_at], [
                'tenant_id' => $export->tenant_id, 'slug' => $export->family_slug, 'name' => $export->family_name,
                'site_term_id' => $export->family_site_id, 'latest_export_id' => $export->id, 'updated_at' => now(),
            ]);
            if ($export->status === 'complete') {
                $families[$key]['current_export_id'] = $export->id;
            }
        }
        foreach (array_chunk(array_values($families), 200) as $rows) {
            DB::table('catalog_families')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_defects');
        Schema::dropIfExists('catalog_families');
    }
};
