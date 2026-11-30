<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One month of one company's usage at its price (docs/BILLING.md). Frozen
 * when issued: only its status changes after that (paid, or cancelled with a
 * reason). Made by App\Billing\Invoices only.
 */
class Invoice extends Model
{
    /** issued: waiting for payment. paid: marked paid by the Super Admin. void: cancelled, the number is kept. */
    public const STATUSES = ['issued' => 'Not paid yet', 'paid' => 'Paid', 'void' => 'Cancelled'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cost' => 'decimal:6', 'amount' => 'decimal:2', 'margin_percent' => 'decimal:2',
            'issued_on' => 'date', 'due_on' => 'date', 'paid_on' => 'date', 'voided_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('position');
    }

    /** Who issued it. Not issuer: that column holds the issuer details printed on it. */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** Not paid and its due date has passed. */
    public function overdue(): bool
    {
        return $this->status === 'issued' && $this->due_on !== null && $this->due_on->lt(today());
    }

    /** The month it covers, like "November 2026". */
    public function monthLabel(): string
    {
        return \Carbon\CarbonImmutable::createFromFormat('!Y-m', $this->month)->format('F Y');
    }
}
