<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The pilot, part 2 (S12; docs/PILOT.md "Part 2"). Core database, next to the pilot tables.
|
| pilots gain the decision a CEO or the Super Admin takes once the pilot has ended:
|   decision: go (the next families follow), no_go (stop here), extend (another pilot first);
|   decision_reason: why, in their words; decided_by, decided_at. Changing it is logged.
| pilot_feedback: the short answers of one of the pilot's people, given from the pilot's last days
|   until the decision (App\Pilot\Feedback::QUESTIONS). One row per person and pilot; it can be
|   changed until the decision is taken.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pilots', function (Blueprint $table) {
            $table->string('decision', 8)->nullable()->after('cancelled_by');
            $table->string('decision_reason', 1000)->nullable()->after('decision');
            $table->unsignedBigInteger('decided_by')->nullable()->after('decision_reason');   // users.id
            $table->timestamp('decided_at')->nullable()->after('decided_by');
        });

        Schema::create('pilot_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('pilot_id');
            $table->unsignedBigInteger('user_id');
            $table->string('phone', 12);                 // alone, helped, no_phone
            $table->string('ease', 8);                   // easy, fine, hard
            $table->string('worth', 8);                  // yes, unsure, no
            $table->string('note', 1000)->nullable();    // what got in the way, what would help
            $table->timestamps();

            $table->unique(['tenant_id', 'pilot_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pilot_feedback');
        Schema::table('pilots', function (Blueprint $table) {
            $table->dropColumn(['decision', 'decision_reason', 'decided_by', 'decided_at']);
        });
    }
};
