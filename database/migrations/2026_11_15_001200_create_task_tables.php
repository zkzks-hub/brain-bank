<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Work routing (S8 part 1, system plan 13; docs/WORK.md).
| tasks: one unit of work with an owner: a review card someone forwarded, sent to the open board or
|   assigned, or an open question (a gap of kind question or test, put on the open board by itself).
|   The owner is a person, a department or the open board (owner_type). States: open (a department or
|   the board holds it, anyone allowed may claim it), held (a person has it: claimed, forwarded or
|   assigned, see held_via), done, cancelled. active_key ("card:12", "gap:7") is set while the task is
|   open or held, so a card or a gap has at most one live task (unique per company); it is emptied when
|   the task ends. Who acted and when is in the activity log (subject "task"), not repeated here.
| A card held by a department or the board reaches nobody's review queue until someone claims it
|   (App\Knowledge\Routing reads tasks); a card a person holds is given to them (cards.assignee_id).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('kind', 16);                                  // card, question (App\Models\Task::KINDS)
            $table->unsignedBigInteger('card_id')->nullable();
            $table->unsignedBigInteger('gap_id')->nullable();
            $table->unsignedBigInteger('catalog_family_id')->nullable();
            $table->string('topic', 4)->nullable();                     // T1..T7: who may claim it
            $table->string('state', 12)->default('open');               // open, held, done, cancelled
            $table->string('owner_type', 12);                           // person, department, board
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->unsignedBigInteger('owner_department_id')->nullable();
            $table->string('held_via', 12)->nullable();                 // claim, forward, assign
            $table->unsignedTinyInteger('forwards')->default(0);        // forwards since someone last claimed it
            $table->timestamp('escalated_at')->nullable();              // forwarded twice without an answer: sent to the board
            $table->timestamp('flagged_at')->nullable();                // waited 7 days, or past its due date (shown to the CEO)
            $table->date('due_on')->nullable();
            $table->string('note', 255)->nullable();                    // the last note given with a forward or an assignment
            $table->unsignedBigInteger('note_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();       // empty: the system (an open question)
            $table->timestamp('owned_at');                              // since when the current owner has it (age, 3 and 7 days)
            $table->unsignedBigInteger('done_by')->nullable();          // who answered: the credit
            $table->string('end_reason', 24)->nullable();               // App\Models\Task::END_REASONS
            $table->timestamp('ended_at')->nullable();
            $table->string('active_key', 40)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'active_key']);
            $table->index(['tenant_id', 'state', 'owner_type', 'owner_department_id']);
            $table->index(['tenant_id', 'owner_user_id', 'state']);
            $table->index(['tenant_id', 'card_id']);
            $table->index(['tenant_id', 'gap_id']);
            $table->index(['tenant_id', 'state', 'owned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
