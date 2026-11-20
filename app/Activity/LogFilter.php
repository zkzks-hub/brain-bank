<?php

namespace App\Activity;

use App\Http\Controllers\Account\SecurityController;
use App\Models\ActivityEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Filters for the activity log screens (system plan 7, A4): person, area,
 * date range and, on the platform, the company. Read from the query string;
 * anything that does not parse is ignored. Pages go by id (keyset), newest first.
 */
final class LogFilter
{
    public const PAGE = 50;

    /** Area => [label, action prefixes]. */
    public const AREAS = [
        'access' => ['Sign-in and security', ['access.']],
        'people' => ['People and departments', ['membership.', 'department.', 'account.', 'invitation.']],
        'company' => ['Company and contracts', ['company.', 'contract.', 'workspace.']],
        'log' => ['Log opened and exported', ['activity.']],
        'ai' => ['AI providers, routing and caps', ['ai.']],
        'site' => ['Site connection and catalog', ['connector.', 'catalog.']],
        'knowledge' => ['Knowledge desk', ['knowledge.']],
        'publish' => ['Publishing', ['publish.']],
        'sync' => ['Site sync', ['sync.']],
        'review' => ['Review sessions', ['review.']],
        'tasks' => ['Tasks and the open board', ['task.']],
        'discussion' => ['Discussions', ['discussion.']],
        'rewards' => ['Points and badges', ['rewards.']],
        'ask' => ['Ask', ['ask.']],
        'advisor' => ['Website advisor', ['advisor.']],
        'pilot' => ['Pilot', ['pilot.']],
        'chat' => ['Messages', ['chat.']],
    ];

    private function __construct(
        public readonly ?int $person,
        public readonly ?string $area,
        public readonly ?CarbonImmutable $from,
        public readonly ?CarbonImmutable $to,
        public readonly int|string|null $company,
        public readonly ?int $before,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $id = fn (string $key) => ctype_digit((string) $request->query($key)) && (int) $request->query($key) > 0 ? (int) $request->query($key) : null;
        $day = function (string $key) use ($request): ?CarbonImmutable {
            $value = (string) $request->query($key);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return null;
            }
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

            return $date && $date->format('Y-m-d') === $value ? $date : null;
        };
        $company = $request->query('company') === 'platform' ? 'platform' : $id('company');

        return new self($id('person'), array_key_exists((string) $request->query('area'), self::AREAS) ? $request->query('area') : null,
            $day('from'), $day('to'), $company, $id('before'));
    }

    public function apply(Builder $query): Builder
    {
        return $query
            ->when($this->person, fn ($q, $person) => $q->where('user_id', $person))
            ->when($this->area, fn ($q, $area) => $q->where(function ($q) use ($area) {
                foreach (self::AREAS[$area][1] as $prefix) {
                    $q->orWhere('action', 'like', $prefix.'%');
                }
            }))
            ->when($this->from, fn ($q, $from) => $q->where('created_at', '>=', $from->startOfDay()))
            ->when($this->to, fn ($q, $to) => $q->where('created_at', '<', $to->addDay()->startOfDay()))
            ->when($this->company === 'platform', fn ($q) => $q->whereNull('tenant_id'))
            ->when(is_int($this->company), fn ($q) => $q->where('tenant_id', $this->company));
    }

    /**
     * One page, newest first, and the id to continue from (null on the last page).
     *
     * @return array{0: \Illuminate\Support\Collection<int, ActivityEntry>, 1: ?int}
     */
    public function page(Builder $query): array
    {
        $rows = $this->apply($query)
            ->when($this->before, fn ($q, $before) => $q->where('id', '<', $before))
            ->with(['user', 'tenant'])
            ->orderByDesc('id')
            ->limit(self::PAGE + 1)
            ->get();
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);

        return [$rows, $more ? $rows->last()->id : null];
    }

    /** The filters for links and for the export entry in the log; the page position is left out. */
    public function query(): array
    {
        return array_filter([
            'person' => $this->person,
            'area' => $this->area,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to?->format('Y-m-d'),
            'company' => $this->company,
        ], fn ($value) => $value !== null);
    }

    public function any(): bool
    {
        return $this->query() !== [];
    }

    /** The filtered entries as CSV, written row by row so a long log does not fill memory. */
    public function csv(Builder $query, string $filename): StreamedResponse
    {
        $query = $this->apply($query)->with(['user:id,name,email', 'tenant:id,name']);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'time_utc', 'company', 'person', 'email', 'actor', 'action', 'object', 'object_id', 'before', 'after', 'ip_address', 'device', 'session'], escape: '');
            DB::connection()->disableQueryLog();
            foreach ($query->lazyByIdDesc(500) as $entry) {
                fputcsv($out, array_map(self::cell(...), [
                    $entry->id, $entry->created_at?->format('Y-m-d H:i:s'), $entry->tenant?->name,
                    $entry->user?->name, $entry->user?->email, $entry->actor, $entry->action,
                    $entry->subject_type, $entry->subject_id,
                    $entry->before ? json_encode($entry->before, JSON_UNESCAPED_UNICODE) : null,
                    $entry->after ? json_encode($entry->after, JSON_UNESCAPED_UNICODE) : null,
                    $entry->ip_address, $entry->device ? SecurityController::device($entry->device) : null, $entry->session,
                ]), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** A spreadsheet must not read a value as a formula. */
    private static function cell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
