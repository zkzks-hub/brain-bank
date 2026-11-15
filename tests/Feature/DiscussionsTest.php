<?php

namespace Tests\Feature;

use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\Gaps;
use App\Models\ActivityEntry;
use App\Models\Addition;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Comment;
use App\Models\Gap;
use App\Models\Notice;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use App\Work\Discussions;
use App\Work\Tasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Discussion (S8 part 3, system plan 14.1 and B10; docs/WORK.md "Part 3"):
 * threads on cards, facts and gaps for whoever may work on them, mentions
 * that reach only people who see the thread, the bell (mention and reply
 * kinds, once per person, never the writer), removing, adding a comment to
 * the knowledge through Add, the log without text, tenant isolation and
 * constant queries.
 */
class DiscussionsTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Mail::fake();
    }

    /** @return array{0: CatalogFamily, 1: Card, 2: Card} a family with a conflict card (T1) and a drafted answer (T4) */
    protected function catalog(Tenant $company): array
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-'.$company->id.'.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        CrossCheck::product($company->id, 10);
        Cards::family($family);

        return [$family, Card::query()->where('tenant_id', $company->id)->where('kind', 'conflict')->firstOrFail(),
            $this->draftCard($family, 'T4', 'Logistics firms buy it.', ['question' => 'buyers'])];
    }

    protected function say(User $user, Card|Gap|\App\Models\Fact $subject, string $body, array $mention = [])
    {
        return $this->actingAs($user)->post(route('discussions.store', [Discussions::typeOf($subject), $subject->id]), array_filter(['body' => $body, 'mention' => $mention]));
    }

    public function test_a_thread_on_a_drafted_answer_with_mentions_tells_each_person_once_and_never_the_writer(): void
    {
        $company = $this->company();
        [$family, , $draft] = $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $samLee = $this->member($company, ['name' => 'Sam Lee'], department: 'Sales');
        $sam = $this->member($company, ['name' => 'Sam'], department: 'Sales');
        $web = $this->member($company, ['name' => 'Wes Web'], department: 'Website Admin');
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $url = route('discussions.show', ['card', $draft->id]);

        // Who sees it: reviewers and the CEO; the website admin (no review, desk or task switch) does not.
        $this->actingAs($ena)->get($url)->assertOk()->assertSee('Logistics firms buy it.')->assertSee('No comments yet')
            ->assertSee('value="'.$samLee->id.'"', false)->assertSee('value="'.$ceo->id.'"', false)
            ->assertDontSee('value="'.$web->id.'"', false)->assertDontSee('value="'.$ena->id.'"', false);
        $this->actingAs($web)->get($url)->assertNotFound();
        $this->say($web, $draft, 'Hello')->assertNotFound();

        // A mention ticked, and one written as @ and the full name ("@Sam Lee" is not also "@Sam").
        $this->say($ena, $draft, "Where does this come from, @sam lee?\nI saw it on a trade show.", [$ceo->id])
            ->assertRedirect()->assertSessionHas('status', 'Comment added. 2 people are told.');
        $first = Comment::query()->sole();
        $this->assertSame("Where does this come from, @sam lee?\nI saw it on a trade show.", $first->body);
        $this->assertEqualsCanonicalizing([$samLee->id, $ceo->id], $first->mentioned()->pluck('users.id')->all());

        $notices = Notice::query()->where('activity_id', ActivityEntry::query()->where('action', 'discussion.commented')->value('id'))->get();
        $this->assertEqualsCanonicalizing([$samLee->id, $ceo->id], $notices->pluck('user_id')->all());
        $this->assertSame(['mention'], $notices->pluck('type')->unique()->values()->all());
        $notice = $notices->firstWhere('user_id', $samLee->id);
        $this->assertSame('Ena Engineer mentioned you in a discussion', $notice->title);
        $this->assertSame('On a review card · Family: '.$family->name, $notice->body);
        $this->assertSame('/discussions/card/'.$draft->id.'#comment-'.$first->id, $notice->link);

        // The log says who, on what and how many were told; never the text.
        $entry = ActivityEntry::query()->where('action', 'discussion.commented')->sole();
        $this->assertSame(['on' => 'review card', 'family' => $family->name, 'told' => 2], $entry->after);
        $this->assertSame([$ena->id, 'comment', $first->id], [$entry->user_id, $entry->subject_type, $entry->subject_id]);
        $this->assertStringNotContainsString('trade show', json_encode([$entry->after, $notices->pluck('title'), $notices->pluck('body')]));

        // Opening the notice lands on the comment.
        $this->actingAs($samLee)->get(route('notices.open', $notice))->assertRedirect('/discussions/card/'.$draft->id.'#comment-'.$first->id);
        $this->actingAs($samLee)->get($url)->assertOk()->assertSee('I saw it on a trade show.')->assertSee('Told: Cleo Ceo, Sam Lee');

        // A reply: the people in the thread hear of it (kind "discussion"), the one mentioned now by name.
        $this->say($samLee, $draft, 'From the maker, @Sam can confirm.')->assertRedirect();
        $reply = Comment::query()->latest('id')->first();
        $told = Notice::query()->where('key', 'activity:'.ActivityEntry::query()->where('subject_id', $reply->id)->where('action', 'discussion.commented')->value('id'))
            ->pluck('type', 'user_id')->all();
        $this->assertEquals([$sam->id => 'mention', $ena->id => 'discussion', $ceo->id => 'discussion'], $told);
        $this->assertSame('Sam Lee wrote in a discussion you take part in', Notice::query()->where('user_id', $ena->id)->latest('id')->value('title'));

        // Someone the thread cannot reach is refused, with nothing written.
        $this->say($ena, $draft, 'Wes, look.', [$web->id])->assertSessionHasErrors('mention');
        $this->say($ena, $draft, 'Me.', [$ena->id])->assertSessionHasErrors('mention');
        $this->assertSame(2, Comment::query()->count());

        // The kind switched off: no mention notice.
        $samLee->forceFill(['notify_off' => ['mention']])->save();
        $this->say($ena, $draft, 'Thanks @Sam Lee.')->assertRedirect();
        $this->assertSame(1, Notice::query()->where('user_id', $samLee->id)->count());
    }

    public function test_a_card_about_a_fact_shares_the_facts_thread_and_each_screen_links_to_its_discussion(): void
    {
        $company = $this->company();
        [$family, $conflict, $draft] = $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $desk = $this->member($company, ['name' => 'Kim Desk', 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()], department: 'Platform team');
        $adder = $this->member($company, ['name' => 'Ada Adder'], permissions: ['R2']);
        $fact = $conflict->fact;

        // The conflict card's thread is its fact's.
        $this->actingAs($ena)->get(route('discussions.show', ['card', $conflict->id]))->assertRedirect(route('discussions.show', ['fact', $fact->id]));
        $this->say($ena, $conflict, 'Our page says 6 m, the datasheet 8 m.')->assertRedirect(route('discussions.show', ['fact', $fact->id]).'#comment-'.Comment::query()->value('id'));
        $this->assertSame(['fact', $fact->id], [Comment::query()->value('subject_type'), (int) Comment::query()->value('subject_id')]);
        $this->actingAs($ena)->get(route('discussions.show', ['fact', $fact->id]))->assertOk()->assertSee('Read range: 8 m')->assertSee('Our page says 6 m');

        // The knowledge desk sees it and links to it with the count; someone who only adds knowledge does not.
        $this->actingAs($desk)->get(route('knowledge.facts.show', $fact))->assertOk()->assertSee('1 comment')
            ->assertSee(route('discussions.show', ['fact', $fact->id]), false);
        $this->actingAs($desk)->get(route('discussions.show', ['fact', $fact->id]))->assertOk()->assertSee('Open the fact');
        $this->actingAs($adder)->get(route('discussions.show', ['fact', $fact->id]))->assertNotFound();
        $this->actingAs($adder)->get(route('discussions.show', ['card', $draft->id]))->assertNotFound();

        // An open question: the people who add knowledge see it too, the gaps list and the task link to it.
        $gap = Gap::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'gap_key' => Gaps::key('question', $family->id, 'buyers'),
            'kind' => 'question', 'question' => 'buyers', 'detail' => 'Who buys it.', 'status' => 'open', 'found_at' => now()]);
        Tasks::syncQuestions($family);
        $task = \App\Models\Task::query()->where('gap_id', $gap->id)->sole();
        $this->actingAs($adder)->get(route('discussions.show', ['gap', $gap->id]))->assertOk()->assertSee('Open question')->assertSee('Open the task');
        $this->say($adder, $gap, 'Mostly logistics firms, in my calls.')->assertRedirect();
        $this->actingAs($adder)->get(route('tasks.show', $task))->assertOk()->assertSee('1 comment');
        $this->actingAs($desk)->get(route('knowledge.gaps'))->assertOk()->assertSee(route('discussions.show', ['gap', $gap->id]), false);

        // The review session links the card on the screen to its discussion.
        $this->actingAs($ena)->post(route('review.start'), ['card' => $conflict->id])->assertRedirect();
        $session = ReviewSession::query()->where('user_id', $ena->id)->latest('id')->firstOrFail();
        $this->actingAs($ena)->get(route('review.session', $session))->assertOk()
            ->assertSee(route('discussions.show', ['fact', $fact->id]), false)->assertSee('1 comment');

        // Another company's object, an unknown kind and a missing one are "not found"; so is another company's member.
        $other = $this->company('Other Co');
        $stranger = $this->member($other, ['name' => 'Ola Other'], department: 'Site Engineer');
        $this->actingAs($stranger)->get(route('discussions.show', ['fact', $fact->id]))->assertNotFound();
        $this->say($stranger, $fact, 'Hi')->assertNotFound();
        $this->actingAs($ena)->get('/discussions/task/1')->assertNotFound();
        $this->actingAs($ena)->get(route('discussions.show', ['gap', 999999]))->assertNotFound();

        // The Super Admin, in the company's workspace, reads and writes, and is not on the list of people to tell.
        $admin = User::factory()->superAdmin()->create(['name' => 'Ad Min']);
        $this->actingAs($admin)->get(route('discussions.show', ['fact', $fact->id]))->assertNotFound(); // on the platform
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('discussions.show', ['fact', $fact->id]))
            ->assertOk()->assertDontSee('value="'.$admin->id.'"', false);
    }

    public function test_the_author_of_an_added_statement_sees_its_thread_and_hears_of_comments(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        $ada = $this->member($company, ['name' => 'Ada Adder'], permissions: ['R2']);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $added = $this->draftCard($family, 'T2', 'It reads at 8 m on metal.', ['kind' => 'added', 'added_by' => $ada->id]);

        $this->actingAs($ena)->get(route('discussions.show', ['card', $added->id]))->assertOk()->assertSee('value="'.$ada->id.'"', false);
        $this->say($ena, $added, 'On metal? Which mount did you use?')->assertRedirect();
        $this->assertSame(['discussion'], Notice::query()->where('user_id', $ada->id)->pluck('type')->all());
        $this->actingAs($ada)->get(route('discussions.show', ['card', $added->id]))->assertOk()->assertSee('Which mount');
        $this->say($ada, $added, 'The spacer mount.')->assertRedirect();
        $this->assertSame('Ada Adder wrote in a discussion you take part in', Notice::query()->where('user_id', $ena->id)->value('title'));

        // Another statement the person did not add stays closed to them (they do not review).
        $other = $this->draftCard($family, 'T2', 'Another statement.', ['kind' => 'added', 'added_by' => $ena->id]);
        $this->actingAs($ada)->get(route('discussions.show', ['card', $other->id]))->assertNotFound();
    }

    public function test_comments_are_removed_by_their_author_a_ceo_or_the_super_admin_without_their_text(): void
    {
        $company = $this->company();
        [, , $draft] = $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $eli = $this->member($company, ['name' => 'Eli Engineer'], department: 'Site Engineer');
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $this->say($ena, $draft, 'First thought.');
        $this->say($ena, $draft, 'Second thought.');
        [$first, $second] = Comment::query()->orderBy('id')->get()->all();

        // Not someone else's (no button, and refused).
        $this->actingAs($eli)->get(route('discussions.show', ['card', $draft->id]))->assertOk()->assertDontSee(route('discussions.remove', $first->id), false);
        $this->actingAs($eli)->post(route('discussions.remove', $first->id))->assertSessionHas('status', 'Only the person who wrote it, a CEO or the Super Admin can remove a comment.');
        $this->assertNotNull($first->refresh()->body);

        $this->actingAs($ena)->post(route('discussions.remove', $first->id))->assertRedirect()->assertSessionHas('status', 'Comment removed.');
        $this->actingAs($ceo)->post(route('discussions.remove', $second->id))->assertSessionHas('status', 'Comment removed.');
        $this->actingAs($ena)->post(route('discussions.remove', $second->id))->assertSessionHas('status', 'This comment was removed already.');
        $this->assertNull($first->refresh()->body);
        $this->assertSame($ceo->id, (int) $second->refresh()->removed_by);
        $this->actingAs($eli)->get(route('discussions.show', ['card', $draft->id]))->assertOk()
            ->assertDontSee('First thought.')->assertDontSee('Second thought.')
            ->assertSee('Removed by the person who wrote it.')->assertSee('Removed by Cleo Ceo.');
        $this->assertSame([['written_by' => 'themselves'], ['written_by' => 'Ena Engineer']],
            ActivityEntry::query()->where('action', 'discussion.comment_removed')->orderBy('id')->pluck('after')->all());
        $this->assertSame(0, Discussions::count($draft));

        // Another company's comment is "not found".
        $other = $this->company('Other Co');
        $this->actingAs($this->ceo($other))->post(route('discussions.remove', $first->id))->assertNotFound();
    }

    public function test_the_author_adds_a_comment_to_the_knowledge_through_add_and_it_goes_for_review(): void
    {
        $company = $this->company();
        [$family, , $draft] = $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $eli = $this->member($company, ['name' => 'Eli Engineer'], department: 'Site Engineer');
        $this->say($ena, $draft, 'Logistics firms buy it, and retailers for returnable crates.');
        $comment = Comment::query()->sole();
        $add = route('review.add', ['family' => $family->id, 'comment' => $comment->id, 'question' => 'buyers']);

        // The button is under the author's own comment only, and opens Add with the comment as its text.
        $this->actingAs($eli)->get(route('discussions.show', ['card', $draft->id]))->assertOk()->assertDontSee('Add to the knowledge');
        $this->actingAs($ena)->get(route('discussions.show', ['card', $draft->id]))->assertOk()->assertSee(e($add), false);
        $this->actingAs($ena)->get($add)->assertOk()->assertSee('This starts from your comment')
            ->assertSee('returnable crates.</textarea>', false)->assertSee('name="comment" value="'.$comment->id.'"', false);
        // Someone else's comment does not fill the form.
        $this->actingAs($eli)->get($add)->assertOk()->assertDontSee('returnable crates')->assertDontSee('name="comment"', false);

        // Sent: an added text (split in the background), linked to the comment, logged.
        $this->actingAs($eli)->post(route('review.add.store', $family), ['text' => 'Retailers buy it for crates.', 'comment' => $comment->id])->assertRedirect();
        $this->assertNull($comment->refresh()->addition_id);
        $this->actingAs($ena)->post(route('review.add.store', $family), ['text' => 'Logistics firms buy it, and retailers for returnable crates.', 'question' => 'buyers', 'comment' => $comment->id])->assertRedirect();
        $addition = Addition::query()->where('user_id', $ena->id)->sole();
        $this->assertSame($addition->id, (int) $comment->refresh()->addition_id);
        $this->assertSame(1, ActivityEntry::query()->where('action', 'discussion.comment_added')->where('user_id', $ena->id)->count());
        $this->actingAs($ena)->get(route('discussions.show', ['card', $draft->id]))->assertOk()->assertSee('Added to the knowledge')
            ->assertSee(route('review.added.show', $addition), false)->assertDontSee(e($add), false);

        // Once only: a second text from the same comment stays a plain text.
        $this->actingAs($ena)->post(route('review.add.store', $family), ['text' => 'Retailers also rent them.', 'comment' => $comment->id])->assertRedirect();
        $this->assertSame($addition->id, (int) $comment->refresh()->addition_id);
    }

    public function test_what_a_comment_may_hold_and_a_double_press(): void
    {
        $company = $this->company();
        [, , $draft] = $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $many = collect(range(1, Discussions::MENTIONS_MAX + 1))->map(fn ($i) => $this->member($company, ['name' => "Person {$i}"], department: 'Sales')->id)->all();

        $this->say($ena, $draft, '')->assertSessionHasErrors(['body' => 'Write your comment.']);
        $this->say($ena, $draft, "  \n\t ")->assertSessionHasErrors('body');
        $this->say($ena, $draft, str_repeat('a', Discussions::BODY_MAX + 1))->assertSessionHasErrors('body');
        $this->say($ena, $draft, 'Too many.', $many)->assertSessionHasErrors(['mention' => 'A comment can tell at most '.Discussions::MENTIONS_MAX.' people.']);
        $this->say($ena, $draft, 'Bad.', ['x'])->assertSessionHasErrors('mention.0');
        $this->assertSame(0, Comment::query()->count());

        // Control characters go, line breaks stay; the same text pressed twice is one comment.
        $this->say($ena, $draft, "One\x07 line\r\nTwo", [$many[0]])->assertRedirect();
        $this->say($ena, $draft, "One line\nTwo", [$many[0]])->assertRedirect();
        $this->assertSame(["One line\nTwo"], Comment::query()->pluck('body')->all());
        $this->assertSame(1, Notice::query()->where('user_id', $many[0])->count());
        $this->assertSame(1, ActivityEntry::query()->where('action', 'discussion.commented')->count());

        // Rendered as text: no markup gets through.
        $this->say($ena, $draft, '<script>alert(1)</script> & <b>bold</b>')->assertRedirect();
        $this->actingAs($ena)->get(route('discussions.show', ['card', $draft->id]))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &lt;b&gt;bold&lt;/b&gt;', false);
    }

    public function test_a_long_thread_pages_and_the_page_reads_the_same_number_of_queries(): void
    {
        $company = $this->company();
        [, , $draft] = $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $people = collect(range(1, 4))->map(fn ($i) => $this->member($company, ['name' => "Rev {$i}"], department: 'Sales'));
        $write = function (int $n) use ($company, $people, $draft) {
            for ($i = 0; $i < $n; $i++) {
                $this->travel(1)->minutes();
                Discussions::comment($company, $people[$i % 4], $draft, 'Comment number '.(Comment::query()->count() + 1), [$people[($i + 1) % 4]->id]);
            }
        };
        $count = function () use ($ena, $draft) {
            $url = route('discussions.show', ['card', $draft->id]);
            $this->actingAs($ena)->get($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $write(3);
        $few = $count();
        $write(Discussions::PAGE);
        $this->assertSame($few, $count());

        // The newest page, oldest first; the earlier ones behind a link.
        $page = $this->actingAs($ena)->get(route('discussions.show', ['card', $draft->id]))->assertOk()
            ->assertSee('Comment number '.(Discussions::PAGE + 3))->assertDontSee('Comment number 3<', false)->assertSee('Earlier comments');
        $page->assertSeeInOrder(['Comment number 4', 'Comment number '.(Discussions::PAGE + 3)]);
        $fourth = Comment::query()->where('body', 'Comment number 4')->value('id');
        $this->get(route('discussions.show', ['card', $draft->id, 'before' => $fourth]))->assertOk()
            ->assertSee('Comment number 3')->assertDontSee('Comment number 4<', false)->assertSee('The newest comments');
    }
}
