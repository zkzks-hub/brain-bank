{{-- Ledger rows as a table. $calls: AiCall rows with aiModel.provider and tenant loaded. $showTask adds the task column. --}}
<div class="table-wrap" tabindex="0" role="region" aria-label="Table of AI calls">
    <table class="table">
        <caption class="visually-hidden">AI calls</caption>
        <thead>
            <tr>
                <th scope="col">When</th>
                @if ($showTask ?? false)<th scope="col">Task</th>@endif
                <th scope="col">Company</th>
                <th scope="col">Model</th>
                <th scope="col">Step</th>
                <th scope="col" class="num">Tokens in · out</th>
                <th scope="col" class="num">Cost $</th>
                <th scope="col" class="num">Seconds</th>
                <th scope="col">Outcome</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($calls as $call)
                <tr>
                    <td class="nowrap"><time datetime="{{ $call->created_at->toIso8601String() }}">{{ $call->created_at->format('j M, H:i:s') }}</time></td>
                    @if ($showTask ?? false)
                        <td><a href="{{ route('platform.ai.tasks.show', $call->task) }}">{{ \App\Ai\Tasks::ALL[$call->task]['label'] ?? $call->task }}</a></td>
                    @endif
                    <td>{{ $call->tenant?->name ?? 'Platform' }}</td>
                    <td>
                        @if ($call->aiModel)
                            <span class="row-main"><span class="row-title">{{ $call->aiModel->label }}</span><span class="row-meta">{{ $call->aiModel->provider->name }}</span></span>
                        @else
                            <span class="muted">None</span>
                        @endif
                    </td>
                    <td>
                        {{ ['main' => 'Main', 'fallback' => 'Fallback', 'chosen' => 'Try'][$call->route] ?? $call->route }} · {{ ['first' => 'request', 'retry' => 'retry', 'repair' => 'repair'][$call->step] ?? $call->step }}
                        @if ($call->tried_by && $call->personal)
                            <span class="row-meta">Try by {{ $call->triedBy?->name ?? 'a removed account' }} as {{ $call->user?->name ?? 'a removed account' }}</span>
                        @endif
                    </td>
                    <td class="num">{{ number_format($call->input_tokens) }} · {{ number_format($call->output_tokens) }}</td>
                    <td class="num">{{ number_format((float) $call->cost, 4) }}</td>
                    <td class="num">{{ number_format($call->milliseconds / 1000, 1) }}</td>
                    <td>
                        <span class="stack-xs">
                            @include('platform.ai._outcome', ['outcome' => $call->outcome])
                            @if ($call->error)
                                <span class="row-meta">{{ \Illuminate\Support\Str::limit($call->error, 140) }}</span>
                            @endif
                        </span>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
