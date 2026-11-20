<?php

namespace Tests\Feature;

use App\Chat\Messages;
use App\Http\Middleware\SecurityHeaders;
use App\Models\ActivityEntry;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Notice;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Messages (S13, system plan 14.3 and B12; docs/MESSAGES.md): off until a CEO
 * or the Super Admin switches it on; the room for CEOs, C2 and the Super
 * Admin; private messages for the two people only (CEOs and C3); unread
 * counts; what an open screen is sent every few seconds, within the 15
 * seconds of the plan; mentions and the bell without message text; removing;
 * the one script and its policy; tenant isolation, limits and constant
 * queries.
 */
class MessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** A company with Messages on. */
    protected function chatCompany(string $name = 'Acme Sensors'): Tenant
    {
        $company = $this->company($name);
        Messages::switch(User::factory()->create(['is_super_admin' => true]), $company, true);

        return $company;
    }

    /** A member with the room (C2) and private messages (C3), or the switches given. */
    protected function chatter(Tenant $company, string $name, array $switches = ['C2', 'C3']): User
    {
        return $this->member($company, ['name' => $name], permissions: $switches);
    }

    protected function say(User $user, ChatConversation $conversation, string $body)
    {
        return $this->actingAs($user)->post(route('messages.store', $conversation->id), ['body' => $body]);
    }

    /** The check of an open screen, as the page's own script sends it. */
    protected function news(User $user, ChatConversation $conversation, int $after, array $more = [])
    {
        return $this->actingAs($user)->getJson(route('messages.news', array_merge([$conversation->id, 'after' => $after], $more)), ['X-Requested-With' => 'XMLHttpRequest']);
    }

    public function test_messages_are_off_until_a_ceo_or_the_super_admin_switches_them_on_and_the_switch_is_logged(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $sam = $this->chatter($company, 'Sam Lee');
        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);

        // Off: people with the permissions see nothing, not even the menu item; the CEO sees the switch only.
        $this->actingAs($sam)->get('/')->assertOk()->assertDontSee(route('messages'), false);
        $this->actingAs($sam)->get(route('profile'))->assertOk()->assertDontSee('Someone mentions me in the room')->assertDontSee('A private message, when');
        foreach ([route('messages'), route('messages.room')] as $url) {
            $this->actingAs($sam)->get($url)->assertNotFound();
        }
        $this->actingAs($sam)->post(route('messages.start'), ['person' => $ceo->id])->assertNotFound();
        $this->actingAs($sam)->post(route('messages.setting'), ['messages' => 'on'])->assertNotFound();
        $this->actingAs($ceo)->get(route('messages'))->assertOk()->assertSee('Messages are off for Acme Sensors')
            ->assertDontSee(route('messages.room'), false)->assertDontSee('Write to a colleague');
        $this->actingAs($ceo)->get(route('messages.room'))->assertNotFound();
        $this->assertSame(0, ChatConversation::query()->count());

        // A wrong value changes nothing.
        $this->actingAs($ceo)->post(route('messages.setting'), ['messages' => 'maybe'])->assertSessionHasErrors('messages');
        $this->assertFalse(Messages::on($company));

        $this->actingAs($ceo)->post(route('messages.setting'), ['messages' => 'on'])->assertRedirect(route('messages'))
            ->assertSessionHas('status', 'Messages are on for Acme Sensors.');
        $this->actingAs($ceo)->post(route('messages.setting'), ['messages' => 'on'])->assertSessionHas('status', 'Nothing changed.');
        $this->assertTrue(Messages::on($company));
        $entry = ActivityEntry::query()->where('action', 'chat.switched')->sole();
        $this->assertSame([$ceo->id, $company->id, ['messages' => 'Off'], ['messages' => 'On']], [(int) $entry->user_id, (int) $entry->tenant_id, $entry->before, $entry->after]);

        // On: the menu item, the room and private messages; the CEO sees who has what.
        $this->actingAs($sam)->get('/')->assertOk()->assertSee(route('messages'), false);
        $this->actingAs($sam)->get(route('messages'))->assertOk()->assertSee('The room of Acme Sensors')->assertSee('Write to a colleague')
            ->assertDontSee('Messages for Acme Sensors');
        $this->actingAs($ceo)->get(route('messages'))->assertOk()->assertSee('2 people are in the room')->assertSee('2 people have private messages');
        // Their two kinds of notification can be switched off on My profile, by the people who have them.
        $this->actingAs($sam)->get(route('profile'))->assertOk()->assertSee('Someone mentions me in the room')->assertSee('A private message, when I had read all the earlier ones');
        $this->actingAs($this->chatter($company, 'Rob Room', ['C2']))->get(route('profile'))->assertOk()->assertSee('Someone mentions me in the room')->assertDontSee('A private message, when');

        // The Super Admin, inside the company: the room and the switch, no private messages.
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('messages'))->assertOk()
            ->assertSee('The room of Acme Sensors')->assertSee('The Super Admin has none and cannot open anyone')->assertDontSee('Write to a colleague');
        // On the platform (no company) there is no Messages.
        $this->flushSession();
        $this->actingAs($admin)->get(route('messages'))->assertNotFound();

        // Another company's switch is its own.
        $other = $this->company('Other Co');
        $this->assertFalse(Messages::on($other));
        $this->actingAs($this->chatter($other, 'Olga Other'))->get(route('messages'))->assertNotFound();

        // Off again: hidden, the messages kept.
        $room = Messages::room($company);
        $this->say($sam, $room, 'Kept while off.')->assertRedirect();
        $this->actingAs($ceo)->post(route('messages.setting'), ['messages' => 'off'])
            ->assertSessionHas('status', 'Messages are off for Acme Sensors. The messages are kept.');
        $this->actingAs($sam)->get(route('messages.room'))->assertNotFound();
        $this->say($sam, $room, 'Not sent.')->assertNotFound();
        $this->news($sam, $room, 0)->assertNotFound();
        $this->assertSame(1, ChatMessage::query()->count());
        $this->actingAs($ceo)->post(route('messages.setting'), ['messages' => 'on']);
        $this->actingAs($sam)->get(route('messages.room'))->assertOk()->assertSee('Kept while off.');
        $this->assertSame(3, ActivityEntry::query()->where('action', 'chat.switched')->count());
    }

    public function test_the_room_is_for_ceos_people_with_c2_and_the_super_admin_and_text_is_shown_safely(): void
    {
        $company = $this->chatCompany();
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $sam = $this->chatter($company, 'Sam Lee', ['C2']);
        $dee = $this->chatter($company, 'Dee Direct', ['C3']);
        $web = $this->member($company, ['name' => 'Wes Web'], department: 'Website Admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        $room = Messages::room($company);
        $this->assertSame($room->id, Messages::room($company)->id);

        $this->actingAs($sam)->get(route('messages.room'))->assertOk()->assertSee('No messages yet. Write the first one.')
            ->assertSee('2 people of the company are in the room')->assertSee('Do not write system designs');
        $own = rtrim(config('app.url'), '/').'/knowledge/facts/12';
        $this->say($sam, $room, "Is this right?\n<script>alert(1)</script> See {$own}. Not https://evil.example/x")
            ->assertRedirect(route('messages.room').'#m-'.ChatMessage::query()->max('id'));
        $this->say($ceo, $room, 'Yes, it is.')->assertRedirect();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->post(route('messages.store', $room->id), ['body' => 'From the platform.'])->assertRedirect();

        $page = $this->actingAs($sam)->get(route('messages.room'))->assertOk();
        $page->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('<a href="'.$own.'">'.$own.'</a>.', false)->assertDontSee('href="https://evil.example', false)->assertSee('https://evil.example/x')
            ->assertSeeInOrder(['You', 'Is this right?', 'Cleo Ceo', 'Yes, it is.', 'Super Admin', 'From the platform.']);
        // A private conversation opened by its number is not the room, and the room's number leads to the room.
        $this->actingAs($sam)->get(route('messages.show', $room->id))->assertRedirect(route('messages.room'));

        // Not in the room: private messages only, no permission, another company, a paused member.
        foreach ([$dee, $web] as $user) {
            $this->actingAs($user)->get(route('messages.room'))->assertNotFound();
            $this->say($user, $room, 'Let me in.')->assertNotFound();
            $this->news($user, $room, 0)->assertNotFound();
        }
        $this->actingAs($dee)->get(route('messages'))->assertOk()->assertDontSee('The room of Acme Sensors');
        $this->actingAs($web)->get(route('messages'))->assertNotFound();
        $other = $this->chatCompany('Other Co');
        $olga = $this->chatter($other, 'Olga Other');
        $this->actingAs($olga)->get(route('messages.show', $room->id))->assertNotFound();
        $this->say($olga, $room, 'From outside.')->assertNotFound();
        $this->news($olga, $room, 0)->assertNotFound();
        $this->actingAs($olga)->get(route('messages.room'))->assertOk()->assertDontSee('Is this right?')->assertSee('No messages yet');
        $this->membershipOf($sam, $company)->update(['status' => 'paused']);
        $this->actingAs($sam->fresh())->get(route('messages.room'))->assertStatus(403);
        $this->assertSame(3, ChatMessage::query()->count());
        $this->assertSame(0, ActivityEntry::query()->where('action', 'like', 'chat.message%')->count());
    }

    public function test_a_mention_in_the_room_rings_the_bell_once_without_the_text_and_never_for_the_writer(): void
    {
        $company = $this->chatCompany();
        $samLee = $this->chatter($company, 'Sam Lee');
        $sam = $this->chatter($company, 'Sam');
        $ena = $this->chatter($company, 'Ena Engineer');
        $dee = $this->chatter($company, 'Dee Direct', ['C3']);
        $room = Messages::room($company);

        $this->say($ena, $room, 'Secret torque figure for @sam lee and @Ena Engineer, not @Dee Direct.')->assertRedirect();
        $message = ChatMessage::query()->sole();
        $this->assertSame([$samLee->id], DB::table('chat_mentions')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $notice = Notice::query()->sole();
        $this->assertSame([$samLee->id, 'chat_mention', 'Ena Engineer mentioned you in the room', 'In Acme Sensors', '/messages/room#m-'.$message->id],
            [(int) $notice->user_id, $notice->type, $notice->title, $notice->body, $notice->link]);
        $this->assertStringNotContainsString('torque', $notice->title.$notice->body);
        $this->actingAs($samLee)->get(route('notices.open', $notice))->assertRedirect('/messages/room#m-'.$message->id);
        $this->assertSame('waiting', $notice->refresh()->mail);

        // A double press writes one message and one notice.
        $this->say($ena, $room, 'Secret torque figure for @sam lee and @Ena Engineer, not @Dee Direct.')->assertRedirect(route('messages.room').'#m-'.$message->id);
        $this->assertSame([1, 1], [ChatMessage::query()->count(), Notice::query()->count()]);

        // Switched off by the person: no notice. More than the limit: refused, nothing written.
        $samLee->forceFill(['notify_off' => ['chat_mention']])->save();
        $this->say($ena, $room, 'Again @Sam Lee and @Sam.')->assertRedirect();
        $again = Notice::query()->where('id', '>', $notice->id)->sole();
        $this->assertSame([$sam->id, null, 'waiting'], [(int) $again->user_id, $again->read_at, $again->mail]);
        // Sam has the room on his screen: the notice is read and no email follows. Other notices of his stay.
        $other = Notice::query()->forceCreate(['user_id' => $sam->id, 'tenant_id' => $company->id, 'type' => 'badge', 'key' => 'other:1',
            'title' => 'You earned a badge', 'link' => '/points', 'mail' => 'waiting', 'created_at' => now()]);
        $this->actingAs($sam)->get(route('messages.room'))->assertOk();
        $this->assertSame(['none', true], [$again->refresh()->mail, $again->read_at !== null]);
        $this->assertSame(['waiting', null], [$other->refresh()->mail, $other->read_at]);
        $names = [];
        for ($i = 0; $i <= Messages::MENTIONS_MAX; $i++) {
            $names[] = '@'.$this->chatter($company, 'Person Number'.chr(65 + $i))->name;
        }
        $this->say($ena, $room, implode(' ', $names))->assertSessionHasErrors(['body' => 'A message can tell at most 10 people.']);
        $this->assertSame(2, ChatMessage::query()->count());
        $this->assertSame(0, ActivityEntry::query()->where('action', 'like', 'chat.message%')->count());
    }

    public function test_private_messages_are_read_by_the_two_people_only_and_ring_once_until_read(): void
    {
        $company = $this->chatCompany();
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $sam = $this->chatter($company, 'Sam Lee', ['C3']);
        $ena = $this->chatter($company, 'Ena Engineer', ['C3']);
        $roomOnly = $this->chatter($company, 'Rob Room', ['C2']);
        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);

        // Only colleagues who have private messages, never oneself.
        $this->actingAs($sam)->get(route('messages'))->assertOk()->assertSee('Ena Engineer')->assertSee('Cleo Ceo')->assertDontSee('Rob Room')
            ->assertSee('None yet. Choose a colleague below to start one.');
        foreach ([$roomOnly->id, $sam->id, $admin->id, 999999] as $person) {
            $this->actingAs($sam)->post(route('messages.start'), ['person' => $person])->assertSessionHasErrors('person');
        }
        $this->actingAs($sam)->post(route('messages.start'), [])->assertSessionHasErrors(['person' => 'Choose a colleague.']);
        $this->actingAs($roomOnly)->post(route('messages.start'), ['person' => $sam->id])->assertNotFound();
        $this->assertSame(0, ChatConversation::query()->count());

        // One conversation per pair, whoever starts it.
        $this->actingAs($sam)->post(route('messages.start'), ['person' => $ena->id])->assertRedirect();
        $conversation = ChatConversation::query()->where('kind', 'direct')->sole();
        $this->actingAs($ena)->post(route('messages.start'), ['person' => $sam->id])->assertRedirect(route('messages.show', $conversation->id));
        $this->assertSame(1, ChatConversation::query()->count());
        $this->assertSame(2, DB::table('chat_members')->where('conversation_id', $conversation->id)->count());
        // Empty conversations are not listed.
        $this->actingAs($ena)->get(route('messages'))->assertOk()->assertSee('None yet.');

        $this->actingAs($sam)->get(route('messages.show', $conversation->id))->assertOk()->assertSee('Only you and Ena Engineer read this conversation.');
        $this->say($sam, $conversation, 'The price list is wrong.')->assertRedirect();
        $first = (int) ChatMessage::query()->max('id');
        $this->say($sam, $conversation, 'Line 4.')->assertRedirect(route('messages.show', $conversation->id).'#m-'.($first + 1));
        // The first message rings, the second does not: Ena has unread ones already.
        $notice = Notice::query()->sole();
        $this->assertSame([$ena->id, 'chat_direct', 'Sam Lee sent you a private message', 'In Acme Sensors', '/messages/'.$conversation->id.'#m-'.$first],
            [(int) $notice->user_id, $notice->type, $notice->title, $notice->body, $notice->link]);
        $this->actingAs($ena)->get(route('messages'))->assertOk()->assertSeeInOrder(['Sam Lee', '2 unread']);
        $this->actingAs($ena)->get(route('messages.show', $conversation->id))->assertOk()->assertSeeInOrder(['The price list is wrong.', 'Line 4.']);
        $this->actingAs($ena)->get(route('messages'))->assertOk()->assertDontSee('chip-brass');
        $this->assertNotNull($notice->refresh()->read_at);
        // Read: the next one rings again. A mention in a private message tells nobody else.
        $this->say($sam, $conversation, 'And line 5, ask @Cleo Ceo.')->assertRedirect();
        $this->assertSame(2, Notice::query()->where('user_id', $ena->id)->count());
        // The address of the check opened as a link (not by the page's script) marks nothing as read.
        $this->actingAs($ena)->getJson(route('messages.news', [$conversation->id, 'after' => $first + 1]))->assertOk()->assertJson(['count' => 1]);
        $this->assertSame([1, 1], [Messages::unread($ena, $company), Notice::query()->where('user_id', $ena->id)->whereNull('read_at')->count()]);
        // The page's script: read, the bell quiet, and no email for what was read on screen.
        $this->news($ena, $conversation, $first + 1)->assertOk()->assertJson(['count' => 1]);
        $this->assertSame([0, 0, 'none'], [Messages::unread($ena, $company), Notice::query()->where('user_id', $ena->id)->whereNull('read_at')->count(),
            Notice::query()->where('user_id', $ena->id)->orderByDesc('id')->value('mail')]);
        $this->assertSame(0, Notice::query()->where('user_id', $ceo->id)->count());
        $this->assertSame(0, DB::table('chat_mentions')->count());

        // Nobody else opens it: a CEO, the Super Admin, a colleague, another company.
        $other = $this->chatCompany('Other Co');
        foreach ([[$ceo, []], [$admin, [Workspace::SESSION_KEY => $company->id]], [$roomOnly, []], [$this->chatter($other, 'Olga Other'), []]] as [$user, $session]) {
            $this->actingAs($user)->withSession($session)->get(route('messages.show', $conversation->id))->assertNotFound();
            $this->actingAs($user)->withSession($session)->post(route('messages.store', $conversation->id), ['body' => 'Let me in.'])->assertNotFound();
            $this->actingAs($user)->withSession($session)->getJson(route('messages.news', [$conversation->id, 'after' => 0]))->assertNotFound();
            $this->actingAs($user)->withSession($session)->post(route('messages.remove', [$conversation->id, $first]))->assertNotFound();
        }
        $this->flushSession();
        $this->actingAs($ceo)->get(route('messages'))->assertOk()->assertDontSee('The price list');
        $this->assertSame(0, ActivityEntry::query()->where('action', 'like', 'chat.message%')->count());

        // Ena loses private messages: Sam still reads, nothing more is sent, and Ena no longer opens it.
        $this->membershipOf($ena, $company)->update(['permissions' => ['C2']]);
        $this->actingAs($sam)->get(route('messages.show', $conversation->id))->assertOk()->assertSee('The price list is wrong.')
            ->assertSee('no longer has private messages')->assertDontSee('name="body"', false);
        $this->say($sam, $conversation, 'Still there?')->assertSessionHasErrors('body');
        $this->actingAs($ena->fresh())->get(route('messages.show', $conversation->id))->assertNotFound();
        $this->assertSame(0, Messages::unread($ena->fresh(), $company));
        $this->assertSame(3, ChatMessage::query()->count());
    }

    public function test_unread_counts_show_in_the_menu_and_an_open_screen_gets_new_messages_within_fifteen_seconds(): void
    {
        $company = $this->chatCompany();
        $sam = $this->chatter($company, 'Sam Lee');
        $ena = $this->chatter($company, 'Ena Engineer');
        $room = Messages::room($company);
        $direct = Messages::direct($company, $sam, $ena->id);
        $this->assertLessThanOrEqual(15, Messages::POLL_SECONDS);

        // Nothing yet: the count is there for the script, hidden.
        $this->actingAs($ena)->get('/')->assertOk()->assertSee('data-messages-unread hidden', false);
        $this->say($sam, $room, 'Room one.');
        $this->say($sam, $room, 'Room two.');
        $two = (int) ChatMessage::query()->max('id');
        $this->say($sam, $direct, 'Private one.');
        // Never one's own messages.
        $this->assertSame([0, 3], [Messages::unread($sam, $company), Messages::unread($ena, $company)]);
        $this->actingAs($ena)->get('/')->assertOk()->assertSee('<span aria-hidden="true" data-count>3</span>', false)->assertSee(', <span data-count>3</span> unread', false)
            // Phones: Messages has a place in Ena's tab bar, so the count is on its tab, not on the account picture.
            ->assertSee('class="tab-count" data-messages-unread>', false)->assertDontSee('class="menu-count"', false);
        // Tess reviews and asks too: her tab bar is full, Messages is in the account menu, and the count shows on her picture.
        $tess = $this->member($company, ['name' => 'Tess Support'], department: 'Tech Support');
        $this->membershipOf($tess, $company)->update(['permissions' => [...$this->membershipOf($tess, $company)->permissions, 'C2']]);
        $this->actingAs($tess->fresh())->get('/')->assertOk()->assertDontSee('class="tab-count"', false)
            ->assertSee('class="menu-count" data-messages-unread><span aria-hidden="true" data-count>2</span><span class="visually-hidden">, <span data-count>2</span> unread messages</span>', false);
        $this->actingAs($ena)->get(route('messages'))->assertOk()->assertSeeInOrder(['The room of Acme Sensors', '2 unread', 'Sam Lee', '1 unread']);

        // Ena opens the room: it is read, the private one still counts, and the page tells the script where to ask.
        $page = $this->actingAs($ena)->get(route('messages.room'))->assertOk();
        $page->assertSee('data-news="'.route('messages.news', $room->id).'"', false)->assertSee('data-after="'.$two.'"', false)
            ->assertSee('data-seconds="'.Messages::POLL_SECONDS.'"', false)->assertSee('data-unread="1"', false)->assertSee('js/messages.js', false)
            ->assertSee('Check for new messages');
        $this->assertSame(1, Messages::unread($ena, $company));

        // The open screen asks: nothing new is an empty answer.
        $this->news($ena, $room, $two, ['unread' => 1])->assertNoContent();
        // A message arrives: the next check brings it, marks it read, and says what else is unread.
        $this->say($sam, $room, 'Room <b>three</b>.');
        $three = (int) ChatMessage::query()->max('id');
        $this->say($sam, $direct, 'Private two.');
        $answer = $this->news($ena, $room, $two, ['unread' => 1])->assertOk()->assertJson(['last' => $three, 'count' => 1, 'from' => ['Sam Lee'], 'more' => false, 'removed' => [], 'unread' => 2, 'unreadLabel' => '2']);
        $this->assertStringContainsString('id="m-'.$three.'"', $answer->json('html'));
        $this->assertStringContainsString('Room &lt;b&gt;three&lt;/b&gt;.', $answer->json('html'));
        $this->assertStringNotContainsString('Private two.', $answer->json('html'));
        $this->assertSame('no-store, private', $answer->headers->get('Cache-Control'));
        $this->assertSame(2, Messages::unread($ena, $company));
        $this->news($ena, $room, $three, ['unread' => 2])->assertNoContent();
        // Only the unread count changed (a private message): the answer carries it.
        $this->say($sam, $direct, 'Private three.');
        $this->news($ena, $room, $three, ['unread' => 2])->assertOk()->assertJson(['count' => 0, 'html' => '', 'unread' => 3]);

        // Sam's own screen gets Ena's answer, never his own messages twice.
        $this->say($ena, $room, 'Got it.');
        $this->news($sam, $room, $three)->assertOk()->assertJson(['last' => (int) ChatMessage::query()->max('id'), 'count' => 1, 'from' => ['Ena Engineer'], 'unread' => 0]);

        // A screen far behind is told to load the page again, and nothing is marked read for it.
        $rob = $this->chatter($company, 'Rob Room', ['C2']);
        ChatMessage::query()->insert(array_map(fn (int $i) => ['tenant_id' => $company->id, 'conversation_id' => $room->id, 'user_id' => $sam->id,
            'body' => 'Bulk '.$i, 'created_at' => now(), 'updated_at' => now()], range(1, Messages::NEWS_MAX + 1)));
        $room->forceFill(['last_message_id' => ChatMessage::query()->max('id')])->save();
        $this->news($rob, $room, 0)->assertOk()->assertJson(['more' => true, 'html' => '', 'count' => Messages::NEWS_MAX]);
        $this->assertSame(min(Messages::COUNT_MAX + 1, Messages::NEWS_MAX + 5), Messages::unread($rob, $company));
        $this->actingAs($rob)->get('/')->assertOk()->assertSee('data-messages-unread', false);
        // Odd input is treated as "from the start", a time from the future as now, and a number too long to be an id is "not found".
        $this->news($rob, $room, 0, ['after' => 'x', 'since' => '-1'])->assertOk()->assertJson(['more' => true]);
        $this->news($rob, $room, 0, ['after' => str_repeat('9', 30), 'since' => str_repeat('9', 30)])->assertOk()->assertJson(['more' => true]);
        $this->news($rob, $room, (int) ChatMessage::query()->max('id'), ['since' => str_repeat('9', 18), 'unread' => ['x']])->assertOk()->assertJson(['count' => 0, 'removed' => []]);
        $long = str_repeat('9', 20);
        $this->actingAs($rob)->get('/messages/'.$long)->assertNotFound();
        $this->actingAs($rob)->getJson('/messages/'.$long.'/news')->assertNotFound();
        // (A form sent to an address that is no screen is answered "not allowed", as everywhere in the app.)
        $this->actingAs($rob)->post('/messages/'.$long, ['body' => 'x'])->assertStatus(405);
        $this->actingAs($rob)->post('/messages/'.$room->id.'/remove/'.$long)->assertStatus(405);
        $this->actingAs($rob)->get(route('messages.room', ['before' => $long]))->assertOk();
    }

    public function test_messages_are_removed_by_their_author_and_in_the_room_by_a_ceo_and_open_screens_hear_of_it(): void
    {
        $company = $this->chatCompany();
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $sam = $this->chatter($company, 'Sam Lee');
        $ena = $this->chatter($company, 'Ena Engineer');
        $room = Messages::room($company);
        $direct = Messages::direct($company, $sam, $ena->id);
        $this->say($sam, $room, 'First thought, @Ena Engineer.');
        $this->say($sam, $room, 'Second thought.');
        $this->say($sam, $direct, 'Private thought.');
        [$first, $second, $private] = ChatMessage::query()->orderBy('id')->get()->all();
        $since = now()->getTimestamp();

        // Not someone else's (no button, and refused).
        $this->actingAs($ena)->get(route('messages.room'))->assertOk()->assertDontSee(route('messages.remove', [$room->id, $first->id]), false);
        $this->actingAs($ena)->post(route('messages.remove', [$room->id, $first->id]))
            ->assertSessionHas('status', 'Only the person who wrote it, a CEO or the Super Admin can remove a message in the room.');
        $this->actingAs($ena)->post(route('messages.remove', [$direct->id, $private->id]))
            ->assertSessionHas('status', 'Only the person who wrote it can remove a private message.');
        // A message is removed in its own conversation only.
        $this->actingAs($sam)->post(route('messages.remove', [$direct->id, $first->id]))->assertSessionHas('status', 'This message was removed already.');
        $this->assertNotNull($first->refresh()->body);

        $this->travel(2)->seconds();
        $this->actingAs($sam)->post(route('messages.remove', [$room->id, $first->id]))->assertRedirect(route('messages.room').'#m-'.$first->id)
            ->assertSessionHas('status', 'Message removed.');
        $this->actingAs($ceo)->get(route('messages.room'))->assertOk()->assertSee(route('messages.remove', [$room->id, $second->id]), false);
        $this->actingAs($ceo)->post(route('messages.remove', [$room->id, $second->id]))->assertSessionHas('status', 'Message removed.');
        $this->actingAs($sam)->post(route('messages.remove', [$room->id, $second->id]))->assertSessionHas('status', 'This message was removed already.');
        $this->assertNull($first->refresh()->body);
        $this->assertSame($ceo->id, (int) $second->refresh()->removed_by);
        $this->assertSame(0, DB::table('chat_mentions')->count());
        // Nobody is called to a message that is gone: Ena's mention is read and not emailed; the private one still waits.
        $this->assertSame([['chat_direct', false, 'waiting'], ['chat_mention', true, 'none']],
            Notice::query()->where('user_id', $ena->id)->orderBy('type')->get()->map(fn (Notice $n) => [$n->type, $n->read_at !== null, $n->mail])->all());
        $this->actingAs($sam)->post(route('messages.remove', [$direct->id, $private->id]))->assertSessionHas('status', 'Message removed.');
        $this->assertSame(0, Notice::query()->where('user_id', $ena->id)->whereNull('read_at')->count());
        $this->actingAs($ena)->get(route('messages.room'))->assertOk()->assertDontSee('First thought')->assertDontSee('Second thought.')
            ->assertSee('Removed by the person who wrote it.')->assertSee('Removed by Cleo Ceo.');
        // Only the removal by someone else is logged, without the text.
        $entry = ActivityEntry::query()->where('action', 'like', 'chat.message%')->sole();
        $this->assertSame(['chat.message_removed', $ceo->id, ['written_by' => 'Sam Lee', 'in' => 'the room']], [$entry->action, (int) $entry->user_id, $entry->after]);
        $this->assertStringNotContainsString('thought', json_encode($entry->getAttributes()));
        // Removed messages are not unread.
        $this->assertSame(0, Messages::unread($ena, $company));

        // An open screen that shows both hears of the removals once.
        $this->news($ena, $room, $second->id, ['since' => $since])->assertOk()->assertJson(['count' => 0, 'removed' => [$second->id, $first->id]]);
        $this->travel(10)->seconds();
        $this->news($ena, $room, $second->id, ['since' => now()->getTimestamp(), 'unread' => 0])->assertNoContent();
        $this->actingAs($ceo)->get(route('activity', ['area' => 'chat']))->assertOk()->assertSee('removed a message of someone else in the room')->assertSee('Written by');
    }

    public function test_limits_long_conversations_and_the_same_number_of_queries(): void
    {
        $company = $this->chatCompany();
        $sam = $this->chatter($company, 'Sam Lee');
        $ena = $this->chatter($company, 'Ena Engineer');
        $room = Messages::room($company);

        $this->say($sam, $room, '   ')->assertSessionHasErrors(['body' => 'Write your message.']);
        $this->say($sam, $room, str_repeat('a', Messages::BODY_MAX + 1))->assertSessionHasErrors(['body' => 'A message can have at most 2,000 characters.']);
        $this->say($sam, $room, str_repeat('a', Messages::BODY_MAX))->assertSessionHasNoErrors();
        $this->assertSame(1, ChatMessage::query()->count());

        $counts = [];
        foreach ([3, Messages::PAGE + 3] as $total) {
            ChatMessage::query()->delete();
            ChatMessage::query()->insert(array_map(fn (int $i) => ['tenant_id' => $company->id, 'conversation_id' => $room->id, 'user_id' => $i % 2 ? $sam->id : $ena->id,
                'body' => 'Message number '.$i.'<', 'created_at' => now(), 'updated_at' => now()], range(1, $total)));
            $room->forceFill(['last_message_id' => ChatMessage::query()->max('id')])->save();
            DB::table('chat_members')->delete();
            $this->actingAs($ena)->get(route('messages.room'))->assertOk();
            DB::enableQueryLog();
            $this->actingAs($ena)->get(route('messages.room'))->assertOk();
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame($counts[0], $counts[1], 'The page reads the same number of queries for 3 and '.(Messages::PAGE + 3).' messages.');

        $first = (int) ChatMessage::query()->min('id');
        // The page asks on from the last message it shows, whatever the conversation's own note says.
        $room->forceFill(['last_message_id' => $first])->save();
        $this->actingAs($ena)->get(route('messages.room'))->assertOk()->assertSee('data-after="'.ChatMessage::query()->max('id').'"', false)
            ->assertSee('Message number '.(Messages::PAGE + 3).'&lt;', false)->assertDontSee('Message number 3&lt;', false)->assertSee('Earlier messages');
        $room->forceFill(['last_message_id' => ChatMessage::query()->max('id')])->save();
        // Earlier messages: no script-driven checking there, and reading them marks nothing.
        $this->actingAs($ena)->get(route('messages.room', ['before' => $first + 3]))->assertOk()
            ->assertSee('Message number 3&lt;', false)->assertDontSee('Message number 4&lt;', false)->assertSee('Go to the newest')->assertDontSee('data-news', false);

        // A conversation takes one message at a time (its row is locked before the message is written), so ids
        // follow the order in which messages become visible and an open screen never misses one.
        DB::enableQueryLog();
        $this->say($sam, $room, 'In order.')->assertRedirect();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();
        DB::flushQueryLog();
        $lock = $queries->search(fn (string $q) => str_contains($q, '`chat_conversations`') && str_contains($q, 'for update'));
        $insert = $queries->search(fn (string $q) => str_starts_with($q, 'insert into `chat_messages`'));
        $this->assertTrue($lock !== false && $insert !== false && $lock < $insert);

        // Sending has its own limit, apart from the check of open screens.
        $this->travel(1)->minutes();
        for ($i = 0; $i < 30; $i++) {
            $this->say($ena, $room, 'Quick '.$i)->assertRedirect();
        }
        $this->say($ena, $room, 'One too many')->assertStatus(429);
        $this->news($ena, $room, 0)->assertOk();
        $this->say($sam, $room, 'Sam has his own count.')->assertRedirect();
    }

    public function test_times_show_in_the_readers_own_time_zone(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 15:30:00', 'UTC'));
        config(['brainbank.timezone' => 'America/Toronto']);
        $company = $this->chatCompany();
        $sam = $this->chatter($company, 'Sam Lee');
        $ena = $this->member($company, ['name' => 'Ena Engineer', 'timezone' => 'Asia/Tokyo'], permissions: ['C2', 'C3']);
        $room = Messages::room($company);
        ChatMessage::query()->insert(['tenant_id' => $company->id, 'conversation_id' => $room->id, 'user_id' => $sam->id, 'body' => 'From last year.',
            'created_at' => '2025-12-31 23:00:00', 'updated_at' => '2025-12-31 23:00:00']);
        $this->say($sam, $room, 'Hello from Toronto.')->assertRedirect();

        // Toronto: 10:30 today, and still last year for the old one. Tokyo: half past midnight, already the new year.
        $this->actingAs($sam)->get(route('messages.room'))->assertOk()
            ->assertSee('title="31 Dec 2025, 18:00 (America/Toronto)">31 Dec 2025, 18:00</time>', false)
            ->assertSee('title="20 Nov 2026, 10:30 (America/Toronto)">10:30</time>', false);
        $this->actingAs($ena)->get(route('messages.room'))->assertOk()
            ->assertSee('title="1 Jan 2026, 08:00 (Asia/Tokyo)">1 Jan, 08:00</time>', false)
            ->assertSee('title="21 Nov 2026, 00:30 (Asia/Tokyo)">00:30</time>', false);
        $this->actingAs($ena)->get(route('messages'))->assertOk()->assertSee('>00:30</time>', false);
        // What an open screen is sent uses the reader's zone too.
        $this->assertStringContainsString('>00:30</time>', $this->news($ena, $room, 0)->assertOk()->json('html'));

        $this->travel(2)->days();
        $this->actingAs($sam)->get(route('messages.room'))->assertOk()->assertSee('>20 Nov, 10:30</time>', false);
    }

    public function test_only_a_conversation_page_may_load_the_script_and_only_from_this_site(): void
    {
        $company = $this->chatCompany();
        $sam = $this->chatter($company, 'Sam Lee');
        $ena = $this->chatter($company, 'Ena Engineer');
        $direct = Messages::direct($company, $sam, $ena->id);

        foreach ([route('messages.room'), route('messages.show', $direct->id)] as $url) {
            $policy = $this->actingAs($sam)->get($url)->assertOk()->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("default-src 'none'", $policy);
            $this->assertStringContainsString("script-src 'self'", $policy);
            $this->assertStringContainsString("connect-src 'self'", $policy);
            $this->assertStringNotContainsString('unsafe', $policy);
        }
        foreach ([route('messages'), route('messages.news', [$direct->id, 'after' => 0]), url('/'), route('profile')] as $url) {
            $policy = $this->actingAs($sam)->get($url)->headers->get('Content-Security-Policy');
            $this->assertStringNotContainsString('script-src', $policy, $url);
            $this->assertStringNotContainsString('connect-src', $policy, $url);
        }
        $this->assertSame(['messages.room', 'messages.show'], SecurityHeaders::SCRIPT_ROUTES);

        // The script is one file of this site, with no inline code on the page and nothing from other hosts in it.
        $page = $this->actingAs($sam)->get(route('messages.room'))->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/<script\b[^>]*>/', $page, $tags));
        $this->assertMatchesRegularExpression('~^<script src="'.preg_quote(asset('js/messages.js'), '~').'\?v=\d+" defer>$~', $tags[0][0]);
        $this->assertStringContainsString('<script src="'.asset('js/messages.js'), $page);
        $this->assertStringNotContainsString(' onclick=', $page);
        $script = file_get_contents(public_path('js/messages.js'));
        $this->assertDoesNotMatchRegularExpression('~https?://|eval\(|innerHTML|document\.write~', $script);
        // The same page without the script still works: a plain link checks again.
        $this->assertStringContainsString('href="'.route('messages.room').'#write" data-messages-check', $page);
    }
}
