<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Account security (S2 part 2, system plan 5.7): invitations, password reset
| links, and two-step verification with an authenticator app.
| Tokens are stored as hashes only; the link in the email is the only copy.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable()->after('password');          // encrypted with APP_KEY
            $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret'); // hashes only
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
            $table->unsignedBigInteger('two_factor_last_step')->nullable()->after('two_factor_confirmed_at'); // a code works once
        });

        // Laravel's password broker: one open link per email, token hashed.
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        // A person asked to join a company with a level. The account is created
        // when the link is used (single use, 72 hours).
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('email', 254);
            $table->string('name');
            $table->string('level', 32);                    // Membership::LEVELS
            $table->char('token_hash', 64)->unique();       // sha256 of the link token
            $table->unsignedBigInteger('invited_by')->nullable();
            $table->unsignedBigInteger('user_id')->nullable(); // the account that used it
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'email']);
            $table->index(['tenant_id', 'accepted_at', 'cancelled_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('password_reset_tokens');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_step']);
        });
    }
};
