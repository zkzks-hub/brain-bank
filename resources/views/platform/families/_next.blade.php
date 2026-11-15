{{-- What the family needs next, in a few words. --}}
@php($latest = $family->latestExport)
@if (! $family->current_export_id)
    {{ $latest?->status === 'receiving' ? 'Wait for the export to finish' : 'Send the family again from the site' }}
@elseif ($family->checkIsStuck())
    Start the check again
@elseif ($family->checkIsBusy())
    Wait for the check
@elseif (! $family->reportIsCurrent())
    Run the defect check
@elseif ($family->defects > 0)
    Fix the defects on the site, then send the family again
@else
    Snapshots of the sources
@endif
