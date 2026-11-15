{{--
    Where a task can go, as one radio group named "to": people ("p:<id>"), departments ("d:<id>"),
    the open board ("board"), and for managers a card's topic's people ("queue").
    $targets: Tasks::targets(). $topic: the task's topic (to say who holds it). $queue: offer "queue".
    $selected: the current choice. $legend: the group's label.
--}}
@php
    $queue ??= false;
    $selected = (string) old('to', $selected ?? '');
@endphp
<fieldset class="choice-list" @error('to') aria-describedby="to-error" @enderror>
    <legend class="label">{{ $legend }}</legend>
    @if ($targets['departments']->isNotEmpty())
        <p class="hint">A department: the first of its people who may answer it claims it.</p>
        @foreach ($targets['departments'] as $id => $d)
            <label class="choice"><input type="radio" name="to" value="d:{{ $id }}" @checked($selected === 'd:'.$id)>
                <span>{{ $d['name'] }} <span class="muted">· {{ $d['people'] }} {{ $d['people'] === 1 ? 'person' : 'people' }} may answer it</span></span></label>
        @endforeach
    @endif
    <label class="choice"><input type="radio" name="to" value="board" @checked($selected === 'board')>
        <span>The open board <span class="muted">· anyone who may answer it can claim it</span></span></label>
    @if ($queue)
        <label class="choice"><input type="radio" name="to" value="queue" @checked($selected === 'queue')>
            <span>Back to the topic's people <span class="muted">· the card is in their review queues again, and the task ends</span></span></label>
    @endif
    @if ($targets['people']->isNotEmpty())
        <p class="hint">A person:</p>
        @foreach ($targets['people'] as $id => $person)
            <label class="choice"><input type="radio" name="to" value="p:{{ $id }}" @checked($selected === 'p:'.$id)>
                <span>{{ $person['name'] }} <span class="muted">{{ $person['department'] ? '· '.$person['department'] : '' }}{{ $topic && in_array($topic, $person['own'], true) ? ' · holds '.$topic : '' }}</span></span></label>
        @endforeach
    @endif
</fieldset>
@error('to')
    <p class="field-error" id="to-error"><x-icon name="alert-circle" />{{ $message }}</p>
@enderror
