{{-- The parts of Publish: the batches, the public preview, the policy table. $here: index, preview or policy. --}}
<nav class="subnav subnav-wrap" aria-label="Publish">
    <a href="{{ route('publish') }}" @if ($here === 'index') aria-current="page" @endif><x-icon name="globe" />Batches</a>
    <a href="{{ route('publish.preview') }}" @if ($here === 'preview') aria-current="page" @endif><x-icon name="search" />Public preview</a>
    <a href="{{ route('publish.policy') }}" @if ($here === 'policy') aria-current="page" @endif><x-icon name="scale" />Policy table</a>
</nav>
