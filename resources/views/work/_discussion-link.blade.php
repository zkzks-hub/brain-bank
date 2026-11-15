{{--
    The way into an object's discussion (docs/WORK.md "Part 3"), with how many comments it has.
    $discussion: Discussions::linkFor() (null: the reader does not see it, nothing is shown). $plain: a text link, not a button.
--}}
@if ($discussion)
    <a class="{{ ($plain ?? false) ? '' : 'btn btn-secondary ' }}discussion-link" href="{{ route('discussions.show', [$discussion['type'], $discussion['id']]) }}">
        <x-icon name="chat" />Discussion
        <span class="muted">· {{ $discussion['count'] === 0 ? 'no comments yet' : ($discussion['count'] === 1 ? '1 comment' : $discussion['count'].' comments') }}</span>
    </a>
@endif
