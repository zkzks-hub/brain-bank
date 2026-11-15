<?php

namespace App\Http\Controllers\Work;

use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\Department;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Work\Discussions;
use App\Work\Tasks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Work routing screens (S8 part 1, system plan 13, B8 and A21; docs/WORK.md):
 *
 * - /board: the open board for the people who review cards (R1) or add
 *   knowledge (R2): what they have, what their department holds, and what is
 *   on the open board in their topics. One button: Claim.
 * - /tasks: the task desk for the Super Admin, CEOs and C4: every task, its
 *   owner and age, flagged and forwarded twice, and assigning.
 * - /tasks/{id}: one task, its history, and what the reader may do with it.
 *
 * Everyone else, and a task the reader may not see, gets "not found".
 */
class TaskController extends Controller
{
    public const PER_PAGE = 50;

    public const AGES = ['3' => 'Waiting 3 days or more', '7' => 'Waiting 7 days or more'];

    public const DESK_SHOW = ['active', 'done', 'cancelled'];

    public const DESK_OWNERS = ['person', 'department', 'board'];

    public const DESK_FLAGS = ['flagged' => 'Flagged', 'overdue' => 'Past due date', 'escalated' => 'Forwarded twice'];

    public function board(Request $request): View
    {
        $user = $request->user();
        $company = $this->company();
        abort_unless(Tasks::canBoard($user, $company), 404);
        Tasks::settleCards($company);
        $membership = $user->membershipIn($company);
        $families = CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->get(['id', 'name']);
        $filter = [
            'family' => $this->familyFilter($request, $families),
            'topic' => in_array($request->query('topic'), \App\Knowledge\Routing::topicKeys(), true) ? $request->query('topic') : null,
            'where' => in_array($request->query('where'), ['board', 'department'], true) ? $request->query('where') : null,
            'age' => array_key_exists((string) $request->query('age'), self::AGES) ? (string) $request->query('age') : null,
        ];
        $open = Tasks::board($membership)
            ->when($filter['family'], fn ($q, $v) => $q->where('catalog_family_id', $v))
            ->when($filter['topic'], fn ($q, $v) => $q->where('topic', $v))
            ->when($filter['where'], fn ($q, $v) => $q->where('owner_type', $v))
            ->when($filter['age'], fn ($q, $v) => $q->where('owned_at', '<=', now()->subDays((int) $v)));
        $tasks = $this->withSubjects($open->orderBy('owned_at')->orderBy('id'))->cursorPaginate(self::PER_PAGE)->withQueryString();
        $mine = $this->withSubjects(Tasks::mine($user, $company)->orderBy('owned_at')->orderBy('id'))->limit(100)->get();

        return view('work.board', [
            'active' => 'board',
            'company' => $company,
            'membership' => $membership,
            'filter' => $filter,
            'families' => $families,
            'tasks' => $tasks,
            'mine' => $mine,
            'canManage' => Tasks::canManage($user, $company),
        ]);
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $company = $this->company();
        abort_unless(Tasks::canManage($user, $company), 404);
        Tasks::settleCards($company);
        $families = CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->get(['id', 'name']);
        $filter = [
            'show' => in_array($request->query('show'), self::DESK_SHOW, true) ? $request->query('show') : 'active',
            'owner' => in_array($request->query('owner'), self::DESK_OWNERS, true) ? $request->query('owner') : null,
            'kind' => array_key_exists((string) $request->query('kind'), Task::KINDS) ? $request->query('kind') : null,
            'family' => $this->familyFilter($request, $families),
            'flag' => array_key_exists((string) $request->query('flag'), self::DESK_FLAGS) ? $request->query('flag') : null,
        ];
        $query = Task::query()->where('tenant_id', $company->id)
            ->when($filter['show'] === 'active', fn ($q) => $q->active(), fn ($q) => $q->where('state', $filter['show'] === 'done' ? 'done' : 'cancelled'))
            ->when($filter['owner'], fn ($q, $v) => $q->where('owner_type', $v))
            ->when($filter['kind'], fn ($q, $v) => $q->where('kind', $v))
            ->when($filter['family'], fn ($q, $v) => $q->where('catalog_family_id', $v))
            ->when($filter['flag'] === 'flagged', fn ($q) => $q->whereNotNull('flagged_at'))
            ->when($filter['flag'] === 'overdue', fn ($q) => $q->whereNotNull('due_on')->where('due_on', '<', today()->toDateString()))
            ->when($filter['flag'] === 'escalated', fn ($q) => $q->whereNotNull('escalated_at'));
        $query = $filter['show'] === 'active' ? $query->orderBy('owned_at')->orderBy('id') : $query->orderByDesc('ended_at')->orderByDesc('id');
        $tasks = $this->withSubjects($query)->with('finisher:id,name')->cursorPaginate(self::PER_PAGE)->withQueryString();

        $who = $this->whoHasWhat($company);

        return view('work.tasks', [
            'active' => 'tasks',
            'company' => $company,
            'filter' => $filter,
            'families' => $families,
            'tasks' => $tasks,
            'counts' => Tasks::counts($company),
            'byPerson' => $who['people'],
            'byDepartment' => $who['departments'],
        ]);
    }

    public function show(Request $request, int $task): View
    {
        $user = $request->user();
        $company = $this->company();
        $task = $this->withSubjects(Task::query()->where('tenant_id', $company->id))->with(['finisher:id,name'])->findOrFail($task);
        abort_unless(Tasks::canSee($task, $user, $company), 404);
        $manage = Tasks::canManage($user, $company);
        $holds = Tasks::holds($task, $user);
        $history = ActivityEntry::query()->where('tenant_id', $company->id)->where('subject_type', 'task')->where('subject_id', $task->id)
            ->with('user:id,name,is_super_admin')->orderByDesc('id')->limit(100)->get();

        return view('work.task', [
            'active' => $manage ? 'tasks' : 'board',
            'company' => $company,
            'task' => $task,
            'canManage' => $manage,
            'holds' => $holds,
            'canClaim' => Tasks::canClaim($task, $user),
            'forwardTargets' => $holds && $task->isActive() ? Tasks::targets($task, $user) : null,
            'assignTargets' => $manage && $task->isActive() ? Tasks::targets($task) : null,
            'history' => $history,
            'step' => in_array($request->query('step'), ['forward', 'assign'], true) ? $request->query('step') : null,
            'discussion' => Discussions::linkFor($user, $company, $task->kind === 'card' ? $task->card : $task->gap),
        ]);
    }

    public function claim(Request $request, int $task): RedirectResponse
    {
        $company = $this->workspace($request);

        return $this->back($task, Tasks::claim($company, $request->user(), $task));
    }

    public function giveBack(Request $request, int $task): RedirectResponse
    {
        $company = $this->workspace($request);

        return $this->back($task, Tasks::giveBack($company, $request->user(), $task));
    }

    public function forward(Request $request, int $task): RedirectResponse
    {
        $company = $this->workspace($request);
        $data = $request->validate(['to' => ['required', 'string', 'max:24'], 'note' => ['nullable', 'string', 'max:'.Tasks::NOTE_MAX]],
            ['to.required' => 'Choose who should have it: a person, a department or the open board.']);
        [$to, $id] = Tasks::parseTarget($data['to']);
        if ($to === 'person' && $id === $request->user()->id) {
            return back()->withErrors(['to' => 'Choose someone else: you have it already.'])->withInput();
        }

        return $this->back($task, Tasks::forwardTask($company, $request->user(), $task, $to, $id, $data['note'] ?? null));
    }

    public function assign(Request $request, int $task): RedirectResponse
    {
        $company = $this->workspace($request);
        abort_unless(Tasks::canManage($request->user(), $company), 404);
        $data = $request->validate([
            'to' => ['required', 'string', 'max:24'],
            'due' => ['nullable', 'string', 'max:10'],
            'note' => ['nullable', 'string', 'max:'.Tasks::NOTE_MAX],
        ], ['to.required' => 'Choose who should have it.']);
        [$to, $id] = Tasks::parseTarget($data['to'], queue: true);

        return $this->back($task, Tasks::assign($company, $request->user(), $task, $to, $id, $data['due'] ?? null, $data['note'] ?? null));
    }

    /** The company, for someone who may use the board or the task desk. */
    private function workspace(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(Tasks::canBoard($request->user(), $company) || Tasks::canManage($request->user(), $company), 404);

        return $company;
    }

    /** Back to the task while the reader may still see it, else to the board or the desk. */
    private function back(int $task, string $status): RedirectResponse
    {
        $user = request()->user();
        $company = $this->company();
        $row = Task::query()->where('tenant_id', $company->id)->with('card:id,tenant_id,added_by')->find($task);
        $to = $row && Tasks::canSee($row, $user, $company) ? route('tasks.show', $task)
            : (Tasks::canBoard($user, $company) ? route('board') : route('tasks'));

        return redirect($to)->with('status', $status);
    }

    /**
     * Who has what (the CEO desk's Tasks, system plan 6.2): the tasks each
     * person holds, and by department what waits unclaimed with it plus what
     * its people hold; with how many are past due or waited too long, and the
     * oldest. Four queries, whatever the number of tasks.
     *
     * @return array{people: Collection, departments: Collection}
     */
    private function whoHasWhat(Tenant $company): array
    {
        $today = today()->toDateString();
        $sums = "count(*) as n, min(owned_at) as oldest,
            sum(case when due_on is not null and due_on < ? then 1 else 0 end) as overdue,
            sum(case when flagged_at is not null then 1 else 0 end) as flagged";
        $held = Task::query()->where('tenant_id', $company->id)->where('state', 'held')
            ->selectRaw('owner_user_id, '.$sums, [$today])->groupBy('owner_user_id')->toBase()->get();
        $unclaimed = Task::query()->where('tenant_id', $company->id)->where('state', 'open')->where('owner_type', 'department')
            ->selectRaw('owner_department_id, '.$sums, [$today])->groupBy('owner_department_id')->toBase()->get();
        $names = User::query()->whereIn('id', $held->pluck('owner_user_id'))->pluck('name', 'id');
        $homes = \App\Models\Membership::query()->where('tenant_id', $company->id)->whereIn('user_id', $held->pluck('owner_user_id'))
            ->pluck('department_id', 'user_id');
        $departmentNames = Department::query()->where('tenant_id', $company->id)
            ->whereIn('id', $unclaimed->pluck('owner_department_id')->merge($homes->values())->filter()->unique())->pluck('name', 'id');
        $date = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value) : null;

        $people = $held->map(fn ($r) => [
            'name' => $names[$r->owner_user_id] ?? 'Person #'.$r->owner_user_id,
            'department' => isset($homes[$r->owner_user_id]) ? ($departmentNames[$homes[$r->owner_user_id]] ?? null) : null,
            'n' => (int) $r->n, 'overdue' => (int) $r->overdue, 'flagged' => (int) $r->flagged, 'oldest' => $date($r->oldest),
        ])->sortBy(fn ($r) => mb_strtolower($r['name']))->values();

        $departments = [];
        $add = function (?int $id, string $part, object $r) use (&$departments, $departmentNames, $date) {
            $key = $id ?? 0;
            $departments[$key] ??= ['name' => $id ? ($departmentNames[$id] ?? 'Department #'.$id) : 'No department',
                'unclaimed' => 0, 'held' => 0, 'overdue' => 0, 'flagged' => 0, 'oldest' => null];
            $departments[$key][$part] += (int) $r->n;
            $departments[$key]['overdue'] += (int) $r->overdue;
            $departments[$key]['flagged'] += (int) $r->flagged;
            $oldest = $date($r->oldest);
            if ($oldest && (! $departments[$key]['oldest'] || $oldest->lt($departments[$key]['oldest']))) {
                $departments[$key]['oldest'] = $oldest;
            }
        };
        foreach ($unclaimed as $r) {
            $add((int) $r->owner_department_id, 'unclaimed', $r);
        }
        foreach ($held as $r) {
            $home = $homes[$r->owner_user_id] ?? null;
            $add($home !== null ? (int) $home : null, 'held', $r);
        }

        return ['people' => $people, 'departments' => collect($departments)->sortBy(fn ($r) => [$r['name'] === 'No department' ? 1 : 0, mb_strtolower($r['name'])])->values()];
    }

    /** With what each task is about: the card and its fact, or the question, and the family. A fixed number of queries. */
    private function withSubjects(Builder $query): Builder
    {
        return $query->with([
            'card:id,tenant_id,kind,topic,statement,question,fact_id,status,added_by,catalog_family_id',
            'card.fact:id,tenant_id,attribute,value,unit,own_value,own_unit,status',
            'gap:id,tenant_id,kind,question,detail,status,test_case_id,asked_question_id,site_id',
            'family:id,name',
            'holder:id,name',
            'department:id,name',
        ]);
    }

    private function familyFilter(Request $request, Collection $families): ?int
    {
        $family = ctype_digit((string) $request->query('family')) ? (int) $request->query('family') : null;

        return $family !== null && $families->contains('id', $family) ? $family : null;
    }

    /** What a task is about, in one line (also used by the views). */
    public static function title(Task $task): string
    {
        if ($task->kind === 'question') {
            return $task->gap ? Tasks::questionText($task->gap) : 'An open question';
        }
        $card = $task->card;
        if (! $card) {
            return 'A review card that is gone';
        }
        if ($card->isText()) {
            return (string) $card->statement;
        }

        return $card->fact ? $card->fact->attribute.': '.$card->fact->current() : 'A fact that is gone';
    }
}
