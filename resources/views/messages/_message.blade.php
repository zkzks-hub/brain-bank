{{--
    One message of a conversation (the page, and the JSON an open screen asks for). $message with its
    author and remover, $conversation, $company, $user (the reader), $canAdd (the reader adds knowledge,
    R2). Text is escaped; only addresses of Brain Bank's own pages become links (App\Chat\Messages::html).
    data-actions and data-with-text: what the page's script takes away when the message is removed.
--}}
@php
    $own = (int) $message->user_id === (int) $user->id;
    $author = $message->author?->is_super_admin ? 'Super Admin' : ($message->author?->name ?? 'A former colleague');
    $when = \App\Chat\Messages::when($message->created_at, $user);
    $adds = ($canAdd ?? false) && $own;
    $canAddIt = $adds && ! $message->isRemoved() && $message->addition_id === null;
    $canRemove = \App\Chat\Messages::canRemove($message, $conversation, $user, $company);
@endphp
<li id="m-{{ $message->id }}" class="message{{ $own ? ' message-own' : '' }}" data-message="{{ $message->id }}">
    <div class="message-head">
        <p class="row-meta">
            <strong class="comment-author">{{ $own ? 'You' : $author }}</strong>
            · <time datetime="{{ $message->created_at->toIso8601String() }}" title="{{ \App\Chat\Messages::whenFull($message->created_at, $user) }}">{{ $when }}</time>
        </p>
        @if ($canAddIt || $canRemove)
            <div class="cluster message-actions" data-actions>
                @if ($canAddIt)
                    <a class="btn btn-ghost btn-sm" href="{{ route('messages.add', [$conversation->id, $message->id]) }}"><x-icon name="pencil" />Add to the knowledge<span class="visually-hidden">: your message of {{ $when }}</span></a>
                @endif
                @if ($canRemove)
                    <form method="post" action="{{ route('messages.remove', [$conversation->id, $message->id]) }}" data-remove>
                        @csrf
                        <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="x" />Remove<span class="visually-hidden"> {{ $own ? 'your message' : 'the message of '.$author }} of {{ $when }}</span></button>
                    </form>
                @endif
            </div>
        @endif
    </div>
    @if ($message->isRemoved())
        <p class="muted"><em>Removed{{ (int) $message->removed_by === (int) $message->user_id ? ' by the person who wrote it' : ($message->remover ? ' by '.($message->remover->is_super_admin ? 'the Super Admin' : $message->remover->name) : '') }}.</em></p>
    @else
        <p class="comment-body" data-body>{{ \App\Chat\Messages::html((string) $message->body) }}</p>
        @if ($message->addition_id)
            <p class="cluster" data-with-text><span class="chip chip-success">Added to the knowledge</span>
                @if ($adds)
                    <a href="{{ route('review.added.show', $message->addition_id) }}">See your text<span class="visually-hidden"> from your message of {{ $when }}</span></a>
                @endif
            </p>
        @endif
    @endif
</li>
