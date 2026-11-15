<?php

namespace Tests\Feature;

use App\Jobs\AnswerAsk;
use App\Knowledge\Ask;
use App\Knowledge\CrossCheck;
use App\Knowledge\Gaps;
use App\Models\ActivityEntry;
use App\Models\Addition;
use App\Models\AiCall;
use App\Models\AiChat;
use App\Models\AiChatMessage;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\AskedQuestion;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Notice;
use App\Models\PointsLine;
use App\Models\Setting;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Ask (S10 part 3, docs/ASK.md): who uses it and sees what; the family told
 * from the question; answers from checked knowledge only, checked in code;
 * follow-ups; no AI call when there is nothing to answer from; the open board
 * loop (send, answer, notice, withdraw, credit); general answers behind the
 * company's switch, without the knowledge; waiting for AI and retries;
 * limits; deleting; tenant isolation and query counts.
 */
class AskTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    private const KEY = 'sk-ask-answer-0000000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Sleep::fake();
    }

    /** MT-100 (site 10): read range 6 m approved, temperature -40 to 85 °C corrected and public; one answer found true. */
    private function catalog(Tenant $company, string $slug = 'tags', array $products = [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]): CatalogFamily
    {
        $family = $this->family($company, $products, $slug);
        $first = array_key_first($products);
        $page = $this->source($company, $first, 'page', 'http://rfid.local/p/'.$first.'/'.$slug);
        $this->said($page, 'Read range', '6', 'm');
        $this->said($page, 'Operating temperature', '-40 to 85', '°C');
        CrossCheck::product($company->id, $first);
        $fact = fn (string $attribute) => Fact::query()->where('tenant_id', $company->id)->where('site_id', $first)->where('attribute', $attribute)->firstOrFail();
        $fact('Read range')->forceFill(['status' => 'approved'])->save();
        $fact('Operating temperature')->forceFill(['status' => 'corrected', 'visibility' => 'public'])->save();
        $this->draftCard($family, 'T2', 'Made for steel containers and racks.', ['question' => 'applications'])
            ->forceFill(['status' => 'done', 'outcome' => 'approved', 'reviewed_at' => now()])->save();

        return $family;
    }

    private function model(?Tenant $company = null, bool $consent = true): AiModel
    {
        $provider = new AiProvider(['name' => 'DeepSeek', 'kind' => 'openai_compatible', 'base_url' => 'https://api.deepseek.com', 'internal_knowledge' => true,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();
        $model = $provider->models()->create(['model' => 'deepseek-1', 'label' => 'DeepSeek One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
        AiRoute::create(['task' => 'chat_answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        AiRoute::create(['task' => 'chat_general', 'ai_model_id' => $model->id, 'effort' => 'light']);
        if ($consent && $company) {
            AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => $provider->id]);
        }

        return $model;
    }

    /** @var ?callable what the fake model answers now */
    private $reply = null;

    /** @var list<string> the prompts the fake model was sent */
    private array $prompts = [];

    /** Each request answers with $answer(prompt) as the model's JSON. A later call changes the answer. */
    private function fakeModel(callable $answer): void
    {
        if ($this->reply === null) {
            Http::fake(['https://api.deepseek.com/*' => function (HttpRequest $request) {
                $this->prompts[] = $prompt = $request['messages'][1]['content'] ?? '';

                return Http::response([
                    'model' => 'deepseek-1', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
                    'choices' => [['message' => ['content' => json_encode(($this->reply)($prompt))], 'finish_reason' => 'stop']],
                ]);
            }]);
        }
        $this->reply = $answer;
    }

    /** The id the prompt gives the source whose text holds $needle. */
    private static function ref(string $prompt, string $needle): string
    {
        preg_match_all('/"id": "(s\d+)",\s+"kind": "[a-z]+",(?:\s+"family": "[^"]*",)?\s+"text": "([^"]*)"/', $prompt, $m, PREG_SET_ORDER);
        foreach ($m as [, $id, $text]) {
            if (str_contains(json_decode('"'.$text.'"'), $needle)) {
                return $id;
            }
        }

        return 's0';
    }

    /** Two sentences that pass and two the check removes. */
    private function answer(string $prompt): array
    {
        return ['answered' => true, 'missing' => null, 'sentences' => [
            ['text' => 'The MT-100 reads up to 6 m.', 'sources' => [self::ref($prompt, 'Read range')]],
            ['text' => 'It works from -40 to 85 °C.', 'sources' => [self::ref($prompt, 'Operating temperature')]],
            ['text' => 'It lasts 10 years outside.', 'sources' => [self::ref($prompt, 'Read range')]],
            ['text' => 'Everyone likes it.', 'sources' => []],
        ]];
    }

    private function sales(Tenant $company, string $name = 'Sam Sales'): User
    {
        return $this->member($company, ['name' => $name], department: 'Sales');
    }

    private function ask(User $user, string $question, ?int $family = null, ?AiChat $chat = null): AiChatMessage
    {
        $this->actingAs($user)->post($chat ? route('ask.follow', $chat) : route('ask.store'), array_filter(['question' => $question, 'family' => $family]))
            ->assertRedirect();

        return AiChatMessage::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    public function test_who_uses_ask_and_who_sees_a_conversation(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $sam = $this->sales($company);
        Queue::fake();

        $this->get(route('ask'))->assertRedirect('/');

        // Without C1: a website admin, a member without switches.
        foreach ([$this->member($company, department: 'Website Admin'), $this->member($company)] as $user) {
            $this->actingAs($user)->get(route('ask'))->assertNotFound();
            $this->post(route('ask.store'), ['question' => 'What is the read range?'])->assertNotFound();
            $this->get('/')->assertOk()->assertDontSee(route('ask'), false);
        }

        // Sales (C1): the page, the rail, a new conversation.
        $this->actingAs($sam)->get('/')->assertSee(route('ask'), false);
        $this->get(route('ask'))->assertOk()->assertSee('Your question')->assertSee('None yet. Your first question starts one.')
            ->assertDontSee('Answers from outside the knowledge base');
        $message = $this->ask($sam, 'What is the read range of the MT-100?');
        $chat = AiChat::query()->sole();
        $this->assertSame([$sam->id, 'What is the read range of the MT-100?', 1, 'queued', 'knowledge'],
            [(int) $chat->user_id, $chat->title, $chat->turns, $message->status, $message->kind]);
        Queue::assertPushed(AnswerAsk::class, 1);
        $this->get(route('ask'))->assertSee('What is the read range of the MT-100?')->assertSee('1 question');
        $this->get(route('ask.show', $chat))->assertOk()->assertSee('Brain Bank is answering')->assertSee('http-equiv="refresh"', false)
            ->assertSee('only you see this conversation');
        // Nothing of it in the activity log.
        $this->assertSame(0, ActivityEntry::query()->where('action', 'like', 'ask.%')->count());

        // Another person of the company, even the CEO, and the Super Admin inside the company: not found.
        $ceo = $this->ceo($company);
        foreach ([$this->sales($company, 'Tia Two'), $ceo] as $other) {
            $this->actingAs($other)->get(route('ask.show', $chat))->assertNotFound();
            $this->post(route('ask.follow', $chat), ['question' => 'And the temperature?'])->assertNotFound();
            $this->post(route('ask.delete', $chat))->assertNotFound();
            $this->post(route('ask.retry', $message->id))->assertNotFound();
            $this->post(route('ask.board', $message->id))->assertNotFound();
        }
        $this->actingAs($ceo)->get(route('ask'))->assertOk()->assertDontSee('What is the read range of the MT-100?')->assertSee('Answers from outside the knowledge base');
        $admin = User::factory()->superAdmin()->create();
        $inside = $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id]);
        $inside->get(route('ask'))->assertOk()->assertSee('Ask is for')->assertDontSee('Your question')->assertDontSee('What is the read range');
        $inside->get(route('ask.show', $chat))->assertNotFound();
        $inside->post(route('ask.store'), ['question' => 'What is the read range?'])->assertNotFound();

        // Another company's person.
        $elsewhere = $this->company('Other Co');
        $this->catalog($elsewhere, 'other');
        $this->actingAs($this->sales($elsewhere, 'Olga Other'))->get(route('ask.show', $chat))->assertNotFound();
        $this->assertSame(1, AiChatMessage::query()->count());
    }

    public function test_an_answer_comes_from_checked_knowledge_only_with_its_sources(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $other = $this->company('Other Co');
        $this->catalog($other, 'other', [10 => ['Secret tag', 'MT-100']]);
        $this->model($company);
        $this->fakeModel(fn (string $prompt) => $this->answer($prompt));
        $sam = $this->sales($company);

        $message = $this->ask($sam, 'What is the read range of the MT-100?')->refresh();
        $this->assertSame(['done', true, $family->id], [$message->status, $message->answered, (int) $message->catalog_family_id]);
        $this->assertSame(['The MT-100 reads up to 6 m.', 'It works from -40 to 85 °C.'], array_column($message->sentences, 'text'));
        $this->assertSame(['figure', 'no_source'], array_column($message->removed, 'reason'));
        $this->assertSame(0.01, (float) $message->cost);

        // The model saw this company's checked knowledge only, as an internal task on the person's settings.
        $prompt = $this->prompts[0];
        $this->assertStringContainsString('Read range: 6 m', $prompt);
        $this->assertStringContainsString('Made for steel containers', $prompt);
        $this->assertStringNotContainsString('Secret tag', $prompt);
        $call = AiCall::query()->sole();
        $this->assertSame(['chat_answer', $company->id, $sam->id], [$call->task, (int) $call->tenant_id, (int) $call->user_id]);

        $page = $this->get(route('ask.show', $message->ai_chat_id))->assertOk()->assertDontSee('http-equiv="refresh"', false);
        $page->assertSee('The MT-100 reads up to 6 m.')->assertSee('Sources (2)')->assertSee('Staff only')->assertSee('Public')
            ->assertSee('Left out by the check (2)')->assertSee('From Tags')->assertDontSee('Send it to the open board')
            ->assertDontSee('Get a general answer');

        // A follow-up keeps the family and sends the conversation, which is never a source.
        $this->fakeModel(fn (string $prompt) => ['answered' => true, 'missing' => null, 'sentences' => [
            ['text' => 'Down to -40 °C.', 'sources' => [self::ref($prompt, 'Operating temperature')]],
        ]]);
        $follow = $this->ask($sam, 'And how cold can it get?', chat: $message->chat)->refresh();
        $this->assertSame(['done', true, $family->id, 2], [$follow->status, $follow->answered, (int) $follow->catalog_family_id, $follow->chat->turns]);
        $this->assertStringContainsString('"question": "What is the read range of the MT-100?"', $this->prompts[1]);
        $this->assertStringContainsString('The MT-100 reads up to 6 m.', $this->prompts[1]);
    }

    public function test_the_family_is_told_from_the_question_or_chosen(): void
    {
        $company = $this->company();
        $tags = $this->catalog($company, 'tags');
        $readers = $this->catalog($company, 'readers', [20 => ['Fixed reader FX-9', 'FX-9']]);
        $readers->forceFill(['name' => 'Fixed readers'])->save();
        $this->model($company);
        $this->fakeModel(fn (string $prompt) => $this->answer($prompt));
        $sam = $this->sales($company);

        $chats = fn () => AiChat::query()->where('user_id', $sam->id);
        $all = CatalogFamily::query()->where('tenant_id', $company->id)->get();
        $this->assertSame([$readers->id], Ask::detect($all, 'Does the FX-9 support PoE?')->pluck('id')->all());
        $this->assertSame([$readers->id], Ask::detect($all, 'Which fixed reader is best for a dock door?')->pluck('id')->all());
        $this->assertSame([], Ask::detect($all, 'What do we usually recommend?')->pluck('id')->all());

        // Nothing tells the family: the person is asked to choose; no AI call.
        $vague = $this->ask($sam, 'What read range do we usually get outdoors?')->refresh();
        $this->assertSame(['done', false, true], [$vague->status, $vague->answered, $vague->needs_family]);
        $this->assertSame(0, AiCall::query()->count());
        $this->get(route('ask.show', $vague->ai_chat_id))->assertSee('Which product family is this about?')->assertSee('Ask about this family');

        // Chosen: answered from that family.
        $this->post(route('ask.follow', $vague->ai_chat_id), ['question' => $vague->question, 'family' => $tags->id])->assertRedirect();
        $chosen = AiChatMessage::query()->latest('id')->first();
        $this->assertSame([true, $tags->id, (int) $tags->id], [$chosen->answered, (int) $chosen->catalog_family_id, (int) $chosen->asked_family_id]);
        $this->assertSame(1, $chats()->count());

        // A family of another company, or one without products, cannot be chosen.
        $foreign = $this->catalog($this->company('Other Co'), 'other');
        $this->post(route('ask.store'), ['question' => 'What is the read range?', 'family' => $foreign->id])->assertSessionHasErrors('family');
        $this->assertSame(2, AiChatMessage::query()->count());
    }

    public function test_no_checked_knowledge_means_no_ai_call_and_the_board_loop_closes(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $this->model($company);
        $this->fakeModel(fn () => ['answered' => false, 'missing' => 'Nothing about mounting on curved steel.', 'sentences' => []]);
        $sam = $this->sales($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Tech Support');

        // Words that match no checked knowledge: nothing to send, no call.
        Fact::query()->update(['status' => 'pending']);
        \App\Models\Card::query()->update(['status' => 'open', 'outcome' => null]);
        $empty = $this->ask($sam, 'Can the MT-100 go on a curved pipe?')->refresh();
        $this->assertSame(['done', false], [$empty->status, $empty->answered]);
        $this->assertStringContainsString('Nobody has checked a specification or an answer of Tags', $empty->missing);
        $this->assertSame(0, AiCall::query()->count());
        $this->get(route('ask.show', $empty->ai_chat_id))->assertSee('The knowledge has no answer to this yet.')->assertSee('Send it to the open board')
            ->assertDontSee('Get a general answer');

        // Sent to the board: an AskedQuestion, a gap, a question task in T5, logged with the question.
        $this->post(route('ask.board', $empty->id), ['family' => $family->id])
            ->assertRedirect(route('ask.show', $empty->ai_chat_id).'#m-'.$empty->id)->assertSessionHas('status');
        $asked = AskedQuestion::query()->sole();
        $this->assertSame([$family->id, $sam->id, $empty->id, $asked->id], [(int) $asked->catalog_family_id, (int) $asked->asked_by, (int) $asked->ai_chat_message_id, (int) $empty->refresh()->asked_question_id]);
        $gap = Gap::query()->where('kind', 'asked')->sole();
        $this->assertSame(['open', $asked->id, 'Can the MT-100 go on a curved pipe?'], [$gap->status, (int) $gap->asked_question_id, $gap->detail]);
        $task = Task::query()->where('gap_id', $gap->id)->sole();
        $this->assertSame(['question', 'open', 'board', 'T5'], [$task->kind, $task->state, $task->owner_type, $task->topic]);
        $this->assertSame('Can the MT-100 go on a curved pipe?', ActivityEntry::query()->where('action', 'task.opened')->sole()->after['question']);
        $this->assertSame(['family' => 'Tags', 'question' => 'Can the MT-100 go on a curved pipe?'], ActivityEntry::query()->where('action', 'ask.sent_to_board')->sole()->after);
        $this->post(route('ask.board', $empty->id), ['family' => $family->id])->assertSessionHasErrors('board');
        $this->get(route('ask.show', $empty->ai_chat_id))->assertSee('On the open board')->assertSee('Take it back');
        $this->get(route('ask'))->assertSee('Your questions on the open board')->assertSee('Can the MT-100 go on a curved pipe?');

        // A colleague who adds knowledge (Tech Support holds T5) sees it on the board, claims it and answers it in their words.
        $this->actingAs($ena)->get(route('board'))->assertOk()->assertSee('Can the MT-100 go on a curved pipe?');
        $this->post(route('tasks.claim', $task))->assertRedirect();
        $this->get(route('tasks.show', $task))->assertOk()->assertSee('Asked in Ask by Sam Sales')
            ->assertSee(route('review.add', ['family' => $family->id, 'asked' => $asked->id]), false);
        $this->get(route('review.add', ['family' => $family->id, 'asked' => $asked->id]))->assertOk()->assertSee('A colleague asked this in Ask')
            ->assertSee('Can the MT-100 go on a curved pipe?')->assertDontSee('Which question does it answer');
        Queue::fake();
        $this->post(route('review.add.store', $family), ['text' => 'It mounts on curved steel pipes with the flexible spacer.', 'asked' => $asked->id])->assertRedirect();
        $addition = Addition::query()->sole();
        $this->assertSame([$asked->id, null], [(int) $addition->asked_question_id, $addition->question]);
        $this->assertStringContainsString('"answers":"Can the MT-100 go on a curved pipe?"', json_encode(ActivityEntry::query()->where('action', 'knowledge.text_added')->sole()->after, JSON_UNESCAPED_UNICODE));

        // Its statement found true: the gap closes, the task is done and credited to Ena, Sam hears it and can ask again.
        $card = $this->draftCard($family, 'T5', 'It mounts on curved steel pipes with the flexible spacer.', ['kind' => 'added', 'addition_id' => $addition->id, 'added_by' => $ena->id]);
        Gaps::family($family);
        $this->assertSame('open', $gap->refresh()->status);
        // Found true in the review app by a reviewer of T5 (Tia): the decision closes the gap at once.
        $tia = $this->sales($company, 'Tia Two');
        \App\Models\Card::query()->whereKeyNot($card->id)->update(['status' => 'done']);
        $session = \App\Models\ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $tia->id, 'started_at' => now(), 'last_at' => now()]);
        $this->actingAs($tia)->get(route('review.session', $session))->assertOk()->assertSee('It mounts on curved steel pipes');
        $this->post(route('review.decide', [$session, $card]), ['action' => 'approve'])->assertRedirect();
        $this->assertSame(['done', 'approved'], [$card->refresh()->status, $card->outcome]);
        $this->assertSame('closed', $gap->refresh()->status);
        $this->assertSame(['done', 'gap_closed', $ena->id], [$task->refresh()->state, $task->end_reason, (int) $task->done_by]);
        $this->assertSame(15, (int) PointsLine::query()->where('user_id', $ena->id)->where('rule', 'answered')->sum('points'));
        $notice = Notice::query()->where('user_id', $sam->id)->where('type', 'asked')->sole();
        $this->assertSame(['A question you sent to the open board is answered', '/ask/'.$empty->ai_chat_id], [$notice->title, $notice->link]);
        $this->actingAs($sam)->get(route('ask.show', $empty->ai_chat_id))->assertSee('Answered on the board')->assertSee('Ask again')
            ->assertDontSee('Take it back');
        $this->post(route('ask.withdraw', $asked))->assertSessionHas('status', 'This question no longer waits on the open board.');
        $this->assertNull(AskedQuestion::query()->sole()->withdrawn_at);
    }

    public function test_a_question_taken_back_ends_its_task_with_no_credit(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $this->model($company);
        $this->fakeModel(fn () => ['answered' => false, 'missing' => 'Nothing about pipes.', 'sentences' => []]);
        $sam = $this->sales($company);
        $message = $this->ask($sam, 'Can the MT-100 go on a curved pipe?')->refresh();
        $this->assertFalse($message->answered);
        $this->post(route('ask.board', $message->id))->assertRedirect(); // the family of the answer
        $asked = AskedQuestion::query()->sole();
        $this->assertSame($family->id, (int) $asked->catalog_family_id);
        $task = Task::query()->where('kind', 'question')->sole();

        $this->actingAs($this->sales($company, 'Tia Two'))->post(route('ask.withdraw', $asked))->assertNotFound();
        $this->actingAs($sam)->post(route('ask.withdraw', $asked))->assertSessionHas('status', 'Taken back from the open board.');
        $this->assertNotNull($asked->refresh()->withdrawn_at);
        $this->assertSame(['cancelled', 'withdrawn', null], [$task->refresh()->state, $task->end_reason, $task->done_by]);
        $this->assertSame(0, PointsLine::query()->count());
        $this->assertSame(0, Notice::query()->where('type', 'asked')->count());
        $this->assertSame(['family' => 'Tags', 'question' => 'Can the MT-100 go on a curved pipe?'], ActivityEntry::query()->where('action', 'ask.withdrawn')->sole()->after);
        $this->get(route('ask.show', $message->ai_chat_id))->assertSee('Taken back from the board');

        // Deleting the conversation keeps the board's record.
        $this->post(route('ask.delete', $message->ai_chat_id))->assertRedirect(route('ask'));
        $this->assertSame([0, 0], [AiChat::query()->count(), AiChatMessage::query()->count()]);
        $this->assertNull($asked->refresh()->ai_chat_message_id);
        $this->get(route('ask'))->assertSee('Can the MT-100 go on a curved pipe?')->assertSee('Taken back');
    }

    public function test_general_answers_only_when_the_company_allows_them_and_without_the_knowledge(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $this->model($company);
        $this->fakeModel(fn () => ['answered' => false, 'missing' => 'Nothing about this.', 'sentences' => []]);
        $sam = $this->sales($company);
        $message = $this->ask($sam, 'What is the difference between UHF and HF for MT-100 tags?')->refresh();
        $this->assertFalse($message->answered);

        // Off by default: no button, refused.
        $this->get(route('ask.show', $message->ai_chat_id))->assertDontSee('Get a general answer');
        $this->post(route('ask.general', $message->id))->assertSessionHasErrors('general');
        $this->put(route('ask.setting'), ['general' => 'on'])->assertNotFound();

        // A CEO switches it on (logged).
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->put(route('ask.setting'), ['general' => 'on'])->assertRedirect(route('ask'));
        $this->assertTrue(Ask::generalAllowed($company));
        $this->assertSame(['general_answers' => 'On'], ActivityEntry::query()->where('action', 'ask.general_changed')->sole()->after);
        $this->put(route('ask.setting'), ['general' => 'maybe'])->assertSessionHasErrors('general');

        // The person asks for one: the question and earlier questions only, never the knowledge.
        $this->fakeModel(fn () => ['paragraphs' => ['UHF reads farther; HF reads closer and suits phones.', 'Check the specifications of the tag you choose.']]);
        $this->actingAs($sam)->get(route('ask.show', $message->ai_chat_id))->assertSee('Get a general answer');
        $this->post(route('ask.general', $message->id))->assertRedirect();
        $general = AiChatMessage::query()->where('kind', 'general')->sole();
        $this->assertSame(['done', true], [$general->status, $general->answered]);
        $prompt = end($this->prompts);
        $this->assertStringContainsString('What is the difference between UHF and HF', $prompt);
        $this->assertStringNotContainsString('Read range', $prompt);
        $this->assertStringNotContainsString('steel containers', $prompt);
        $this->assertSame('chat_general', AiCall::query()->latest('id')->first()->task);
        $this->get(route('ask.show', $message->ai_chat_id))->assertSee('Not from the knowledge base')->assertSee('UHF reads farther')
            ->assertSee('not checked by your colleagues');
        $this->post(route('ask.general', $message->id))->assertSessionHasErrors('general');

        // Switched off while one waits: it is not answered.
        Queue::fake();
        $this->post(route('ask.follow', $message->ai_chat_id), ['question' => 'And what about NFC for MT-100 tags?']);
        $next = AiChatMessage::query()->where('kind', 'knowledge')->latest('id')->first();
        $next->forceFill(['status' => 'done', 'answered' => false, 'sentences' => []])->save();
        $this->post(route('ask.general', $next->id))->assertRedirect();
        Setting::put('ask.general.'.$company->id, false);
        Ask::work($company->id);
        $this->assertSame(['failed', 'Answers from outside the knowledge base were switched off for this company.'],
            [AiChatMessage::query()->latest('id')->first()->status, AiChatMessage::query()->latest('id')->first()->error]);
    }

    public function test_waiting_for_ai_retries_limits_and_lost_jobs(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $this->model($company, consent: false);
        $sam = $this->sales($company);

        // No consent for internal knowledge: it waits for AI, with no call sent.
        $message = $this->ask($sam, 'What is the read range of the MT-100?')->refresh();
        $this->assertSame('waiting', $message->status);
        Http::assertNothingSent();
        $this->get(route('ask.show', $message->ai_chat_id))->assertSee('It waits for AI')->assertSee('Try again');

        AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => AiProvider::query()->value('id')]);
        $this->fakeModel(fn (string $prompt) => $this->answer($prompt));
        $this->post(route('ask.retry', $message->id))->assertSessionHas('status', 'It is being answered again.');
        $this->assertSame(['done', true], [$message->refresh()->status, $message->answered]);
        $this->post(route('ask.retry', $message->id))->assertSessionHas('status', 'This answer is not waiting to be tried again.');

        // Validation and limits.
        $this->post(route('ask.store'), ['question' => ''])->assertSessionHasErrors('question');
        $this->post(route('ask.store'), ['question' => str_repeat('a', Ask::QUESTION_MAX + 1)])->assertSessionHasErrors('question');
        Queue::fake();
        $this->ask($sam, 'Question one about the MT-100?');
        $this->ask($sam, 'Question two about the MT-100?');
        $this->post(route('ask.store'), ['question' => 'Question three about the MT-100?'])->assertSessionHasErrors('question');
        $this->assertSame(3, AiChatMessage::query()->count());

        // A job that was lost is picked up within a minute.
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => $e->description === 'ask-resume');
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        Queue::assertPushed(AnswerAsk::class, 1); // one waiting job per company
        $event->run(app());
        Queue::assertPushed(AnswerAsk::class, 1);
        $this->travel(61)->seconds();
        $event->run(app());
        Queue::assertPushed(AnswerAsk::class, 2);

        // Someone who lost C1 meanwhile: not answered.
        $this->membershipOf($sam, $company)->update(['permissions' => ['R1']]);
        Ask::work($company->id);
        $this->assertSame('You can no longer use Ask in this company.', AiChatMessage::query()->where('status', 'failed')->first()->error);
        $this->actingAs(User::query()->find($sam->id))->get(route('ask'))->assertNotFound();
    }

    public function test_pages_stay_in_a_fixed_number_of_queries(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $sam = $this->sales($company);
        Queue::fake();
        $first = $this->ask($sam, 'What is the read range of the MT-100?');
        $count = function (string $url) {
            $this->get($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $done = ['status' => 'done', 'answered' => false, 'sentences' => [], 'removed' => [], 'sources' => []];
        $first->forceFill($done)->save();
        $more = function (int $i) use ($company, $sam, $first, $done) {
            $m = AiChatMessage::query()->create(['tenant_id' => $company->id, 'ai_chat_id' => $first->ai_chat_id, 'user_id' => $sam->id,
                'question' => "Question {$i}?"] + $done);
            $asked = AskedQuestion::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => CatalogFamily::query()->value('id'),
                'question' => "Question {$i}?", 'asked_by' => $sam->id, 'ai_chat_message_id' => $m->id]);
            $m->forceFill(['asked_question_id' => $asked->id])->save();
            AiChat::query()->create(['tenant_id' => $company->id, 'user_id' => $sam->id, 'title' => "Chat {$i}", 'last_at' => now()]);
        };
        $more(1);
        $few = [$count(route('ask')), $count(route('ask.show', $first->ai_chat_id))];
        foreach (range(2, 9) as $i) {
            $more($i);
        }
        $this->assertSame($few, [$count(route('ask')), $count(route('ask.show', $first->ai_chat_id))]);
    }
}
