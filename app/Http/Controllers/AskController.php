<?php

namespace App\Http\Controllers;

use App\Knowledge\Ask;
use App\Knowledge\FactDesk;
use App\Models\AiChat;
use App\Models\AiChatMessage;
use App\Models\AskedQuestion;
use App\Models\Gap;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Ask (S10 part 3, system plan 14.2 and B11, switch C1; docs/ASK.md): a
 * person's own conversations with the company's knowledge. The work is
 * App\Knowledge\Ask; answers come in the background.
 *
 * Who: the company's active people with C1, their own conversations only.
 * The company's CEOs and the Super Admin also open the list page to decide
 * whether general answers are allowed. Everyone else, and anyone else's
 * conversation, gets "not found".
 */
class AskController extends Controller
{
    /** Seconds between checks while a question is answered, and how long the page keeps checking by itself. */
    public const CHECK_SECONDS = 4;

    public const CHECK_FOR_SECONDS = 180;

    /** Questions sent to the open board listed on the Ask page. */
    public const ASKED_SHOWN = 10;

    public function index(Request $request): View
    {
        $company = Workspace::current()?->tenant;
        $user = $request->user();
        $canUse = Ask::canUse($user, $company);
        abort_unless($company && ($canUse || Ask::canSetGeneral($user, $company)), 404);
        $before = ctype_digit((string) $request->query('before'))
            ? AiChat::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->find((int) $request->query('before')) : null;
        $chats = $canUse ? Ask::chats($user, $company, $before) : collect();
        $asked = $canUse ? AskedQuestion::query()->where('tenant_id', $company->id)->where('asked_by', $user->id)
            ->with('family:id,name')->orderByDesc('id')->limit(self::ASKED_SHOWN)->get() : collect();

        return view('ask.index', [
            'active' => 'ask',
            'company' => $company,
            'canUse' => $canUse,
            'canSetGeneral' => Ask::canSetGeneral($user, $company),
            'general' => Ask::generalAllowed($company),
            'families' => $canUse ? Ask::familyChoices($company) : collect(),
            'chats' => $chats->take(Ask::CHATS_SHOWN),
            'older' => $chats->count() > Ask::CHATS_SHOWN ? $chats->get(Ask::CHATS_SHOWN - 1)?->id : null,
            'paged' => $before !== null,
            'asked' => $asked,
            'states' => $this->states($company, $asked),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$user, $company] = $this->person($request);
        $data = $this->question($request);
        $message = Ask::ask($user, $company, null, $data['question'], $data['family']);

        return redirect()->to(route('ask.show', $message->ai_chat_id).'#m-'.$message->id);
    }

    public function show(Request $request, int $chat): View
    {
        [$user, $company] = $this->person($request);
        $chat = $this->chat($company, $user, $chat);
        $messages = AiChatMessage::query()->where('tenant_id', $company->id)->where('ai_chat_id', $chat->id)
            ->orderByDesc('id')->limit(Ask::TURNS_SHOWN)->get()->reverse()->values();
        $asked = AskedQuestion::query()->where('tenant_id', $company->id)->whereIn('id', $messages->pluck('asked_question_id')->filter())
            ->with('family:id,name')->get()->keyBy('id');
        $busy = $messages->first(fn (AiChatMessage $m) => $m->busy());
        $families = Ask::familyChoices($company);

        return view('ask.show', [
            'active' => 'ask',
            'company' => $company,
            'chat' => $chat,
            'messages' => $messages,
            'earlier' => $chat->turns > $messages->count(),
            'asked' => $asked,
            'states' => $this->states($company, $asked->values()),
            'families' => $families,
            'familyNames' => $families->pluck('name', 'id'),
            'general' => Ask::generalAllowed($company),
            'factLinks' => FactDesk::canSee($user, $company),
            'checking' => $busy && $request->query('wait') !== 'off' && $busy->created_at->gt(now()->subSeconds(self::CHECK_FOR_SECONDS)),
            'busy' => $busy !== null,
            'checkSeconds' => self::CHECK_SECONDS,
        ]);
    }

    /** A question in one of the person's conversations: a follow-up, or the same question again with a family chosen. */
    public function follow(Request $request, int $chat): RedirectResponse
    {
        [$user, $company] = $this->person($request);
        $chat = $this->chat($company, $user, $chat);
        $data = $this->question($request);
        $message = Ask::ask($user, $company, $chat, $data['question'], $data['family']);

        return redirect()->to(route('ask.show', $chat->id).'#m-'.$message->id);
    }

    public function destroy(Request $request, int $chat): RedirectResponse
    {
        [$user, $company] = $this->person($request);
        Ask::remove($this->chat($company, $user, $chat), $user, $company);

        return redirect()->route('ask')->with('status', 'The conversation is deleted. Questions you sent to the open board stay there.');
    }

    public function generalAnswer(Request $request, int $message): RedirectResponse
    {
        [$user, $company] = $this->person($request);
        $message = $this->message($company, $user, $message);
        $general = Ask::general($message, $user, $company);

        return redirect()->to(route('ask.show', $general->ai_chat_id).'#m-'.$general->id);
    }

    public function board(Request $request, int $message): RedirectResponse
    {
        [$user, $company] = $this->person($request);
        $message = $this->message($company, $user, $message);
        $data = $request->validate(['family' => ['nullable', 'integer']]);
        Ask::sendToBoard($message, $user, $company, isset($data['family']) ? (int) $data['family'] : null, null);

        return redirect()->to(route('ask.show', $message->ai_chat_id).'#m-'.$message->id)
            ->with('status', 'Sent to the open board. You hear it when a colleague\'s answer is found true.');
    }

    public function retry(Request $request, int $message): RedirectResponse
    {
        [$user, $company] = $this->person($request);
        $message = $this->message($company, $user, $message);
        $done = Ask::retry($message, $user, $company);

        return redirect()->to(route('ask.show', $message->ai_chat_id).'#m-'.$message->id)
            ->with('status', $done ? 'It is being answered again.' : 'This answer is not waiting to be tried again.');
    }

    public function withdraw(Request $request, int $asked): RedirectResponse
    {
        [$user, $company] = $this->person($request);
        $asked = AskedQuestion::query()->where('tenant_id', $company->id)->where('asked_by', $user->id)->findOrFail($asked);
        $done = Ask::withdraw($asked, $user, $company);
        $chat = $asked->ai_chat_message_id
            ? AiChatMessage::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($asked->ai_chat_message_id)->value('ai_chat_id') : null;
        $to = $chat ? route('ask.show', $chat).'#m-'.$asked->ai_chat_message_id : route('ask');

        return redirect()->to($to)->with('status', $done ? 'Taken back from the open board.' : 'This question no longer waits on the open board.');
    }

    /** Whether Ask may give answers from outside the knowledge base (the company's CEOs and the Super Admin). */
    public function setting(Request $request): RedirectResponse
    {
        $company = Workspace::current()?->tenant;
        abort_unless($company && Ask::canSetGeneral($request->user(), $company), 404);
        $data = $request->validate(['general' => ['required', 'in:on,off']], ['general.required' => 'Choose on or off.', 'general.in' => 'Choose on or off.']);
        $changed = Ask::setGeneral($request->user(), $company, $data['general'] === 'on');

        return redirect()->route('ask')->with('status', ! $changed ? 'Nothing changed.' : ($data['general'] === 'on'
            ? 'Ask may now give general answers when the knowledge has none. They are always marked as not from the knowledge base.'
            : 'Ask answers from the knowledge base only.'));
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{question: string, family: ?int} */
    private function question(Request $request): array
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:'.(Ask::QUESTION_MAX + 200)],
            'family' => ['nullable', 'integer'],
        ], [
            'question.required' => 'Write your question.',
            'question.max' => 'A question can have at most '.Ask::QUESTION_MAX.' characters. Ask one thing at a time.',
        ]);

        return ['question' => $data['question'], 'family' => isset($data['family']) ? (int) $data['family'] : null];
    }

    /**
     * Where each question sent to the board stands. One query.
     *
     * @param  \Illuminate\Support\Collection<int, AskedQuestion>  $asked
     * @return array<int, string>
     */
    private function states(Tenant $company, $asked): array
    {
        if ($asked->isEmpty()) {
            return [];
        }
        $gaps = Gap::query()->where('tenant_id', $company->id)->where('kind', 'asked')->whereIn('asked_question_id', $asked->pluck('id'))
            ->get(['id', 'asked_question_id', 'status'])->keyBy('asked_question_id');

        return $asked->mapWithKeys(fn (AskedQuestion $q) => [$q->id => Ask::boardState($q, $gaps[$q->id] ?? new Gap(['status' => 'open']))])->all();
    }

    /** @return array{0: User, 1: Tenant} */
    private function person(Request $request): array
    {
        $company = Workspace::current()?->tenant;
        abort_unless($company && Ask::canUse($request->user(), $company), 404);

        return [$request->user(), $company];
    }

    private function chat(Tenant $company, User $user, int $id): AiChat
    {
        return AiChat::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->findOrFail($id);
    }

    private function message(Tenant $company, User $user, int $id): AiChatMessage
    {
        return AiChatMessage::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->findOrFail($id);
    }
}
