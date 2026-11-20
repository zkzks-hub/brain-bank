<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Messages (S13, system plan 14.3 and B12; docs/MESSAGES.md): the company's
| room and one-to-one private messages.
|
| chat_conversations: the room of a company (pair_key "room", one per company)
| or a private conversation of two people (pair_key "low:high", the two user
| ids, so two people have one conversation however it was started).
| last_message_id orders the list without reading the messages.
|
| chat_members: who is in a conversation and how far they read
| (last_read_id), which gives the unread counts. Two rows for a private
| conversation, written when it starts; one per person for the room, written
| the first time they open Messages.
|
| chat_messages: one message. Plain text. A removed message keeps its row (who
| wrote it and when, who removed it) without its text. addition_id: the text
| its author added to the knowledge from it (Add), so it goes through review.
| The (tenant_id, created_at) index is for the retention rule: messages older
| than the company's period are deleted.
|
| chat_mentions: the people a room message tells (written as @ and the name).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('kind', 8);                                  // room / direct
            $table->string('pair_key', 48);                             // "room", or "low:high" user ids
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'pair_key']);
        });

        Schema::create('chat_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('last_read_id')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'conversation_id', 'user_id']);
            $table->index(['tenant_id', 'user_id']);
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('user_id');                      // who wrote it
            $table->text('body')->nullable();                           // null once removed
            $table->timestamp('removed_at')->nullable();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->unsignedBigInteger('addition_id')->nullable();      // added to the knowledge as this text
            $table->timestamps();

            $table->index(['tenant_id', 'conversation_id', 'id']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('chat_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('message_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'message_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_mentions');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_members');
        Schema::dropIfExists('chat_conversations');
    }
};
