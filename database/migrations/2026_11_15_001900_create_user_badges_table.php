<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Badges (S10 part 2, system plan 15; docs/REWARDS.md "Badges").
|
| user_badges: one row per person, company and badge earned. The badges
| themselves are App\Rewards\Badges::BADGES; a company's own thresholds and the
| ranking switch are rows of points_rules (keys badge_* and ranking), so no
| table of their own. The unique index means a badge is earned once, also when
| two decisions reach the milestone at the same moment. activity_id is the
| log entry "earned a badge".
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_badges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('badge', 24);                                // App\Rewards\Badges::BADGES
            $table->unsignedBigInteger('activity_id')->nullable();      // the log entry
            $table->timestamp('earned_at');

            $table->unique(['tenant_id', 'user_id', 'badge']);
            $table->index(['tenant_id', 'badge']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_badges');
    }
};
