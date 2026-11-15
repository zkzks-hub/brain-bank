{{-- The parts of the website advisor screen. $here: index, questions, tests or settings. --}}
<nav class="subnav subnav-wrap" aria-label="Website advisor">
    <a href="{{ route('advisor') }}" @if ($here === 'index') aria-current="page" @endif><x-icon name="chat" />Conversations</a>
    <a href="{{ route('advisor.questions') }}" @if ($here === 'questions') aria-current="page" @endif><x-icon name="gap" />Not answered</a>
    <a href="{{ route('advisor.tests') }}" @if ($here === 'tests') aria-current="page" @endif><x-icon name="gauge" />Test set</a>
    @if (\App\Advisor\Settings::canChange(auth()->user(), $company))
        <a href="{{ route('advisor.settings') }}" @if ($here === 'settings') aria-current="page" @endif><x-icon name="gear" />Settings</a>
    @endif
</nav>
