@extends('shell')

@section('title', 'Design system')

@section('content')
<header class="stack-sm measure">
    <p class="eyebrow">Super Admin only</p>
    <h1>Design system</h1>
    <p class="muted">Vault tokens and components as the app uses them. Use <strong>Theme</strong> in the account menu (or your device's setting with System) to check the dark theme. Tokens live in <code>public/css/tokens.css</code>, components in <code>public/css/app.css</code>.</p>
</header>

<section class="ds-section" aria-labelledby="ds-colour">
    <h2 id="ds-colour">Colour</h2>
    <div class="swatches">
        @foreach ([
            ['bg', 'Page ground', '--color-bg'],
            ['surface', 'Surface', '--color-surface'],
            ['border', 'Border', '--color-border'],
            ['text', 'Text', '--color-text'],
            ['muted', 'Secondary text', '--color-text-muted'],
            ['primary', 'Vault green', '--color-primary'],
            ['primary-soft', 'Selected', '--color-primary-soft'],
            ['panel', 'Brand panel', '--color-panel'],
            ['accent', 'Brass', '--color-accent'],
            ['accent-text', 'Brass text', '--color-accent-text'],
            ['success', 'Success', '--color-success'],
            ['warning', 'Warning', '--color-warning'],
            ['danger', 'Danger', '--color-danger'],
            ['info', 'Info', '--color-info'],
        ] as [$key, $name, $token])
            <div class="swatch">
                <span class="swatch-chip sw-{{ $key }}"></span>
                <span class="swatch-name"><b>{{ $name }}</b><code>{{ $token }}</code></span>
            </div>
        @endforeach
    </div>
</section>

<section class="ds-section" aria-labelledby="ds-type">
    <h2 id="ds-type">Type</h2>
    <div class="card type-scale">
        <div><code>4xl · Fraunces</code><span class="t-4xl">412</span></div>
        <div><code>3xl · Fraunces</code><span class="t-3xl">Knowledge coverage</span></div>
        <div><code>2xl · Fraunces</code><span class="t-2xl">Mount-on-metal tags</span></div>
        <div><code>xl · Source Sans 3</code><span class="t-xl">Cards waiting for review</span></div>
        <div><code>lg · Source Sans 3</code><span class="t-lg">Sources checked this week</span></div>
        <div><code>md · Source Sans 3</code><span class="t-md">Every statement shows its source and who approved it.</span></div>
        <div><code>sm · Source Sans 3</code><span class="t-sm muted">Updated 4 min ago by the Sales team</span></div>
    </div>
</section>

<div class="ds-grid">
    <section class="ds-section" aria-labelledby="ds-buttons">
        <h2 id="ds-buttons">Buttons</h2>
        <div class="card stack">
            <div class="cluster">
                <button type="button" class="btn">Approve</button>
                <button type="button" class="btn btn-secondary">Correct</button>
                <button type="button" class="btn btn-ghost">Skip</button>
            </div>
            <div class="cluster">
                <button type="button" class="btn btn-danger">Disable account</button>
                <button type="button" class="btn btn-sm btn-secondary">Small</button>
                <button type="button" class="btn" disabled>Disabled</button>
            </div>
        </div>
    </section>

    <section class="ds-section" aria-labelledby="ds-status">
        <h2 id="ds-status">Status</h2>
        <div class="card stack">
            <div class="cluster">
                <span class="chip chip-success"><x-icon name="check-circle" />Approved</span>
                <span class="chip chip-warning"><x-icon name="alert-triangle" />Needs review</span>
                <span class="chip chip-danger"><x-icon name="alert-circle" />Conflict</span>
            </div>
            <div class="cluster">
                <span class="chip chip-info"><x-icon name="info" />Forwarded</span>
                <span class="chip"><x-icon name="draft" />Draft</span>
                <span class="chip chip-brass"><x-icon name="award" />+120 points</span>
            </div>
        </div>
    </section>
</div>

<div class="ds-grid">
    <section class="ds-section" aria-labelledby="ds-form">
        <h2 id="ds-form">Form fields</h2>
        <div class="card stack">
            <div class="field">
                <label class="label" for="ds-name">Full name</label>
                <input class="input" id="ds-name" type="text" value="Ada Lovelace" autocomplete="off">
            </div>
            <div class="field">
                <label class="label" for="ds-email">Work email</label>
                <input class="input" id="ds-email" type="email" value="ada@" aria-invalid="true" aria-describedby="ds-email-error" autocomplete="off">
                <p class="field-error" id="ds-email-error"><x-icon name="alert-circle" />Enter a full email address, like name@company.com.</p>
            </div>
            <div class="field">
                <label class="label" for="ds-dept">Department</label>
                <input class="input" id="ds-dept" type="text" aria-describedby="ds-dept-hint" autocomplete="off">
                <p class="hint" id="ds-dept-hint">Cards on this department's topics will reach this person.</p>
            </div>
        </div>
    </section>

    <section class="ds-section" aria-labelledby="ds-alerts">
        <h2 id="ds-alerts">Messages</h2>
        <div class="stack">
            <div class="alert alert-error"><x-icon name="alert-circle" /><p>Sign-in failed. Check the email and password and try again.</p></div>
            <div class="alert alert-success"><x-icon name="check-circle" /><p>12 statements approved. They are now in the knowledge base.</p></div>
            <div class="alert alert-warning"><x-icon name="alert-triangle" /><p>3 statements disagree with their sources. Review them before publishing.</p></div>
            <div class="alert alert-info"><x-icon name="info" /><p>The question was forwarded to Tech Support.</p></div>
        </div>
    </section>
</div>

<div class="ds-grid">
    <section class="ds-section" aria-labelledby="ds-card">
        <h2 id="ds-card">Dashboard card</h2>
        <article class="card card-raised stack">
            <div class="card-head">
                <span class="eyebrow">Mount-on-metal tags</span>
                <span class="chip chip-warning"><x-icon name="alert-triangle" />3 conflicts</span>
            </div>
            <h3>Knowledge coverage</h3>
            <div class="stat">
                <div class="stat-row"><span class="stat-value">68<span class="stat-unit">%</span></span><span class="stat-note">of 412 statements approved</span></div>
            </div>
            <svg class="meter" viewBox="0 0 412 10" preserveAspectRatio="none" role="img" aria-label="280 approved, 91 in review, 41 gaps">
                <rect class="meter-a" x="0" width="279" height="10"/>
                <rect class="meter-b" x="281" width="89" height="10"/>
                <rect class="meter-c" x="372" width="40" height="10"/>
            </svg>
            <ul class="legend">
                <li><span class="key key-a"></span>Approved <b>280</b></li>
                <li><span class="key key-b"></span>In review <b>91</b></li>
                <li><span class="key key-c"></span>Gaps <b>41</b></li>
            </ul>
            <div class="cluster">
                <a class="btn" href="#main">Start a 10-minute review<x-icon name="arrow-right" /></a>
                <a class="btn btn-secondary" href="#main">View gaps</a>
            </div>
        </article>
    </section>

    <section class="ds-section" aria-labelledby="ds-table">
        <h2 id="ds-table">Table</h2>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Family</th><th scope="col" class="num">Approved</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    <tr><th scope="row">Mount-on-metal tags</th><td class="num">280</td><td><span class="chip chip-warning"><x-icon name="alert-triangle" />Needs review</span></td></tr>
                    <tr><th scope="row">Laundry tags</th><td class="num">96</td><td><span class="chip chip-success"><x-icon name="check-circle" />Approved</span></td></tr>
                    <tr><th scope="row">Handheld readers</th><td class="num">0</td><td><span class="chip"><x-icon name="draft" />Draft</span></td></tr>
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
