<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Trusted browsers (App\Auth\TrustedBrowsers): after the two-step code, a person
| can trust the browser for a number of days. It then signs in by itself and
| skips the code until the trust ends, is forgotten, or the password or two-step
| verification changes. The cookie holds "selector|key"; only the sha256 of the
| key is kept here, and the key changes each time it signs the browser in.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_browsers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('selector', 32)->unique();          // finds the row; random, never shown
            $table->char('token_hash', 64);                  // sha256 of the current key
            $table->char('previous_hash', 64)->nullable();   // the key before the last change, for a short grace
            $table->timestamp('rotated_at')->nullable();
            $table->string('label', 80);                     // "Chrome on Windows"
            $table->string('user_agent', 512)->nullable();
            $table->string('created_ip', 45)->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['user_id', 'expires_at']);
            $table->index('expires_at');                     // expired rows are deleted (no addresses kept past the trust)
        });

        // A company can keep its people from trusting browsers (platform policy sets the days).
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('trusted_browsers')->default(true)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('trusted_browsers');
        });
        Schema::dropIfExists('trusted_browsers');
    }
};
