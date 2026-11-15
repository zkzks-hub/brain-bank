{{-- One person in the current company: who they are, department, permission switches, level, access, and their activity here. --}}
@extends('shell')

@section('title', $person->user->name)

@section('content')
@php
    $viewer = auth()->user();
    $account = $person->user;
@endphp
<a class="back-link" href="{{ route('people') }}"><x-icon name="arrow-left" />People</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $account->name }}</h1>
        <div class="cluster">
            @if ($person->isCeo())
                <span class="chip chip-brass"><x-icon name="award" />CEO</span>
            @elseif ($person->department)
                <span class="chip">{{ $person->department->name }}</span>
            @else
                <span class="chip chip-warning"><x-icon name="alert-triangle" />No department</span>
            @endif
            @if (! $person->isActive())
                <span class="chip chip-danger"><x-icon name="pause" />Disabled in {{ $company->name }}</span>
            @elseif (! $account->isActive())
                <span class="chip chip-danger"><x-icon name="lock" />Account disabled</span>
            @else
                <span class="chip chip-success"><x-icon name="check-circle" />Active</span>
            @endif
            <span class="muted">{{ $account->email }}</span>
        </div>
    </div>
    @if ($viewer->is_super_admin)
        <div class="page-head-actions">
            <a class="btn btn-ghost" href="{{ route('platform.accounts.show', $account) }}"><x-icon name="users" />Account</a>
        </div>
    @endif
</div>

@unless ($editable)
    <p class="alert alert-info"><x-icon name="info" /><span>{{ match (true) {
        $person->user_id === $viewer->id => 'This is you. Another CEO or the Super Admin changes your access.',
        $person->isCeo() => 'CEOs are changed by the Super Admin.',
        default => 'People in the platform team are changed by the Super Admin. You can see them and their activity.',
    } }}</span></p>
@endunless

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="about">
            <h2 id="about">About</h2>
            <dl class="details">
                <div><dt>Level</dt><dd>{{ $person->levelLabel() }}</dd></div>
                <div><dt>Department</dt><dd>{{ $person->isCeo() ? 'None (CEO)' : ($person->department?->name ?? 'None yet') }}</dd></div>
                <div><dt>Member since</dt><dd>{{ $person->created_at->format('j M Y') }}</dd></div>
                <div><dt>Last sign-in</dt><dd>{{ $account->last_sign_in_at ? $account->last_sign_in_at->format('j M Y, H:i').' UTC' : 'Never' }}</dd></div>
                <div><dt>Two-step verification</dt><dd>{{ $account->hasTwoStep() ? 'On' : ($account->requiresTwoStep() ? 'Required, not set up yet' : 'Off') }}</dd></div>
                <div><dt>Families</dt><dd class="muted">Come with the product catalog</dd></div>
            </dl>
        </section>

        @if ($editable && ! $person->isCeo())
            <section class="card stack" aria-labelledby="department">
                <h2 id="department">Department</h2>
                <form class="inline-form" method="post" action="{{ route('people.department', $person) }}" novalidate>
                    @csrf
                    @method('put')
                    <div class="field">
                        <label class="label" for="f-department-id">Department</label>
                        <select class="input" id="f-department-id" name="department_id" aria-describedby="f-department-id-hint @error('department_id') f-department-id-error @enderror" @error('department_id') aria-invalid="true" @enderror>
                            @unless ($person->department_id)
                                <option value="">Choose a department</option>
                            @endunless
                            @foreach ($departments as $department)
                                <option value="{{ $department->id }}" @selected((string) old('department_id', $person->department_id) === (string) $department->id)>{{ $department->name }}</option>
                            @endforeach
                        </select>
                        <p class="hint" id="f-department-id-hint">A new department replaces the permissions below with its starting ones.</p>
                        @error('department_id')
                            <p class="field-error" id="f-department-id-error"><x-icon name="alert-circle" />{{ $message }}</p>
                        @enderror
                    </div>
                    <button type="submit" class="btn btn-secondary">Move</button>
                </form>
            </section>
        @endif

        <section class="card stack" aria-labelledby="permissions">
            <div class="stack-sm">
                <h2 id="permissions">Permissions</h2>
                <p class="muted">{{ $person->isCeo()
                    ? 'A CEO also manages people and departments; that comes with the level.'
                    : 'What this person can do in '.$company->name.'. The screens behind most switches arrive with the knowledge desk and the review app.' }}</p>
            </div>
            @if ($editable)
                <form class="stack" method="post" action="{{ route('people.permissions', $person) }}">
                    @csrf
                    @method('put')
                    <x-switches :selected="$person->switches()" />
                    <div class="form-actions">
                        <button type="submit" class="btn"><x-icon name="check" />Save permissions</button>
                    </div>
                </form>
            @else
                <x-switches :selected="$person->switches()" :readonly="true" />
            @endif
        </section>
    </div>

    <div class="stack-lg">
        @if ($editable)
            <section class="card stack" aria-labelledby="access">
                <h2 id="access">Access to {{ $company->name }}</h2>
                @if ($person->isActive())
                    <p class="muted">Disabling ends their access to this company at once. Their history and their name on approvals stay.</p>
                    <form method="post" action="{{ route('people.disable', $person) }}">
                        @csrf
                        <button type="submit" class="btn btn-danger"><x-icon name="pause" />Disable {{ $account->name }}</button>
                    </form>
                @else
                    <p class="muted">Disabled. They cannot work in this company.</p>
                    <form method="post" action="{{ route('people.enable', $person) }}">
                        @csrf
                        <button type="submit" class="btn btn-secondary"><x-icon name="check-circle" />Enable {{ $account->name }}</button>
                    </form>
                @endif
                @if ($viewer->is_super_admin)
                    <form class="inline-form" method="post" action="{{ route('people.level', $person) }}">
                        @csrf
                        @method('put')
                        <div class="field">
                            <label class="label" for="f-level">Level</label>
                            <select class="input" id="f-level" name="level" aria-describedby="f-level-hint">
                                @foreach (\App\Models\Membership::LEVELS as $value => $label)
                                    <option value="{{ $value }}" @selected($person->level === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <p class="hint" id="f-level-hint">Changing the level resets the department and permissions to the level's start.</p>
                        </div>
                        <button type="submit" class="btn btn-ghost">Change level</button>
                    </form>
                @endif
            </section>
        @endif

        <section class="card stack" aria-labelledby="numbers">
            <h2 id="numbers">Numbers</h2>
            @include('review._numbers', ['numbers' => $numbers, 'who' => $account->name])
        </section>

        @if ($points !== null)
            <section class="card stack" aria-labelledby="points">
                <div class="card-head">
                    <h2 id="points">Points and badges</h2>
                    <a class="btn btn-ghost btn-sm" href="{{ route('points', ['person' => $account->id]) }}">Every line</a>
                </div>
                <dl class="details">
                    <div><dt>This month</dt><dd>{{ number_format($points['totals']['month']) }} <span class="row-meta">in their time zone</span></dd></div>
                    <div><dt>In all</dt><dd>{{ number_format($points['totals']['total']) }}</dd></div>
                    <div><dt>Badges</dt><dd>{{ number_format($points['badges']['earned']) }} of {{ count(\App\Rewards\Badges::BADGES) }}</dd></div>
                </dl>
                @include('points._badges', ['badges' => $points['badges'], 'own' => false, 'compact' => true])
            </section>
        @endif

        <section class="card stack" aria-labelledby="timeline">
            <div class="card-head">
                <h2 id="timeline">Activity here</h2>
                <a class="btn btn-sm btn-ghost" href="{{ route('activity', ['person' => $account->id]) }}">All<span class="visually-hidden"> activity of {{ $account->name }}</span><x-icon name="arrow-right" /></a>
            </div>
            @if ($activity->isEmpty())
                <p class="muted">Nothing recorded in {{ $company->name }} yet.</p>
            @else
                <ul class="list">
                    @foreach ($activity as $entry)
                        <li><x-activity-entry :entry="$entry" /></li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</div>
@endsection
