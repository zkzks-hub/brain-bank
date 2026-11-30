{{-- An invoice's status as a chip: not paid yet (overdue once its due date has passed), paid or cancelled. --}}
@php($overdue = $invoice->overdue())
<span @class(['chip', 'chip-success' => $invoice->status === 'paid', 'chip-danger' => $invoice->status === 'void' || $overdue, 'chip-warning' => $invoice->status === 'issued' && ! $overdue])>
    {{ $overdue ? 'Overdue' : $invoice->statusLabel() }}
</span>
