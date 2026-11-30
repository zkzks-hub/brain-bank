<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Billing (docs/BILLING.md): monthly usage invoices, payment still offline.
|
| subscriptions.margin_percent: the platform's margin on this contract's usage, on top of what the
|   work cost. Null: the platform default (setting billing.margin_percent, 20 % to start).
| invoices: one month of one company's usage at its price, frozen when issued: the lines, the
|   totals, the company name, the issuer details and the payment note are copied in, so later
|   changes to margins, settings or names never change an issued invoice. Numbers never repeat;
|   a cancelled invoice keeps its number. At most one invoice that is not cancelled per company
|   and month (checked under a lock, App\Billing\Invoices::issue).
| invoice_lines: one line per kind of work. cost is the Super Admin's view; clients see amount only.
| Additive only (docs/SETUP.md, migration rules).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->decimal('margin_percent', 5, 2)->nullable()->after('contract_ref');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('number', 32)->unique();
            $table->char('month', 7);                                  // Y-m, UTC, like the usage screens
            $table->string('status', 16)->default('issued');           // App\Models\Invoice::STATUSES
            $table->char('currency', 3)->default('USD');
            $table->decimal('cost', 12, 6)->default(0);                // what the work cost the platform
            $table->decimal('amount', 12, 2)->default(0);              // what the company pays: the sum of the lines
            $table->decimal('margin_percent', 5, 2)->nullable();       // null when the month had more than one margin
            $table->string('company_name');
            $table->text('issuer')->nullable();
            $table->text('payment_note')->nullable();
            $table->date('issued_on');
            $table->date('due_on')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('paid_on')->nullable();
            $table->string('paid_ref', 120)->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'month', 'status']);
            $table->index(['month', 'status']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('task', 48);
            $table->string('label', 120);
            $table->unsignedInteger('runs')->default(0);
            $table->decimal('cost', 12, 6)->default(0);
            $table->decimal('amount', 12, 2)->default(0);

            $table->index(['tenant_id', 'invoice_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('margin_percent');
        });
    }
};
