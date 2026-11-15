{{-- The Help search form. $id: the field's id (the form appears twice on a help page: side list and phone menu). --}}
<form class="help-search" method="get" action="{{ route('help') }}" role="search" aria-label="Search Help">
    <label class="label" for="{{ $id }}">Search Help</label>
    <div class="help-search-row">
        <input class="input" type="search" id="{{ $id }}" name="q" value="{{ $query ?? '' }}" maxlength="{{ \App\Help\Manual::MAX_QUERY }}" autocomplete="off" spellcheck="false" enterkeyhint="search">
        <button type="submit" class="btn {{ ($compact ?? false) ? 'btn-secondary btn-icon' : '' }}">
            <x-icon name="search" /><span @class(['visually-hidden' => $compact ?? false])>Search</span>
        </button>
    </div>
</form>
