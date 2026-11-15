<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| ai_calls.tried_by: the Super Admin who pressed a "Try" (quality review L9).
| Null for real work. A try on a person runs with their settings and shows
| under their name, but it is not counted in their monthly budget or a boost's
| cost limit; it still counts toward the company's and the provider's caps,
| because the money is spent. Additive only (docs/SETUP.md, migration rules).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->foreignId('tried_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tried_by');
        });
    }
};
