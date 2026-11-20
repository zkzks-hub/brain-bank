{{--
    The unread count of Messages on a navigation item: a number for the eye, words for a screen reader.
    $item: the navigation item (only Messages carries 'unread'); $class: nav-count (side rail, account
    menu), tab-count (tab bar) or menu-count (on the account picture, on phones, when Messages is not in
    the tab bar); $words: what the number counts, read after the item's name.
    The element is there with nothing unread too (hidden), so an open conversation can update it
    (public/js/messages.js looks for data-messages-unread).
--}}
@if (array_key_exists('unread', $item))
    @php($n = (int) $item['unread'])
    <span class="{{ $class }}" data-messages-unread{{ $n === 0 ? ' hidden' : '' }}><span aria-hidden="true" data-count>{{ \App\Chat\Messages::countLabel($n) }}</span><span class="visually-hidden">, <span data-count>{{ \App\Chat\Messages::countLabel($n) }}</span> {{ $words ?? 'unread' }}</span></span>
@endif
