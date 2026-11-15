<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Notifications (S8 part 2, system plan 13.5 and 7; docs/WORK.md "Part 2").
|
| users: how each person is told by email: instant, daily (the default),
| weekly, or bell (no email), and the kinds of notification they switched off.
| Digests come at the day and hour of the weekly email, in the person's time zone.
|
| notices: one line of a person's bell. Written from the same activity log
| entry as the event (activity_id), so the log and the bell never disagree.
| key is unique per person: one notice per person and event ("activity:123",
| "summary:5:2026-W46", "news:5:2026-11-16"), so nothing is told twice.
| link is an address inside the app (a path), opened through /notifications/{id}.
| mail: none (bell only), waiting (for the next email), sent, late.
|
| notice_digests: one row per person and period (a local date, or an ISO week
| for weekly digests), made before the work runs, so a period is mailed once.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('notify_email', 8)->default('daily')->after('weekly_hour');   // App\Work\Notices::EMAIL
            $table->json('notify_off')->nullable()->after('notify_email');               // kinds switched off
        });

        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete(); // null: the platform
            $table->unsignedBigInteger('activity_id')->nullable();         // activity_log.id it was written from
            $table->string('type', 16);                                    // App\Work\Notices::TYPES
            $table->string('key', 64);
            $table->string('title', 200);
            $table->string('body', 300)->nullable();
            $table->string('link', 300);
            $table->timestamp('read_at')->nullable();
            $table->string('mail', 8)->default('none');
            $table->char('mail_batch', 26)->nullable();                    // the email that is sending it
            $table->timestamp('emailed_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'key']);
            $table->index(['user_id', 'read_at']);
            $table->index(['user_id', 'id']);
            $table->index(['mail', 'user_id']);
            $table->index(['tenant_id', 'type', 'id']);
        });

        Schema::create('notice_digests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('period', 10);                                  // 2026-11-16, or 2026-W47
            $table->string('status', 8);                                   // App\Models\NoticeDigest::STATUSES
            $table->unsignedSmallInteger('notices')->default(0);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'period']);
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_digests');
        Schema::dropIfExists('notices');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['notify_email', 'notify_off']);
        });
    }
};
