<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The activity log (system plan section 7). Append only: the model refuses
| updates and deletes, and no screen edits an entry.
| tenant_id is empty for platform-level entries (sign-in, platform actions
| that belong to no company). Indexes start with tenant_id and end with id,
| so lists page by id (keyset), newest first.
| No foreign key on user_id: accounts are disabled, never deleted, and a key
| would add an index that does not start with tenant_id.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();   // who, when a person did it
            $table->string('actor', 16)->default('person');       // person | system | connector | advisor
            $table->string('action', 64);                         // for example company.created
            $table->string('subject_type', 32)->nullable();       // company | contract | account
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('before')->nullable();                   // changed fields only
            $table->json('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('device', 255)->nullable();
            $table->string('session', 16)->nullable();            // a hash, never the session id itself
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'subject_type', 'subject_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
