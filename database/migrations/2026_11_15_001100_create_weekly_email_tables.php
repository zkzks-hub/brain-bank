<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The weekly email of the review app (S7 part 4, system plan 5.7 and S7;
| docs/KNOWLEDGE.md "Review app, part 4").
|
| users: each person's choice: on or off, the day and the hour, in their own
| time zone (empty: the platform's default, config brainbank.timezone).
|
| weekly_emails: one row per person, company and week (the ISO week in the
| person's time zone), so a week is never mailed twice. It holds the numbers
| sent, and the single-use sign-in link: only its sha256 is stored.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('timezone', 64)->nullable()->after('theme');
            $table->boolean('weekly_email')->default(true)->after('timezone');
            $table->unsignedTinyInteger('weekly_day')->default(1)->after('weekly_email');   // ISO day: 1 Monday to 7 Sunday
            $table->unsignedTinyInteger('weekly_hour')->default(8)->after('weekly_day');    // 0 to 23, local time
        });

        Schema::create('weekly_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->char('week', 8);                                       // 2026-W47, in the person's time zone
            $table->string('status', 8);                                   // App\Models\WeeklyEmail::STATUSES
            $table->unsignedInteger('cards')->default(0);
            $table->unsignedSmallInteger('minutes')->default(0);
            $table->char('token_hash', 64)->nullable()->unique();          // the sign-in link, until used, replaced or ended
            $table->timestamp('link_expires_at')->nullable();
            $table->timestamp('link_used_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'week']);
            $table->index(['user_id', 'id']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_emails');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['timezone', 'weekly_email', 'weekly_day', 'weekly_hour']);
        });
    }
};
