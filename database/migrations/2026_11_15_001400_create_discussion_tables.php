<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Discussion on an object (S8 part 3, system plan 14.1 and B10; docs/WORK.md "Part 3").
|
| comments: one comment in the thread of a review card, a fact or a gap (an
| open question). subject_type card / fact / gap with subject_id, always in
| the comment's company. A removed comment keeps its row (who wrote it and
| when, who removed it) without its text. addition_id: the text the author
| added to the knowledge from it (Add, S7 part 2), so it goes through review.
|
| comment_mentions: the people a comment tells (mentions). Unique per comment
| and person; the bell notice is written from the comment's activity log entry.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('subject_type', 8);                          // App\Work\Discussions::SUBJECTS
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('user_id');                      // who wrote it
            $table->text('body')->nullable();                           // null once removed
            $table->timestamp('removed_at')->nullable();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->unsignedBigInteger('addition_id')->nullable();      // added to the knowledge as this text
            $table->timestamps();

            $table->index(['tenant_id', 'subject_type', 'subject_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'id']);
        });

        Schema::create('comment_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('comment_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['comment_id', 'user_id']);
            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_mentions');
        Schema::dropIfExists('comments');
    }
};
