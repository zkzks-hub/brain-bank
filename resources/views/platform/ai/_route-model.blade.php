{{-- A routed model as provider · label, or a dash. --}}
@if ($model)
    <span class="row-main"><span class="row-title">{{ $model->label }}</span><span class="row-meta">{{ $model->provider->name }}@unless ($model->active && $model->provider->active) · switched off @endunless</span></span>
@else
    <span class="muted">None</span>
@endif
