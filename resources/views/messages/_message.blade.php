{{--
    One message of a conversation (the page, and the JSON an open screen asks for). $message with its
    author and remover, $conversation, $company, $user (the reader). Text is escaped; only addresses of
    Brain Bank's own pages become links (App\Chat\Messages::html).
--}}
@php
    $own = (int) $message->user_id === (int) $user->id;
    $author = $message->author?->is_super_admin ? 'Super Admin' : ($message->author?->name ?? 'A former colleague');
@endphp
<li id="m-{{ $message->id }}" class="message{{ $own ? ' message-own' : '' }}" data-message="{{ $message->id }}">
    <div class="message-head">
        <p class="row-meta">
            <strong class="comment-author">{{ $own ? 'You' : $author }}</strong>
            · <time datetime="{{ $message->created_at->toIso8601String() }}" title="{{ \App\Chat\Messages::whenFull($message->created_at, $user) }}">{{ \App\Chat\Messages::when($message->created_at, $user) }}</time>
        </p>
        @if (\App\Chat\Messages::canRemove($message, $conversation, $user, $company))
            <form method="post" action="{{ route('messages.remove', [$conversation->id, $message->id]) }}" data-remove>
                @csrf
                <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="x" />Remove<span class="visually-hidden"> {{ $own ? 'your message' : 'the message of '.$author }} of {{ \App\Chat\Messages::when($message->created_at, $user) }}</span></button>
            </form>
        @endif
    </div>
    @if ($message->isRemoved())
        <p class="muted"><em>Removed{{ (int) $message->removed_by === (int) $message->user_id ? ' by the person who wrote it' : ($message->remover ? ' by '.($message->remover->is_super_admin ? 'the Super Admin' : $message->remover->name) : '') }}.</em></p>
    @else
        <p class="comment-body" data-body>{{ \App\Chat\Messages::html((string) $message->body) }}</p>
    @endif
</li>
