{{-- Options for a model select, grouped by provider. On an internal task, models of providers that may not receive internal knowledge are marked. --}}
@if ($blank)
    <option value="">None</option>
@endif
@foreach ($models as $provider => $list)
    <optgroup label="{{ $provider }}">
        @foreach ($list as $model)
            <option value="{{ $model->id }}" @selected($selected === $model->id)>{{ $model->label }}@if ($internal && ! $model->provider->internal_knowledge) (may not receive internal knowledge)@endif</option>
        @endforeach
    </optgroup>
@endforeach
