<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Platform tables (docs/TENANCY.md). Tenants and subscriptions are managed by
| the Super Admin only. Memberships link a platform-wide account to a tenant.
| Keys and indexes start with tenant_id, as on every tenant-owned table.
| The platform dashboard and tenant switcher that use them come in S2.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 64)->unique();
            $table->string('status', 16)->default('active'); // active | suspended
            $table->timestamps();
        });

        // The only place access is read from. Offline contracts today
        // (source = offline); an online payment extension would add rows with
        // source = online and fill external_ref.
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('plan', 64);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 16)->default('active'); // active | suspended | ended
            $table->string('source', 16)->default('offline'); // offline | online
            $table->string('contract_ref')->nullable();
            $table->string('external_ref')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'ends_on']);
        });

        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // indexed by the key: "my companies"
            $table->string('level', 32);                 // ceo | member (Membership::LEVELS)
            $table->string('department', 64)->nullable();
            $table->string('status', 16)->default('active'); // active | disabled
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id']);
            $table->index(['tenant_id', 'status', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('tenants');
    }
};
