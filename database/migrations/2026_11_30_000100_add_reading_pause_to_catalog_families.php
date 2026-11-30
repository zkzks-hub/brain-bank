<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Stop and resume the reading of a family's sources (step 4; docs/KNOWLEDGE.md "Stop and resume").
|
| catalog_families gain:
|   reading_paused_at: when someone stopped the reading; null while it may run;
|   reading_paused_by: who (users.id).
| While it is set, the worker takes no new step of the family's readings: the part being read
| finishes and is saved, nothing is lost. Resume clears it and the readings go on where they stopped.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_families', function (Blueprint $table) {
            $table->timestamp('reading_paused_at')->nullable()->after('sources_error');
            $table->unsignedBigInteger('reading_paused_by')->nullable()->after('reading_paused_at');   // users.id
        });
    }

    public function down(): void
    {
        Schema::table('catalog_families', function (Blueprint $table) {
            $table->dropColumn(['reading_paused_at', 'reading_paused_by']);
        });
    }
};
