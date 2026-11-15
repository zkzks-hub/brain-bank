{{-- My profile (system plan 6.1), the shell: who I am here, what I can do, my recent activity, security. --}}
@extends('shell')

@section('title', 'My profile')

@section('content')
<div class="page-head">
    <div class="cluster">
        <span class="avatar avatar-lg" aria-hidden="true">{{ $user->initials() }}</span>
        <div class="stack-sm">
            <h1>{{ $user->name }}</h1>
            <div class="cluster">
                @if ($user->is_super_admin)
                    <span class="chip chip-brass"><x-icon name="award" />Super Admin</span>
                @elseif ($membership?->isCeo())
                    <span class="chip chip-brass"><x-icon name="award" />CEO</span>
                @elseif ($membership?->department)
                    <span class="chip">{{ $membership->department->name }}</span>
                @endif
                <span class="muted">{{ $user->email }}</span>
            </div>
        </div>
    </div>
    <a class="btn btn-secondary" href="{{ route('account.security') }}"><x-icon name="shield" />Security</a>
</div>

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="about">
            <h2 id="about">About</h2>
            <dl class="details">
                @if ($company)
                    <div><dt>Company</dt><dd>{{ $company->name }}</dd></div>
                @endif
                @if ($membership)
                    <div><dt>Level</dt><dd>{{ $membership->levelLabel() }}</dd></div>
                    @unless ($membership->isCeo())
                        <div><dt>Department</dt><dd>{{ $membership->department?->name ?? 'None yet' }}</dd></div>
                    @endunless
                    <div><dt>Member since</dt><dd>{{ $membership->created_at->format('j M Y') }}</dd></div>
                @endif
                <div><dt>Last sign-in</dt><dd>{{ $user->last_sign_in_at ? $user->last_sign_in_at->format('j M Y, H:i').' UTC' : 'Now' }}</dd></div>
                <div><dt>Two-step verification</dt><dd>{{ $user->hasTwoStep() ? 'On' : 'Off' }}</dd></div>
            </dl>
        </section>

        <section class="card stack" aria-labelledby="appearance">
            <h2 id="appearance">Appearance</h2>
            <x-theme-switch variant="card" />
            <p class="muted">System follows the light or dark setting of the device you are using. Your choice is kept with your account, on every device.</p>
        </section>

        @if ($waiting !== null)
            <section class="card stack" aria-labelledby="waiting">
                <h2 id="waiting">Waiting for me</h2>
                @if ($waiting['total'] === 0)
                    <p class="muted">No cards wait for you in {{ $company->name }} now.</p>
                @else
                    <div class="stat">
                        <div class="stat-row"><span class="stat-value">{{ number_format($waiting['total']) }}</span><span class="stat-note">{{ $waiting['total'] === 1 ? 'card' : 'cards' }}, about {{ $waiting['minutes'] }} min</span></div>
                    </div>
                    @if ($waiting['families']->isNotEmpty())
                        <ul class="list">
                            @foreach ($waiting['families'] as $row)
                                <li class="row"><span class="row-main"><span class="row-title">{{ $row['family']->name }}</span>
                                    <span class="row-meta">{{ $row['cards'] === 1 ? '1 card' : $row['cards'].' cards' }}@if ($row['conflicts'] > 0), {{ $row['conflicts'] }} where sources disagree @endif</span></span></li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($behalf)
                        <div class="form-actions"><a class="btn" href="{{ route('review') }}"><x-icon name="arrow-right" />Open Review</a></div>
                    @else
                        <form class="form-actions" method="post" action="{{ route('review.start') }}">
                            @csrf
                            <button type="submit" class="btn"><x-icon name="arrow-right" />Start a session</button>
                        </form>
                    @endif
                @endif
            </section>
        @endif

        @if ($numbers !== null)
            <section class="card stack" aria-labelledby="numbers">
                <h2 id="numbers">My numbers</h2>
                @include('review._numbers', ['numbers' => $numbers, 'who' => 'you'])
            </section>
        @endif

        @if ($points !== null)
            <section class="card stack" aria-labelledby="my-points">
                <h2 id="my-points">My points and badges</h2>
                <dl class="details">
                    <div><dt>This month</dt><dd>{{ number_format($points['month']) }}</dd></div>
                    <div><dt>In all</dt><dd>{{ number_format($points['total']) }}</dd></div>
                    @if ($badges !== null)
                        <div><dt>Badges</dt><dd>{{ number_format($badges['earned']) }} of {{ count(\App\Rewards\Badges::BADGES) }}</dd></div>
                    @endif
                </dl>
                @if ($badges !== null)
                    @include('points._badges', ['badges' => $badges, 'own' => true, 'compact' => true])
                @endif
                <p class="muted">Points follow checked results, not clicks. Each one is a line tied to what earned it.</p>
                <p><a class="btn btn-secondary" href="{{ route('points') }}"><x-icon name="award" />See every line and badge</a></p>
            </section>
        @endif

        @if ($weekly !== null)
            @include('profile._weekly', ['weekly' => $weekly])
        @endif

        @include('profile._notifications', ['notify' => $notify])

        @if ($membership)
            @php($steps = \App\Ai\Providers::EFFORT)
            <section class="card stack" aria-labelledby="my-ai">
                <h2 id="my-ai">My AI</h2>
                <dl class="details">
                    <div><dt>Model</dt><dd>{{ $ai['model']?->label ?? 'Chosen per task' }}</dd></div>
                    <div><dt>Effort</dt><dd>{{ $steps[$ai['effort']] ?? 'Each task\'s own' }}@if ($ai['ceiling']), up to {{ $steps[$ai['ceiling']] }}@endif</dd></div>
                    <div><dt>Budget</dt><dd>
                        @if ($aiBudget)
                            ${{ number_format($aiBudget['spent'], 2) }} of ${{ number_format($aiBudget['limit'], 2) }} this month ({{ $aiBudget['percent'] }} %)
                        @else
                            No monthly budget
                        @endif
                    </dd></div>
                </dl>
                @if ($aiBudget)
                    <x-meter :parts="[['value' => min($aiBudget['spent'], $aiBudget['limit']), 'label' => 'used', 'class' => $aiBudget['state'] === 'ok' ? 'meter-a' : 'meter-b'], ['value' => max(0, $aiBudget['limit'] - $aiBudget['spent']), 'label' => 'left', 'class' => 'meter-c']]"
                        :label="'$'.number_format($aiBudget['spent'], 2).' of $'.number_format($aiBudget['limit'], 2).' used'" />
                    @if ($aiBudget['state'] === 'reached')
                        <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>Your budget for {{ now()->format('F') }} is used. {{ $aiMode === 'pause' ? 'Your AI features are paused until next month.' : 'Your AI features run at Light effort until next month.' }} A boost lets you go on.</span></p>
                    @endif
                @endif
                @if ($boosts->isNotEmpty())
                    <ul class="list">
                        @foreach ($boosts as $boost)
                            @include('boosts._row', ['boost' => $boost, 'person' => false])
                        @endforeach
                    </ul>
                @endif
                @error('boost')
                    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $message }}</span></p>
                @enderror
                @unless ($boosts->contains('status', 'requested'))
                    <details class="disclosure" @if ($errors->has('request_reason')) open @endif>
                        <summary>Ask for more effort</summary>
                        <form class="stack" method="post" action="{{ route('boosts.ask') }}" novalidate>
                            @csrf
                            <div class="form-row">
                                <div class="field">
                                    <label class="label" for="f-boost-task">For</label>
                                    <select class="input" id="f-boost-task" name="task">
                                        <option value="">All my AI features</option>
                                        @foreach (\App\Ai\Tasks::personal() as $name => $task)
                                            <option value="{{ $name }}" @selected(old('task') === $name)>{{ $task['label'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label class="label" for="f-boost-effort">Effort</label>
                                    <select class="input" id="f-boost-effort" name="effort">
                                        @foreach ($steps as $step => $label)
                                            <option value="{{ $step }}" @selected(old('effort', 'deep') === $step)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <x-field name="request_reason" label="What is it for" :required="true" maxlength="500" hint="Your CEO and the Super Admin see this." />
                            <div class="form-actions"><button type="submit" class="btn btn-secondary"><x-icon name="bolt" />Ask</button></div>
                        </form>
                    </details>
                @endunless
            </section>
        @endif

        @if ($membership)
            <section class="card stack" aria-labelledby="can">
                <h2 id="can">What I can do in {{ $company->name }}</h2>
                @if ($membership->isCeo())
                    <p class="muted">Manage people and departments, and:</p>
                @endif
                @if ($switches->isEmpty())
                    <p class="muted">Nothing yet. Your CEO sets your department and permissions.</p>
                @else
                    <x-switches :selected="$membership->switches()" :readonly="true" />
                @endif
            </section>
        @elseif ($user->is_super_admin)
            <section class="card stack" aria-labelledby="can">
                <h2 id="can">What I can do</h2>
                <p class="muted">Everything, in every company: the Super Admin holds every permission.</p>
            </section>
        @endif
    </div>

    <section class="card stack" aria-labelledby="mine">
        <div class="card-head">
            <h2 id="mine">My activity</h2>
            @if ($company)
                <a class="btn btn-sm btn-ghost" href="{{ route('activity', ['person' => $user->id]) }}">All<x-icon name="arrow-right" /></a>
            @endif
        </div>
        @if ($activity->isEmpty())
            <p class="muted">Nothing recorded yet.</p>
        @else
            <ul class="list">
                @foreach ($activity as $entry)
                    <li><x-activity-entry :entry="$entry" /></li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
