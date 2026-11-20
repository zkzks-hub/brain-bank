<?php

namespace App\Http\Controllers;

use App\Chat\Messages;
use App\Models\ChatConversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Messages (S13, system plan 14.3 and B12, switches C2 and C3;
 * docs/MESSAGES.md): the company's room and one-to-one private messages. The
 * rules are App\Chat\Messages.
 *
 * - /messages: the room, the person's private conversations with what is
 *   unread, starting a conversation, and the switch (CEOs, the Super Admin).
 * - /messages/room and /messages/{conversation}: the messages (newest page,
 *   oldest first; earlier ones behind a link) and the form.
 * - /messages/{conversation}/news: what came after the last message an open
 *   screen shows, as JSON, for the screen's own check every
 *   Messages::POLL_SECONDS seconds. What it brings is marked as read only
 *   for the page's own script (the X-Requested-With header), never for a
 *   link opened from elsewhere.
 * - Who: the room for the Super Admin inside the company, CEOs and C2;
 *   private conversations for the two people in them (CEOs and C3). While the
 *   company has Messages off, only the people who can switch it on open the
 *   page. Everything else is "not found".
 */
class MessagesController extends Controller
{
    public function index(Request $request): View
    {
        $company = $this->company();
        $user = $request->user();
        abort_unless(Messages::canOpen($user, $company), 404);
        $on = Messages::on($company);
        $canRoom = Messages::canRoom($user, $company);
        $canDirect = Messages::canDirect($user, $company);
        $room = $canRoom ? Messages::room($company) : null;
        $conversations = $canDirect ? Messages::conversations($user, $company) : collect();

        return view('messages.index', [
            'active' => 'messages',
            'company' => $company,
            'on' => $on,
            'canSwitch' => Messages::canSwitch($user, $company),
            'canRoom' => $canRoom,
            'canDirect' => $canDirect,
            'room' => $room,
            'roomUnread' => $room ? (Messages::unreadIn($user, $company, [$room->id])[$room->id] ?? 0) : 0,
            'roomPeople' => $on && Messages::canSwitch($user, $company) ? Messages::people($company, 'room')->count() : null,
            'directPeople' => $on && Messages::canSwitch($user, $company) ? Messages::people($company, 'direct')->count() : null,
            'conversations' => $conversations,
            'partners' => $canDirect ? Messages::people($company, 'direct')->except($user->id) : collect(),
        ]);
    }

    public function setting(Request $request): RedirectResponse
    {
        $company = $this->company();
        abort_unless(Messages::canSwitch($request->user(), $company), 404);
        $data = $request->validate(['messages' => ['required', 'in:on,off']], ['messages.*' => 'Choose On or Off.']);
        $on = $data['messages'] === 'on';
        $changed = Messages::switch($request->user(), $company, $on);

        return redirect()->route('messages')->with('status', ! $changed ? 'Nothing changed.'
            : ($on ? 'Messages are on for '.$company->name.'.' : 'Messages are off for '.$company->name.'. The messages are kept.'));
    }

    public function room(Request $request): View
    {
        $company = $this->company();
        abort_unless(Messages::canRoom($request->user(), $company), 404);

        return $this->thread($request, $company, Messages::room($company));
    }

    public function start(Request $request): RedirectResponse
    {
        $company = $this->company();
        abort_unless(Messages::canDirect($request->user(), $company), 404);
        $data = $request->validate(['person' => ['required', 'integer']], ['person.*' => 'Choose a colleague.']);

        return redirect()->route('messages.show', Messages::direct($company, $request->user(), (int) $data['person'])->id);
    }

    public function show(Request $request, int $conversation): View|RedirectResponse
    {
        [$company, $conversation] = $this->conversation($request, $conversation);
        if ($conversation->isRoom()) {
            return redirect()->route('messages.room');
        }

        return $this->thread($request, $company, $conversation);
    }

    public function store(Request $request, int $conversation): RedirectResponse
    {
        [$company, $conversation] = $this->conversation($request, $conversation);
        $data = $request->validate(['body' => ['required', 'string', 'max:'.(Messages::BODY_MAX + 500)]], [
            'body.required' => 'Write your message.',
            'body.max' => 'A message can have at most '.number_format(Messages::BODY_MAX).' characters.',
        ]);
        $message = Messages::send($company, $request->user(), $conversation, $data['body']);

        return redirect()->to($this->address($conversation).'#m-'.$message->id);
    }

    public function news(Request $request, int $conversation): JsonResponse|Response
    {
        [$company, $conversation] = $this->conversation($request, $conversation);
        $user = $request->user();
        $after = $this->number($request, 'after') ?? 0;
        // The time of the screen's last check, never older than a day and never ahead of now.
        $now = now()->getTimestamp();
        $since = $this->number($request, 'since');
        $since = $since === null ? null : min($now, max($now - 86400, $since));
        $news = Messages::news($conversation, $after, $since);
        $last = $news['messages']->isNotEmpty() ? (int) $news['messages']->last()->id : $after;
        // Read: only when the page's own script asks. A link to this address opened from elsewhere marks nothing.
        if ($news['messages']->isNotEmpty() && ! $news['more'] && $request->ajax()) {
            Messages::read($conversation, $user, $last);
            Messages::seen($conversation, $user, $news['messages']->modelKeys());
        }
        $unread = Messages::unread($user, $company, $conversation->id);
        if ($news['messages']->isEmpty() && $news['removed'] === [] && $request->query('unread') === (string) $unread) {
            return response()->noContent();
        }

        return response()->json([
            'last' => $last,
            'since' => $now,
            'more' => $news['more'],
            'count' => $news['messages']->count(),
            'from' => $news['messages']->map(fn ($m) => $m->author?->is_super_admin ? 'the Super Admin' : ($m->author?->name ?? 'a former colleague'))->unique()->values()->all(),
            'html' => $news['more'] ? '' : $news['messages']->map(fn ($m) => view('messages._message', [
                'message' => $m, 'conversation' => $conversation, 'company' => $company, 'user' => $user,
            ])->render())->implode(''),
            'removed' => $news['removed'],
            'unread' => $unread,
            'unreadLabel' => Messages::countLabel($unread),
        ]);
    }

    public function remove(Request $request, int $conversation, int $message): RedirectResponse
    {
        [$company, $conversation] = $this->conversation($request, $conversation);
        $status = Messages::remove($company, $request->user(), $conversation, $message);

        return redirect()->to($this->address($conversation).'#m-'.$message)->with('status', $status);
    }

    /** A whole number from the address, or null: digits only, and no longer than a number the database holds. */
    private function number(Request $request, string $key): ?int
    {
        $value = $request->query($key);

        return is_string($value) && ctype_digit($value) && strlen($value) <= 18 ? (int) $value : null;
    }

    /** The company and a conversation this person may open; else "not found". */
    private function conversation(Request $request, int $id): array
    {
        $company = $this->company();
        $conversation = Messages::find($request->user(), $company, $id);
        abort_unless($conversation, 404);

        return [$company, $conversation];
    }

    private function address(ChatConversation $conversation): string
    {
        return url(Messages::address($conversation));
    }

    private function thread(Request $request, Tenant $company, ChatConversation $conversation): View
    {
        /** @var User $user */
        $user = $request->user();
        $before = $this->number($request, 'before');
        $page = Messages::page($conversation, $before);
        $newest = $before === null;
        // The last message this page shows: what the person has read, and where the page's script asks on from.
        $last = $newest ? (int) ($page['messages']->last()?->id ?? 0) : 0;
        Messages::read($conversation, $user, $last);
        Messages::seen($conversation, $user, $page['messages']->modelKeys());
        $other = $conversation->isRoom() ? null : User::query()->find($conversation->otherThan($user->id), ['id', 'name']);

        return view('messages.show', [
            'active' => 'messages',
            'company' => $company,
            'conversation' => $conversation,
            'name' => $conversation->isRoom() ? 'The room' : ($other?->name ?? 'A former colleague'),
            'messages' => $page['messages'],
            'earlier' => $page['earlier'],
            'newest' => $newest,
            'last' => $last,
            'since' => now()->getTimestamp(),
            'closed' => Messages::closed($user, $company, $conversation),
            'people' => $conversation->isRoom() ? Messages::people($company, 'room')->count() : null,
            'unread' => Messages::unread($user, $company, $conversation->id),
        ]);
    }
}
