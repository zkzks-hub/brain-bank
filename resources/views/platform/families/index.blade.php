{{-- A company's product families and where each one is in the pipeline (system plan A5). On the platform (Super Admin) and on the knowledge desk (App\Http\Controllers\Knowledge\FamilyController). --}}
@extends('shell')

@section('title', 'Families · '.$company->name)

@section('content')
@unless (\App\Knowledge\Screens::onDesk())
    <a class="back-link" href="{{ route('platform.companies.show', $company) }}"><x-icon name="arrow-left" />{{ $company->name }}</a>
@endunless
<div class="page-head">
    <div class="stack-sm">
        <h1>Product families</h1>
        <p class="muted measure">Each family the site has sent, with its latest complete export and the defect report made from it. The report is made by rules, without AI, and nothing on the site changes from here.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-ghost" href="{{ \App\Knowledge\Screens::route('sources', $company) }}"><x-icon name="facts" />Sources</a>
        @if (auth()->user()->is_super_admin)
            <a class="btn btn-ghost" href="{{ route('platform.companies.site', $company) }}"><x-icon name="plug" />Site connection</a>
        @endif
    </div>
</div>

@if ($families->isEmpty())
    <div class="card empty stack">
        <p class="muted">No families yet. Send a family from the connector on the site (Tools, Brain Bank) and it appears here.</p>
    </div>
@else
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Family</th>
                    <th scope="col" class="num">Products</th>
                    <th scope="col">Export</th>
                    <th scope="col">Defect report</th>
                    <th scope="col">Next step</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($families as $family)
                    @php($current = $family->currentExport)
                    @php($latest = $family->latestExport)
                    <tr>
                        <td>
                            <a href="{{ \App\Knowledge\Screens::route('families.show', $company, [$family->id]) }}">{{ $family->name }}</a>
                            <span class="row-meta cell-sub">{{ $family->slug }}</span>
                        </td>
                        <td class="num">{{ $current ? number_format($current->items_received) : '—' }}</td>
                        <td class="nowrap">
                            @if ($current)
                                {{ $current->completed_at?->format('j M Y') }}
                            @endif
                            @if ($latest && $latest->id !== $family->current_export_id)
                                <span class="row-meta cell-sub">@include('platform.site._state', ['export' => $latest])</span>
                            @elseif (! $current)
                                —
                            @endif
                        </td>
                        <td>
                            @include('platform.families._check', ['family' => $family])
                            @if ($family->reportIsCurrent() && $family->defects > 0)
                                <span class="row-meta cell-sub">{{ number_format($family->products_with_defects) }} of {{ number_format($current->items_received) }} products</span>
                            @endif
                        </td>
                        <td>@include('platform.families._next', ['family' => $family])</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection
