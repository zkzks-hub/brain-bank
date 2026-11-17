<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The pilot (S12, system plan section 17; docs/PILOT.md). Core database: the results are counted from
| the review tables, which only the core database holds.
|
| pilots: one trial of the review work on one family, for a few people over a few weeks, with the
|   targets that decide whether the next families follow. Dates are the company's calendar days in
|   `timezone`. The state is worked out from the dates: planned before starts_on, running up to and
|   including ends_on, ended after it or once ended_at is set; cancelled_at: called off before it started.
|   targets: target key => value (App\Pilot\Targets::DEFAULTS), saved with the pilot so a later change
|   of the defaults never changes a pilot's verdict.
| pilot_people: who takes part (one to Pilots::MAX_PEOPLE active members who review cards).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_family_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('timezone', 64);
            $table->json('targets');
            $table->string('note', 500)->nullable();                    // what the company wants to learn
            $table->unsignedBigInteger('created_by');                   // users.id
            $table->timestamp('ended_at')->nullable();                  // ended early by a person
            $table->unsignedBigInteger('ended_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'cancelled_at', 'ends_on']);
            $table->index(['tenant_id', 'id']);
        });

        Schema::create('pilot_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('pilot_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['pilot_id', 'user_id']);
            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pilot_people');
        Schema::dropIfExists('pilots');
    }
};
