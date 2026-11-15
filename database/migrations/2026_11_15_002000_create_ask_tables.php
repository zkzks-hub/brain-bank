<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Ask (S10 part 3, system plan 14.2 and B11; docs/ASK.md).
|
| ai_chats: one person's conversation with the company's knowledge. Only that
| person reads it (not the CEO, not the Super Admin).
| ai_chat_messages: one question and its answer. kind "knowledge" answers from
| the company's checked knowledge only, with sources; kind "general" is the
| answer from outside the knowledge base a company may allow, always labelled.
| Answered in the background, like Test (attempts, next_at, error).
| asked_questions: a question a person sent from Ask to the open board. It is
| company work from then on, so it outlives the conversation: deleting the
| conversation keeps it (ai_chat_message_id becomes empty). An open one is a gap
| of kind "asked" of its family, and so a question task on the board.
| additions.asked_question_id: the text a colleague added to answer it; once a
| statement of that text is found true, the question is answered.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('title', 120);                                   // the first question, shortened
            $table->unsignedBigInteger('catalog_family_id')->nullable();    // the family the last answer used
            $table->unsignedInteger('turns')->default(0);
            $table->timestamp('last_at');
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'last_at', 'id']);
        });

        Schema::create('ai_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('ai_chat_id');
            $table->unsignedBigInteger('user_id');
            $table->string('kind', 12)->default('knowledge');              // knowledge, general
            $table->text('question');
            $table->unsignedBigInteger('asked_family_id')->nullable();     // the family the person chose; empty: found from the question
            $table->unsignedBigInteger('catalog_family_id')->nullable();   // the family the answer used
            $table->string('status', 12)->default('queued');               // queued, running, waiting, failed, done
            $table->boolean('answered')->nullable();
            $table->boolean('needs_family')->default(false);               // no family could be told from the question
            $table->json('sentences')->nullable();
            $table->json('removed')->nullable();
            $table->json('sources')->nullable();
            $table->string('missing', 500)->nullable();
            $table->decimal('cost', 12, 6)->default(0);
            $table->string('last_run', 36)->nullable();                    // ai_calls.run
            $table->string('prompt_version', 16)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('done_at')->nullable();
            $table->unsignedBigInteger('asked_question_id')->nullable();   // sent to the open board
            $table->timestamps();

            $table->index(['tenant_id', 'ai_chat_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'status', 'id']);
        });

        Schema::create('asked_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('catalog_family_id');
            $table->unsignedBigInteger('site_id')->nullable();
            $table->string('question', 500);
            $table->unsignedBigInteger('asked_by');
            $table->unsignedBigInteger('ai_chat_message_id')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'catalog_family_id', 'withdrawn_at']);
            $table->index(['tenant_id', 'asked_by', 'id']);
        });

        Schema::table('additions', function (Blueprint $table) {
            $table->unsignedBigInteger('asked_question_id')->nullable()->after('question');
            $table->index(['tenant_id', 'asked_question_id']);
        });

        Schema::table('gaps', function (Blueprint $table) {
            $table->unsignedBigInteger('asked_question_id')->nullable()->after('test_case_id');
        });
    }

    public function down(): void
    {
        DB::table('gaps')->where('kind', 'asked')->delete();
        Schema::table('gaps', function (Blueprint $table) {
            $table->dropColumn('asked_question_id');
        });
        Schema::table('additions', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'asked_question_id']);
            $table->dropColumn('asked_question_id');
        });
        Schema::dropIfExists('asked_questions');
        Schema::dropIfExists('ai_chat_messages');
        Schema::dropIfExists('ai_chats');
    }
};
