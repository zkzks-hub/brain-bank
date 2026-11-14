<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Departments and permissions (S2 part 3, system plan 5.2 to 5.5).
| A department belongs to one company. It sets the starting switches of the
| people who join it. Retired, never deleted, because the log refers to it.
| A membership now carries its department and its own set of switches.
| The free-text memberships.department column (never filled) is replaced by
| department_id. Existing companies get the starting departments, and existing
| CEO memberships the CEO switches (lists frozen here as they were on 14 Nov 2026).
*/
return new class extends Migration
{
    private const DEPARTMENTS = [
        ['Sales', ['R1', 'R2', 'R3', 'T4', 'T5', 'T6', 'M3', 'C1'], false],
        ['Site Engineer', ['R1', 'R2', 'R3', 'T1', 'T2', 'T3', 'C1'], false],
        ['Tech Support', ['R1', 'R2', 'R3', 'T3', 'T5', 'T7', 'C1'], false],
        ['Website Admin', ['W2', 'W3'], false],
        ['Platform team', ['K1', 'K2', 'K3', 'K4', 'W1', 'M3', 'C1', 'C4'], true],
    ];

    private const CEO = ['R3', 'K5', 'M2', 'M3', 'M4', 'C1', 'C4'];

    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 64);
            $table->json('permissions');                       // starting switches (App\Access\Permissions)
            $table->boolean('platform_team')->default(false);  // two-step required; edited by the Super Admin only
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'id']); // target of the company-safe keys below
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('department');
        });
        Schema::table('memberships', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable()->after('level');
            $table->json('permissions')->nullable()->after('department_id');
            $table->index(['tenant_id', 'department_id', 'status']);
            // Keyed on (tenant_id, department_id): a person can only be in a department of their own company.
            $table->foreign(['tenant_id', 'department_id'])->references(['tenant_id', 'id'])->on('departments')->restrictOnDelete();
        });

        Schema::table('invitations', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable()->after('level');
            $table->foreign(['tenant_id', 'department_id'])->references(['tenant_id', 'id'])->on('departments')->restrictOnDelete();
        });

        // The timeline of one account across companies (platform screens).
        Schema::table('activity_log', function (Blueprint $table) {
            $table->index(['user_id', 'id']);
        });

        $now = now();
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach (self::DEPARTMENTS as [$name, $permissions, $platformTeam]) {
                DB::table('departments')->insertOrIgnore([
                    'tenant_id' => $tenantId, 'name' => $name, 'permissions' => json_encode($permissions),
                    'platform_team' => $platformTeam, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        DB::table('memberships')->where('level', 'ceo')->update(['permissions' => json_encode(self::CEO)]);
        DB::table('memberships')->where('level', '!=', 'ceo')->whereNull('permissions')->update(['permissions' => json_encode([])]);
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'id']);
        });
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'department_id']);
            $table->dropColumn('department_id');
        });
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'department_id']);
            $table->dropIndex(['tenant_id', 'department_id', 'status']);
            $table->dropColumn(['department_id', 'permissions']);
            $table->string('department', 64)->nullable()->after('level');
        });
        Schema::dropIfExists('departments');
    }
};
