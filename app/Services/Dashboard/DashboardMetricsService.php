<?php

namespace App\Services\Dashboard;

use App\Email\FollowUps\FollowUpLinker;
use App\Enums\MeetingAttendanceOutcome;
use App\Enums\MlmCommissionStatus;
use App\Enums\MlmCommissionType;
use App\Models\CrmEvent;
use App\Models\Deal;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Models\LeadAgent;
use App\Models\LeadSetting;
use App\Models\LeadSource;
use App\Models\MlmCommission;
use App\Models\PartnerFlag;
use App\Models\Task;
use App\Models\TaskboardColumn;
use App\Services\CrmEventService;
use App\Services\MlmCommissionService;
use App\Support\DashboardDateRange;
use App\Support\FeatureFlags;
use App\Support\PartnerRole;
use App\Support\TaskPresenter;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Query layer behind the v2 dashboards.
 *
 * Every method takes an explicit scope (a user id, or a set of lead_agent ids)
 * rather than reading auth() internally — the same query serves the personal
 * view scoped to one person and the manager view scoped to every active agent,
 * which is what keeps this from becoming four parallel dashboards.
 *
 * Company scoping is automatic via CompanyScope on Lead, Deal, Task and
 * LeadAgent. It is NOT on DealFollowUp or MlmCommission, so anything touching
 * those must constrain by owning user or join through a scoped model.
 *
 * Only metrics the data actually supports are here. Notably absent, and
 * deliberately so: quota/target progress (no targets exist anywhere) and
 * cost-per-lead / channel ROI (no spend data is fed into the CRM).
 */
class DashboardMetricsService
{
    /**
     * Rows shipped per queue bucket. The true totals travel separately in
     * `counts`, so this only bounds the payload, never the numbers on screen.
     */
    private const QUEUE_ROWS = 25;

    /**
     * The date from which lead_follow_up.status is trusted for "was this
     * meeting held". Set to the deploy date of the Mark held button — before
     * it, nothing wrote 'completed' through a working path.
     *
     * Expect the meetings KPI to read low for a few weeks after this date while
     * agents learn the button, and the trend arrow to point down for reasons
     * that are not real. That is the cost of the number becoming true.
     */
    private const STATUS_TRUSTED_FROM = '2026-08-15';

    /**
     * Open referred deals a partner needs before their commission forecast is
     * shown as a number. Below this it is trivially back-derivable to a deal
     * value, which the partner must not see.
     */
    private const FORECAST_MIN_DEALS = 3;

    /**
     * Bounds on the configurable first-contact SLA, in hours. One hour is the
     * tightest that means anything for a human callback; 720 (30 days) is well
     * past the point the metric stops being an SLA. Anything outside falls back
     * to the default rather than being clamped to an edge — an out-of-range
     * value is a mistake, and silently reading it as "1 hour" would flip the
     * whole team red.
     */
    public const SLA_HOURS_MIN = 1;

    public const SLA_HOURS_MAX = 720;

    public const SLA_HOURS_DEFAULT = 24;

    /** Memoised firstContactTrackingSince(); null is a real answer, hence the flag. */
    private ?Carbon $trackingSince = null;

    private bool $trackingSinceResolved = false;

    /**
     * Lead agent ids the manager view covers: every enabled agent whose user
     * account is still active.
     *
     * This is a company-wide coaching surface, not a downline. Hierarchy —
     * parent_agent_id, skip-level reports, "people under you" — belongs on the
     * team view. A manager of agents needs to see everyone who currently has
     * a book, including people who don't report to them.
     *
     * "Active" matches how deal assignment already lists agents: lead_agents
     * status is enabled, and the linked user is active. Disabled agent rows
     * and deactivated employees stay out so the table is people a manager can
     * still coach.
     */
    public function activeAgentIds(): array
    {
        return LeadAgent::query()
            ->where('lead_agents.status', 'enabled')
            ->whereHas('user', fn ($query) => $query->where('users.status', 'active'))
            ->pluck('id')
            ->all();
    }

    // ── Next-step coverage ───────────────────────────────────────

    /**
     * Open records nobody nominated a next step on, leads first.
     *
     * No production caller since the agent view was removed: the personal
     * dashboard counts the same thing through leadsWithoutNextStep() and
     * dealsWithoutNextStep() directly. Kept because NextStepTest pins the
     * "what counts as covered" semantics through this method, and those
     * semantics still ship — deleting it would delete the coverage with it.
     */
    private function recordsWithoutNextStep(int $userId, int $limit = self::QUEUE_ROWS): array
    {
        $leads = $this->leadsWithoutNextStep($userId)
            ->orderBy('leads.created_at')
            ->limit($limit)
            ->get(['leads.id', 'leads.client_name as name', 'leads.created_at'])
            ->map(fn ($row) => [
                'type' => 'lead',
                'id' => (int) $row->id,
                'name' => $row->name,
                'days_open' => (int) Carbon::parse($row->created_at)->diffInDays(now()),
            ]);

        $deals = $this->dealsWithoutNextStep($this->agentIdsForUser($userId))
            ?->orderBy('deals.created_at')
            ->limit($limit)
            ->get(['deals.id', 'deals.name', 'deals.created_at'])
            ->map(fn ($row) => [
                'type' => 'deal',
                'id' => (int) $row->id,
                'name' => $row->name,
                'days_open' => (int) Carbon::parse($row->created_at)->diffInDays(now()),
            ]) ?? collect();

        return $leads->concat($deals)
            ->sortByDesc('days_open')
            ->take($limit)
            ->values()
            ->all();
    }

    private function leadsWithoutNextStep(int $userId)
    {
        return Lead::query()
            ->where('lead_owner', $userId)
            ->whereNull('first_contacted_at')
            ->whereNotExists($this->openNextStepFor('leads.id', Lead::class))
            ->toBase();
    }

    private function dealsWithoutNextStep(array $agentIds)
    {
        if (empty($agentIds)) {
            return null;
        }

        return Deal::query()
            ->whereIn('deals.agent_id', $agentIds)
            ->whereNull('deals.outcome_status')
            ->whereNotExists($this->openNextStepFor('deals.id', Deal::class))
            ->toBase();
    }

    /**
     * Correlated subquery: does this record have an open next-step task?
     *
     * "Open" means not in the done column and not soft-deleted — a completed
     * next step is history, and the record needs a new one.
     */
    private function openNextStepFor(string $column, string $type): callable
    {
        $doneColumnId = TaskboardColumn::completeColumn()?->id;

        return function ($sub) use ($column, $type, $doneColumnId) {
            $sub->selectRaw('1')
                ->from('taskables')
                ->join('tasks', 'tasks.id', '=', 'taskables.task_id')
                ->whereColumn('taskables.taskable_id', $column)
                ->where('taskables.taskable_type', $type)
                ->where('tasks.is_next_step', true)
                ->whereNull('tasks.deleted_at')
                ->when($doneColumnId, fn ($q) => $q->where('tasks.board_column_id', '<>', $doneColumnId));
        };
    }

    /**
     * task id => {type, id, name} for the Lead/Deal a task is attached to.
     *
     * ponytail: two lookups rather than a polymorphic eager-load, because
     * `taskables` is a plain pivot with no Eloquent morph relation defined on
     * Task. Only the first attachment per task is used — the UI groups by one
     * owning record, and multi-attach is rare here.
     */
    private function relatedRecords(array $taskIds): array
    {
        if (empty($taskIds)) {
            return [];
        }

        $links = DB::table('taskables')
            ->whereIn('task_id', $taskIds)
            ->whereIn('taskable_type', [Lead::class, Deal::class])
            ->get(['task_id', 'taskable_type', 'taskable_id']);

        // Name, where the record stands (lifecycle status or deal stage) and the
        // number to call, so a queue row reads like the person it is about.
        $leads = Lead::query()
            ->with('lifecycleStatus:id,key,label,label_color')
            ->whereIn('id', $links->where('taskable_type', Lead::class)->pluck('taskable_id'))
            ->get(['id', 'client_name', 'mobile', 'lead_lifecycle_status_id'])
            ->keyBy('id');
        $deals = Deal::query()
            ->with(['leadStage:id,name,label_color', 'contact:id,client_name,mobile'])
            ->whereIn('id', $links->where('taskable_type', Deal::class)->pluck('taskable_id'))
            ->get(['id', 'name', 'lead_id', 'pipeline_stage_id', 'outcome_status'])
            ->keyBy('id');

        $phone = static function (?Lead $lead): ?string {
            $value = $lead?->mobile_with_phone_code;

            return is_string($value) && $value !== '--' ? $value : null;
        };

        $out = [];

        foreach ($links as $link) {
            if (isset($out[$link->task_id])) {
                continue;
            }

            if ($link->taskable_type === Lead::class) {
                $lead = $leads->get($link->taskable_id);
                if ($lead === null) {
                    continue;
                }
                $out[$link->task_id] = [
                    'type' => 'lead',
                    'id' => (int) $lead->id,
                    'name' => $lead->client_name,
                    'status' => $lead->lifecycleStatus?->label,
                    'status_key' => $lead->lifecycleStatus?->key,
                    'status_color' => $lead->lifecycleStatus?->label_color,
                    'person' => $lead->client_name,
                    'phone' => $phone($lead),
                ];

                continue;
            }

            $deal = $deals->get($link->taskable_id);
            if ($deal === null) {
                continue;
            }
            $out[$link->task_id] = [
                'type' => 'deal',
                'id' => (int) $deal->id,
                'name' => $deal->name,
                'status' => $deal->leadStage?->name,
                'status_color' => $deal->leadStage?->label_color,
                'person' => $deal->contact?->client_name,
                'phone' => $phone($deal->contact),
                // Won or lost: Do next stops asking for a next step on it.
                'outcome' => $deal->outcome_status?->value,
                'lead_id' => $deal->lead_id !== null ? (int) $deal->lead_id : null,
            ];
        }

        return $out;
    }

    /**
     * Rows for the agent workspace's Tasks list: the queue's row shape (the
     * task as its modal opens it, how late it is, and the lead or deal it
     * hangs off) for tasks the caller loaded with TaskPresenter::RELATIONS
     * and COUNTS.
     *
     * @return array<int, array<string, mixed>>
     */
    public function presentTasks(Collection $tasks): array
    {
        return $this->presentQueueTasks($tasks, true);
    }

    /**
     * The deal or lead a meeting is on, in relatedRecords()' shape, so Do next
     * can tell whether it still wants a next step (an open deal, a lead not
     * yet qualified) and link the new one to the same record.
     *
     * @return array<string, mixed>|null
     */
    private function meetingRecord(DealFollowUp $followUp): ?array
    {
        $deal = $followUp->deal;
        if ($deal !== null) {
            return [
                'type' => 'deal',
                'id' => (int) $deal->id,
                'name' => $deal->name,
                'status' => $deal->leadStage?->name,
                'status_color' => $deal->leadStage?->label_color,
                'person' => $deal->contact?->client_name,
                'outcome' => $deal->outcome_status?->value,
                'lead_id' => $deal->lead_id !== null ? (int) $deal->lead_id : null,
            ];
        }

        $lead = $followUp->lead;
        if ($lead === null) {
            return null;
        }

        return [
            'type' => 'lead',
            'id' => (int) $lead->id,
            'name' => $lead->client_name,
            'status' => $lead->lifecycleStatus?->label,
            'status_key' => $lead->lifecycleStatus?->key,
            'status_color' => $lead->lifecycleStatus?->label_color,
            'person' => $lead->client_name,
        ];
    }

    /** Base query shared by the agenda panels — only the date window differs. */
    private function followUpQuery(int $userId)
    {
        return DealFollowUp::query()
            ->visibleToUser($userId)
            ->where('status', '<>', 'cancelled')
            ->with([
                // lead_id is the FK for deal.contact (Lead) — phone fields feed
                // the meeting modal's Call / Copy CTAs for phone meetings.
                'deal:id,name,lead_id,pipeline_stage_id,outcome_status',
                'deal.leadStage:id,name,label_color',
                'deal.contact:id,client_name,mobile,cell,office',
                'lead:id,client_name,mobile,cell,office,lead_lifecycle_status_id',
                // Where the person stands, for Do next after the meeting is held.
                'lead.lifecycleStatus:id,key,label,label_color',
                'meetingType',
                'meetingSummary',
                'addedBy:id,name,image',
                // The agenda's next meeting names its host under "Who joins".
                'host:id,name',
            ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function mapFollowUps(Collection $followUps): array
    {
        DealFollowUp::attachParticipantUsers($followUps);

        return $followUps
            ->map(fn (DealFollowUp $followUp) => $followUp->toArray() + [
                'title' => $followUp->deal?->name
                    ?? $followUp->lead?->client_name
                    ?? 'Meeting',
                'subtitle' => $followUp->lead?->client_name,
                'type' => $followUp->meetingType?->name,
                // Who the meeting is with, and the deal's pipeline stage, for
                // the agent workspace's "Type · Person" and "Deal · stage" lines.
                'person' => $followUp->lead?->client_name ?? $followUp->deal?->contact?->client_name,
                'deal_stage' => $followUp->deal?->leadStage?->name,
                // The deal or lead it is on, in the task rows' shape (Do next).
                'related' => $this->meetingRecord($followUp),
                // Named _label, not `location`: the model's own `location` is the
                // raw platform slug (office / zoom / free text) that
                // meetingListAdapter.getPlatformMeta() switches on. Overwriting
                // it with a display string renders every meeting as "Physical".
                'location_label' => $followUp->location ?: ($followUp->meeting_link ? 'Online' : null),
                'at' => $followUp->next_follow_up_date?->toIso8601String(),
                'duration' => $followUp->getEffectiveDuration(),
            ])
            ->all();
    }

    // ── Personal dashboard ─────────────────────────────────────────

    /**
     * How far ahead the personal dashboard looks, in days.
     *
     * One window for the whole page rather than a Today/This week toggle. The
     * queue is a list of work, and a task due the day after tomorrow needs the
     * same glance as one due tonight — splitting them behind a switch hid half
     * the answer and made every panel take a scope argument it barely used.
     *
     * Also the bound that keeps these queries honest: without it the queue
     * scans every task the user can see, and a lead assigned a year ago is not
     * something a dashboard should be paging in.
     */
    public const PERSONAL_WINDOW_DAYS = 7;

    /**
     * The signal queue: overdue tasks plus everything falling due inside the
     * window, each carrying the CRM record it hangs off.
     *
     * Rows carry `days_overdue` and `related` (the lead/deal the task hangs
     * off) either way. Behind crm.tasks-workspace-redesign, the row is also
     * run through TaskPresenter::present() — the same shape every other
     * surface (Tasks page, Deal/Lead workspace tabs) already opens in the
     * redesigned task modals — merged with those two extra fields, so this
     * queue's rows can open there too without a second fetch. Off, it's the
     * older toFrontendArray() shape the classic TaskDetailModal expects.
     *
     * Bucketing into overdue / due today / later is left to the client: it is
     * a pure function of due_date, and splitting here would ship three arrays
     * that have to be re-merged to sort.
     *
     * `counts` are the true totals and `tasks` is capped — an employee with 60
     * overdue tasks must be told 60, not the 25 rows we chose to send.
     * `uncovered` is the footer line: open records nobody nominated a next
     * step on, which is why they never earn a row of their own.
     */
    public function personalQueue(int $userId, int $limit = self::QUEUE_ROWS): array
    {
        $today = now()->startOfDay();
        $endOfToday = now()->endOfDay();
        $until = now()->addDays(self::PERSONAL_WINDOW_DAYS)->endOfDay();
        $useRedesignedTasks = FeatureFlags::enabled('crm.tasks-workspace-redesign');

        $pending = fn () => Task::query()
            ->pending()
            ->visibleToUser($userId)
            ->whereNotNull('due_date');

        $tasksQuery = $pending()
            ->where('due_date', '<=', $until)
            ->with($useRedesignedTasks ? TaskPresenter::RELATIONS : ['users:id,name,image', 'boardColumn:id,slug,column_name', 'category:id,category_name,action'])
            ->orderBy('due_date')
            ->limit($limit);

        if ($useRedesignedTasks) {
            $tasksQuery->withCount(TaskPresenter::COUNTS);
        }

        $tasks = $tasksQuery->get();

        // One aggregate query instead of three separate counts — same
        // `pending()` base, only the due_date bucket differs.
        $dueCounts = $pending()
            ->toBase()
            ->selectRaw(
                'SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END) as overdue,
                 SUM(CASE WHEN due_date BETWEEN ? AND ? THEN 1 ELSE 0 END) as today,
                 SUM(CASE WHEN due_date BETWEEN ? AND ? THEN 1 ELSE 0 END) as later',
                [$today, $today, $endOfToday, now()->addDay()->startOfDay(), $until]
            )
            ->first();

        return [
            'tasks' => $this->presentQueueTasks($tasks, $useRedesignedTasks),
            'counts' => [
                // Overdue is deliberately unbounded below: something six months
                // late is the most urgent row on the page, not the least.
                'overdue' => (int) ($dueCounts->overdue ?? 0),
                'today' => (int) ($dueCounts->today ?? 0),
                'later' => (int) ($dueCounts->later ?? 0),
            ],
            'uncovered' => [
                'leads' => $this->leadsWithoutNextStep($userId)->count(),
                'deals' => $this->dealsWithoutNextStep($this->agentIdsForUser($userId))?->count() ?? 0,
            ],
        ];
    }

    /**
     * The user's pending tasks due inside [$from, $to], in the queue's row
     * shape and due-date order. Today in the agent workspace uses it for the
     * day's timed tasks: those must not depend on the queue's row cap, which
     * a long overdue backlog fills before today is reached.
     *
     * @return array<int, array<string, mixed>>
     */
    public function personalTasksBetween(int $userId, CarbonInterface $from, CarbonInterface $to, int $limit = 50): array
    {
        $useRedesignedTasks = FeatureFlags::enabled('crm.tasks-workspace-redesign');

        $query = Task::query()
            ->pending()
            ->visibleToUser($userId)
            ->whereBetween('due_date', $this->storageWindow($from, $to))
            ->with($useRedesignedTasks ? TaskPresenter::RELATIONS : ['users:id,name,image', 'boardColumn:id,slug,column_name', 'category:id,category_name,action'])
            ->orderBy('due_date')
            ->limit($limit);

        if ($useRedesignedTasks) {
            $query->withCount(TaskPresenter::COUNTS);
        }

        return $this->presentQueueTasks($query->get(), $useRedesignedTasks);
    }

    /**
     * Bounds for a whereBetween on a stored instant. The query builder writes
     * a Carbon out in its own zone, so a window built in the viewer's zone
     * (their "today") is moved into the app's zone first.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    private function storageWindow(CarbonInterface $from, CarbonInterface $to): array
    {
        $zone = config('app.timezone');

        return [$from->copy()->setTimezone($zone), $to->copy()->setTimezone($zone)];
    }

    /**
     * Queue rows: the task in the shape its modal opens, plus how late it is
     * and the lead or deal it hangs off.
     *
     * The email each task came from is looked up for all rows at once first;
     * both row shapes otherwise ask for it one task at a time (two queries per
     * row).
     *
     * @return array<int, array<string, mixed>>
     */
    private function presentQueueTasks(Collection $tasks, bool $useRedesignedTasks): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        $today = now()->startOfDay();
        $related = $this->relatedRecords($tasks->pluck('id')->all());
        app(FollowUpLinker::class)->decorateSourceUuids($tasks);

        return $tasks
            ->map(function (Task $task) use ($related, $today, $useRedesignedTasks) {
                $due = Carbon::parse($task->due_date)->startOfDay();
                $base = $useRedesignedTasks ? TaskPresenter::present($task) : $task->toFrontendArray();

                return $base + [
                    'days_overdue' => $due->lessThan($today) ? (int) $today->diffInDays($due) : 0,
                    'related' => $related[$task->id] ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Open deals grouped by pipeline — count, value and how many have gone
     * untouched for a week.
     *
     * Grouped by pipeline, never by stage: the pipelines carry different stage
     * sets with no shared ordinal, so a single
     * cross-pipeline funnel would stack unlike things.
     *
     * Value stays split by currency inside each pipeline for the same reason
     * pipelineValueByCurrency() splits it — the stored exchange rates are
     * unmaintained, so one rolled-up total would look authoritative and be
     * wrong. Totals are ordered company-default-currency-first (see
     * mergeTotals()) rather than by amount, since amounts in different
     * currencies aren't comparable.
     *
     * "Idle" is deals.updated_at, not a stalled-stage rule: stalled-ness reads
     * pipeline_stages.target_duration_days, which is NULL on every stage today.
     */
    public function openDealsByPipeline(int $userId, int $idleDays = 7): array
    {
        $agentIds = $this->agentIdsForUser($userId);

        if (empty($agentIds)) {
            return [];
        }

        $rows = Deal::query()
            ->join('lead_pipelines', 'lead_pipelines.id', '=', 'deals.lead_pipeline_id')
            ->leftJoin('currencies', 'currencies.id', '=', 'deals.currency_id')
            ->whereNull('deals.outcome_status')
            ->whereIn('deals.agent_id', $agentIds)
            ->groupBy('lead_pipelines.id', 'lead_pipelines.name', 'currencies.currency_code')
            ->toBase()
            ->selectRaw('lead_pipelines.id, lead_pipelines.name, currencies.currency_code')
            ->selectRaw('COUNT(deals.id) as deal_count')
            ->selectRaw('COALESCE(SUM(deals.value), 0) as total')
            ->selectRaw(
                'SUM(CASE WHEN deals.updated_at < ? THEN 1 ELSE 0 END) as idle_count',
                [now()->subDays($idleDays)]
            )
            ->get();

        $pipelines = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;

            $pipelines[$id] ??= [
                'id' => $id,
                'name' => $row->name,
                'deal_count' => 0,
                'idle_count' => 0,
                'totals' => [],
            ];

            // Counts always accrue; only the money needs a currency to label
            // it. A deal with no currency still exists and is still open.
            $pipelines[$id]['deal_count'] += (int) $row->deal_count;
            $pipelines[$id]['idle_count'] += (int) $row->idle_count;

            $currency = $this->currencyCode($row->currency_code);

            if ($currency !== null) {
                $pipelines[$id]['totals'][] = [
                    'currency' => $currency,
                    'total' => (float) $row->total,
                ];
            }
        }

        return collect($pipelines)
            ->map(function (array $pipeline) {
                $pipeline['totals'] = $this->mergeTotals($pipeline['totals']);

                return $pipeline;
            })
            // Ranked by deal count — currency-agnostic, unlike totals, which
            // can't be compared across pipelines quoted in different
            // currencies without a rate. The dashboard bar mirrors this order.
            ->sortByDesc(fn (array $pipeline) => $pipeline['deal_count'])
            ->values()
            ->all();
    }

    /**
     * A usable currency code, or null.
     *
     * Falls back to the company's own default when a record carries none —
     * most deals are quoted in it, so labelling those totals with it is far
     * closer to the truth than the literal string "unknown", which is not a
     * currency and renders as one. Null when the company has no default
     * either, and the caller then shows the count without a value rather than
     * putting a number on screen it cannot name.
     */
    private function currencyCode(?string $code): ?string
    {
        return $code ?: $this->defaultCurrencyCode();
    }

    /** Memoised: company() is session-cached but the relation is not. */
    private ?string $defaultCurrency = null;

    private bool $defaultCurrencyResolved = false;

    private function defaultCurrencyCode(): ?string
    {
        if (! $this->defaultCurrencyResolved) {
            $this->defaultCurrencyResolved = true;
            // company() is false, not null, outside a request (queues, tests).
            $company = company();
            $this->defaultCurrency = is_object($company) ? $company->currency?->currency_code : null;
        }

        return $this->defaultCurrency;
    }

    /**
     * Fold per-currency rows into one entry each, company default currency
     * first (the one the UI should lead with), the rest alphabetical.
     *
     * Needed because currencyCode() maps NULL onto the company default, so two
     * SQL groups — "EUR" and "no currency" — can arrive as the same currency
     * and would otherwise render as two EUR lines.
     *
     * Deliberately not ordered by amount: totals in different currencies
     * aren't comparable without an exchange rate, and the stored rates are
     * unmaintained (see this method's callers), so ranking by raw total would
     * silently pick whichever currency happens to have the largest number.
     *
     * @param  array<int, array{currency: string, total: float}>  $totals
     * @return array<int, array{currency: string, total: float}>
     */
    private function mergeTotals(array $totals): array
    {
        $merged = [];

        foreach ($totals as $row) {
            $merged[$row['currency']] = ($merged[$row['currency']] ?? 0) + $row['total'];
        }

        $default = $this->defaultCurrencyCode();

        uksort($merged, function (string $a, string $b) use ($default) {
            if ($a === $default) {
                return -1;
            }
            if ($b === $default) {
                return 1;
            }

            return $a <=> $b;
        });

        return array_map(
            fn ($currency, $total) => ['currency' => $currency, 'total' => (float) $total],
            array_keys($merged),
            $merged
        );
    }

    /**
     * The stat strip: leads just in, and the shape of the week ahead.
     *
     * Leads look back over the window (what arrived), meetings look both ways
     * — attended/missed behind, upcoming ahead — the two tiles answer
     * different questions and a single direction would make one of them
     * meaningless.
     *
     * There is no target anywhere. Nothing in this schema stores a quota, so
     * one would have to be invented, and a fabricated number on a landing page
     * is worse than a missing one. The deals tile is derived client-side from
     * openDealsByPipeline() rather than re-queried here.
     */
    public function personalStats(int $userId): array
    {
        $since = now()->subDays(self::PERSONAL_WINDOW_DAYS);
        $until = now()->addDays(self::PERSONAL_WINDOW_DAYS)->endOfDay();

        $ownedLeads = fn () => Lead::query()->where('lead_owner', $userId);

        // One aggregate query instead of three — same owned-leads base, only
        // the bucket condition differs.
        $leadCounts = $ownedLeads()
            ->toBase()
            ->selectRaw(
                'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as new,
                 SUM(CASE WHEN first_contacted_at >= ? THEN 1 ELSE 0 END) as contacted,
                 SUM(CASE WHEN first_contacted_at IS NULL THEN 1 ELSE 0 END) as uncontacted',
                [$since, $since]
            )
            ->first();

        // Upcoming counts what's booked ahead; attended/missed reads the
        // outcome an agent already logged behind (see MeetingAttendanceOutcome
        // and the meeting modal's "Log attendance" action) — never inferred from
        // whether a meeting is merely in the past, since a meeting with no
        // outcome logged yet is unknown, not missed.
        $meetingCounts = $this->followUpQuery($userId)
            ->toBase()
            ->selectRaw(
                'SUM(CASE WHEN next_follow_up_date BETWEEN ? AND ? THEN 1 ELSE 0 END) as upcoming,
                 SUM(CASE WHEN attendance_outcome = ? AND next_follow_up_date BETWEEN ? AND ? THEN 1 ELSE 0 END) as attended,
                 SUM(CASE WHEN attendance_outcome = ? AND next_follow_up_date BETWEEN ? AND ? THEN 1 ELSE 0 END) as missed',
                [
                    now(), $until,
                    MeetingAttendanceOutcome::Attended->value, $since, now(),
                    MeetingAttendanceOutcome::NoShow->value, $since, now(),
                ]
            )
            ->first();

        return [
            'leads' => [
                'new' => (int) ($leadCounts->new ?? 0),
                'contacted' => (int) ($leadCounts->contacted ?? 0),
                // Not windowed: an uncontacted lead from last month is still
                // uncontacted today, and that is the number worth acting on.
                'uncontacted' => (int) ($leadCounts->uncontacted ?? 0),
            ],
            'meetings' => [
                'upcoming' => (int) ($meetingCounts->upcoming ?? 0),
                'attended' => (int) ($meetingCounts->attended ?? 0),
                'missed' => (int) ($meetingCounts->missed ?? 0),
            ],
        ];
    }

    /**
     * The agenda rail: meetings still ahead of the clock, inside the window.
     *
     * Strictly future. An agenda answers "what is coming", so a meeting that
     * started an hour ago belongs in the queue as a task or in the timeline as
     * history, not at the top of the list of what is next.
     */
    public function upcomingMeetings(int $userId, int $limit = 12): array
    {
        return $this->meetingsBetween(
            $userId,
            now(),
            now()->addDays(self::PERSONAL_WINDOW_DAYS)->endOfDay(),
            $limit
        );
    }

    /** One meeting the person may see, in the shape the agenda rows carry; null if not theirs to see. */
    public function meetingById(int $userId, int $id): ?array
    {
        $followUp = $this->followUpQuery($userId)->whereKey($id)->first();

        return $followUp ? $this->mapFollowUps(collect([$followUp]))[0] : null;
    }

    /**
     * The user's meetings starting inside [$from, $to], earliest first, in the
     * agenda's row shape. Held and still-open meetings both count; cancelled
     * ones never do (see followUpQuery()).
     *
     * @return array<int, array<string, mixed>>
     */
    public function meetingsBetween(int $userId, CarbonInterface $from, CarbonInterface $to, int $limit = 50): array
    {
        $followUps = $this->followUpQuery($userId)
            ->whereBetween('next_follow_up_date', $this->storageWindow($from, $to))
            ->orderBy('next_follow_up_date')
            ->limit($limit)
            ->get();

        return $this->mapFollowUps($followUps);
    }

    /**
     * Commission this person has earned, for agents only.
     *
     * Returns null when the account has no lead_agent record — that is not an
     * error, it is most employees, and the caller drops the tile rather than
     * rendering a zero that reads as "you earned nothing". Also null when the
     * company has no default currency configured — there is then no currency
     * to label a figure with.
     *
     * `earned` is paid commission stamped inside the month; `pending` is what
     * is booked but not yet paid. Unlike deal value, commission amounts are
     * always reported in the company's own currency, never split or summed
     * across currencies — mlm_commissions carries no currency of its own, and
     * every commission an agent is paid is paid in the company's currency
     * regardless of what currency the underlying deal was quoted in.
     *
     * System-type legs (the house's retained cut, MlmCommissionType::System)
     * are excluded — they were never this agent's to begin with, matching
     * every other commission query in the app (MlmAgentController,
     * MlmAdminController, MlmCommissionService).
     */
    public function commissionSummary(int $userId): ?array
    {
        $agentId = LeadAgent::where('user_id', $userId)->value('id');

        if (is_null($agentId)) {
            return null;
        }

        $currency = $this->defaultCurrencyCode();

        if ($currency === null) {
            return null;
        }

        $currentStart = now()->startOfMonth();
        $currentEnd = now()->endOfMonth();
        $previousStart = now()->subMonthNoOverflow()->startOfMonth();
        $previousEnd = now()->subMonthNoOverflow()->endOfMonth();

        // One query computing all three figures at once, instead of running
        // the same filter three times with a different status/date clause.
        $totals = MlmCommission::query()
            ->where('agent_id', $agentId)
            ->where('type', '!=', MlmCommissionType::System->value)
            ->toBase()
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND paid_at BETWEEN ? AND ? THEN amount ELSE 0 END) as earned',
                [MlmCommissionStatus::Paid->value, $currentStart, $currentEnd]
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND paid_at BETWEEN ? AND ? THEN amount ELSE 0 END) as previous',
                [MlmCommissionStatus::Paid->value, $previousStart, $previousEnd]
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? THEN amount ELSE 0 END) as pending',
                [MlmCommissionStatus::Pending->value]
            )
            ->first();

        // A single-entry array per bucket (empty when zero) so the frontend's
        // CurrencyTotal[] shape — built for deal value's real currency
        // splits — doesn't need a second shape just for this one caller.
        $bucket = fn (string $field) => (float) ($totals->{$field} ?? 0) != 0.0
            ? [['currency' => $currency, 'total' => (float) $totals->{$field}]]
            : [];

        return [
            'earned' => $bucket('earned'),
            'previous' => $bucket('previous'),
            'pending' => $bucket('pending'),
        ];
    }

    /**
     * The user's own recent activity, from the shared CRM Event Engine —
     * every event `user_id` recorded, newest first.
     *
     * Rows carry CrmEvent::toTimelineArray()'s shape plus the name of the
     * record the event happened on. The event itself stores only model_type
     * and model_id, and "note added" without saying on what is not activity
     * anyone can read.
     */
    public function recentActivity(int $userId, int $companyId, CrmEventService $events, int $limit = 10): array
    {
        $paginated = $events->query([
            'company_id' => $companyId,
            'user_id' => $userId,
            'per_page' => $limit,
        ]);

        $rows = collect($paginated->items())
            ->map(fn (CrmEvent $event) => $event->toTimelineArray())
            ->all();

        $names = $this->activityRecordNames($rows);

        return array_map(
            fn (array $row) => $row + [
                'record' => $names["{$row['model_type']}:{$row['model_id']}"] ?? null,
            ],
            $rows
        );
    }

    /**
     * "App\Models\Deal:12" => {type, id, name}, for the activity feed.
     *
     * Two lookups rather than a polymorphic eager-load, matching
     * relatedRecords() — model_type/model_id is a plain pair on crm_events with
     * no morph relation defined, and only Lead and Deal have a name worth
     * showing on a personal feed.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, array{type: string, id: int, name: string}>
     */
    private function activityRecordNames(array $rows): array
    {
        $idsByType = [];

        foreach ($rows as $row) {
            if (in_array($row['model_type'], [Lead::class, Deal::class], true) && $row['model_id']) {
                $idsByType[$row['model_type']][] = (int) $row['model_id'];
            }
        }

        $out = [];

        foreach ([Lead::class => 'client_name', Deal::class => 'name'] as $model => $column) {
            $ids = array_unique($idsByType[$model] ?? []);

            if (empty($ids)) {
                continue;
            }

            foreach ($model::whereIn('id', $ids)->pluck($column, 'id') as $id => $name) {
                $out["{$model}:{$id}"] = [
                    'type' => $model === Lead::class ? 'lead' : 'deal',
                    'id' => (int) $id,
                    'name' => $name,
                ];
            }
        }

        return $out;
    }

    // ── Manager view ─────────────────────────────────────────────

    /**
     * The five headline numbers, each against the equivalent previous window.
     *
     * Every metric is a count of something stamped in the database — there is
     * deliberately no revenue, quota or cost tile, because none of those exist
     * to count.
     *
     * @return array{sla_hours: int, newLeads: array, contactedInSla: array, meetings: array, dealsCreated: array, dealsWon: array}
     */
    public function teamKpis(array $agentIds, int $days = 30): array
    {
        $ownerIds = $this->ownerIdsFor($agentIds);
        $start = now()->subDays($days)->startOfDay();
        $prevStart = now()->subDays($days * 2)->startOfDay();
        $slaHours = $this->slaHours();

        $leadsByDay = $this->countByDay(
            Lead::query()->whereIn('lead_owner', $ownerIds ?: [0]),
            'leads.created_at',
            $prevStart
        );

        // Leads created before first-contact tracking began could never have been
        // stamped, so counting them as misses reports a team failure that never
        // happened — visible the moment a 365-day window reaches past the
        // cutover. They come out of both halves of the rate, but deliberately
        // not out of newLeads above, which is a plain total.
        $trackingSince = $this->firstContactTrackingSince();

        $slaCohort = fn () => Lead::query()
            ->whereIn('lead_owner', $ownerIds ?: [0])
            ->when($trackingSince, fn ($query, $since) => $query->where('leads.created_at', '>=', $since));

        $judgeableSlaCohort = fn () => $this->applySlaJudgeableScope($slaCohort(), $slaHours);

        $slaEligibleByDay = $this->countByDay($judgeableSlaCohort(), 'leads.created_at', $prevStart);

        // Contacted-within-SLA is measured on the lead's own creation day, so a
        // lead created on day 1 and answered on day 3 counts as a day-1 miss —
        // that is what makes the rate comparable between windows.
        $contactedByDay = $this->countByDay(
            $judgeableSlaCohort()
                ->whereNotNull('first_contacted_at')
                ->whereRaw("first_contacted_at <= DATE_ADD(leads.created_at, INTERVAL {$slaHours} HOUR)"),
            'leads.created_at',
            $prevStart
        );

        $meetingsByDay = $this->countByDay(
            self::heldMeetings()->whereIn('lead_follow_up.added_by', $ownerIds ?: [0]),
            'lead_follow_up.next_follow_up_date',
            $prevStart
        );

        $dealsByDay = $this->countByDay(
            Deal::query()->whereIn('deals.agent_id', $agentIds ?: [0]),
            'deals.created_at',
            $prevStart
        );

        $wonByDay = $this->countByDay(
            Deal::query()
                ->whereIn('deals.agent_id', $agentIds ?: [0])
                ->where('deals.outcome_status', 'won'),
            'COALESCE(deals.won_at, deals.updated_at)',
            $prevStart
        );

        $leads = $this->series($leadsByDay, $start, $prevStart, $days);
        $slaEligible = $this->series($slaEligibleByDay, $start, $prevStart, $days);
        $contacted = $this->series($contactedByDay, $start, $prevStart, $days);

        $rate = fn (float $part, float $whole) => $whole > 0 ? round($part / $whole * 100, 1) : null;

        return [
            'sla_hours' => $slaHours,
            'newLeads' => $leads + ['note' => null],
            'contactedInSla' => [
                'value' => $rate($contacted['value'], $slaEligible['value']),
                'previous' => $rate($contacted['previous'], $slaEligible['previous']),
                'spark' => array_map(
                    fn ($part, $whole) => $whole > 0 ? round($part / $whole * 100) : 0,
                    $contacted['spark'],
                    $slaEligible['spark']
                ),
                'unit' => '%',
                'note' => (int) ($slaEligible['value'] - $contacted['value'])." missed the {$slaHours}h SLA",
            ],
            'meetings' => $this->series($meetingsByDay, $start, $prevStart, $days)
                + ['note' => $this->meetingsHeldNote()],
            'dealsCreated' => $this->series($dealsByDay, $start, $prevStart, $days) + ['note' => null],
            'dealsWon' => $this->series($wonByDay, $start, $prevStart, $days) + ['note' => null],
        ];
    }

    /**
     * The lifecycle funnel: created → contacted → met → deal → won.
     *
     * Deliberately not the pipeline-stage funnel. Stage transitions live in
     * `deal_histories` but are barely written (a handful of `stage-updated`
     * rows across the whole database), so per-stage timing would be fabricated.
     * These five steps each rest on a timestamp that is actually populated.
     *
     * ponytail: one query over the cohort with correlated subqueries, medians
     * computed in PHP. Fine for a 30–90 day window; if a window ever returns
     * six figures of leads, move the aggregation into SQL.
     */
    public function lifecycleFunnel(array $agentIds, int $days = 90): array
    {
        $ownerIds = $this->ownerIdsFor($agentIds);

        $from = now()->subDays($days)->startOfDay();

        $cohort = Lead::query()
            ->whereIn('lead_owner', $ownerIds ?: [0])
            ->where('leads.created_at', '>=', $from)
            ->toBase()
            ->get([
                'leads.id',
                'leads.created_at',
                'leads.first_contacted_at',
                DB::raw($this->firstMeetingSubquery().' as met_at'),
                DB::raw('(SELECT MIN(d.created_at) FROM deals d WHERE d.lead_id = leads.id) as deal_at'),
                DB::raw("(SELECT MIN(COALESCE(d.won_at, d.updated_at)) FROM deals d WHERE d.lead_id = leads.id AND d.outcome_status = 'won') as won_at"),
            ]);

        $steps = [
            ['key' => 'created', 'label' => 'Lead created', 'from' => 'created_at', 'to' => 'first_contacted_at', 'drop' => 'never contacted'],
            ['key' => 'contacted', 'label' => 'Contacted', 'from' => 'first_contacted_at', 'to' => 'met_at', 'drop' => 'contacted leads never met'],
            ['key' => 'met', 'label' => 'Meeting held', 'from' => 'met_at', 'to' => 'deal_at', 'drop' => 'meetings produced no deal'],
            ['key' => 'deal', 'label' => 'Deal created', 'from' => 'deal_at', 'to' => 'won_at', 'drop' => 'deals not won'],
            ['key' => 'won', 'label' => 'Deal won', 'from' => 'won_at', 'to' => null, 'drop' => null],
        ];

        $rows = [];

        foreach ($steps as $step) {
            $reached = $cohort->filter(fn ($lead) => $lead->{$step['from']} !== null);
            $count = $reached->count();

            $next = $step['to']
                ? $reached->filter(fn ($lead) => $lead->{$step['to']} !== null)
                : collect();

            $gaps = $step['to']
                ? $next->map(fn ($lead) => Carbon::parse($lead->{$step['from']})
                    ->diffInHours(Carbon::parse($lead->{$step['to']})) / 24)->all()
                : [];

            $median = $this->median($gaps);

            $rows[] = [
                'key' => $step['key'],
                'label' => $step['label'],
                'count' => $count,
                'to_next' => $step['to'] && $count > 0 ? round($next->count() / $count * 100) : null,
                'median_days' => $median === null ? null : round($median, 1),
                'dropped' => $step['to'] ? $count - $next->count() : null,
                'drop_label' => $step['drop'],
            ];
        }

        return [
            'days' => $days,
            // The list-page date filter is a closed range; 23:59:59 keeps
            // leads created today inside the same window the funnel counted.
            'from' => $from->toDateString(),
            'to' => now()->toDateString(),
            'steps' => $rows,
        ];
    }

    /**
     * How long first contact actually takes, as a distribution rather than a mean.
     *
     * A mean hides the shape that matters: most leads answered quickly plus a
     * handful never picked up reads identically to a uniformly slow team.
     */
    public function responseDistribution(array $agentIds, int $days = 30): array
    {
        $slaHours = $this->slaHours();
        $slaMinutes = $slaHours * 60;

        $ownerIds = $this->ownerIdsFor($agentIds);
        $since = now()->subDays($days)->startOfDay();

        $minutes = Lead::query()
            ->whereIn('lead_owner', $ownerIds ?: [0])
            ->whereNotNull('first_contacted_at')
            ->where('leads.created_at', '>=', $since)
            ->toBase()
            ->selectRaw('TIMESTAMPDIFF(MINUTE, leads.created_at, leads.first_contacted_at) as m')
            ->pluck('m')
            ->map(fn ($m) => max(0, (int) $m))
            ->all();

        $worstOpen = Lead::query()
            ->whereIn('lead_owner', $ownerIds ?: [0])
            ->whereNull('first_contacted_at')
            ->where('leads.created_at', '>=', $since)
            ->min('leads.created_at');

        $buckets = [
            ['label' => '<1h', 'max' => 60],
            ['label' => '1-4h', 'max' => 240],
            ['label' => '4-24h', 'max' => 1440],
            ['label' => '1-3d', 'max' => 4320],
            ['label' => '3d+', 'max' => null],
        ];

        $counts = array_map(
            fn ($bucket, $index) => [
                'label' => $bucket['label'],
                'count' => count(array_filter($minutes, function ($m) use ($buckets, $index, $bucket) {
                    $floor = $index === 0 ? -1 : $buckets[$index - 1]['max'];

                    return $m > $floor && ($bucket['max'] === null || $m <= $bucket['max']);
                })),
                'severity' => $this->responseBucketSeverity(
                    $index === 0 ? 0 : (int) $buckets[$index - 1]['max'],
                    $bucket['max'] === null ? null : (int) $bucket['max'],
                    $slaMinutes
                ),
            ],
            $buckets,
            array_keys($buckets)
        );

        return [
            'sla_hours' => $slaHours,
            'total' => count($minutes),
            'buckets' => $counts,
            'median_minutes' => ($median = $this->median($minutes)) === null ? null : (int) round($median),
            'p90_minutes' => ($p90 = $this->percentile($minutes, 90)) === null ? null : (int) round($p90),
            'worst_open_hours' => $worstOpen
                ? (int) Carbon::parse($worstOpen)->diffInHours(now())
                : null,
        ];
    }

    /**
     * Sources ranked by what they actually produce, not just how loud they are.
     *
     * Still no cost column: no spend data reaches the CRM for any channel, so
     * cost-per-lead here would imply a parity between sources that isn't real.
     */
    public function sourceQuality(array $agentIds = [], int $days = 90, ?DashboardDateRange $range = null): array
    {
        $ownerIds = $this->ownerIdsFor($agentIds);
        // With a range, its own bounds: a custom window that ended in the past
        // (or YTD) must not reach up to today. Without one, the rolling
        // $days-back reading the manager view has always used.
        $since = $range?->from ?? now()->subDays($days)->startOfDay();
        $until = $range?->to;

        return LeadSource::query()
            ->leftJoin('leads', function ($join) use ($ownerIds, $since, $until, $agentIds) {
                $join->on('leads.source_id', '=', 'lead_sources.id')
                    ->whereNull('leads.deleted_at')
                    ->where('leads.created_at', '>=', $since);

                if ($until) {
                    $join->where('leads.created_at', '<=', $until);
                }

                if (! empty($agentIds)) {
                    $join->whereIn('leads.lead_owner', $ownerIds ?: [0]);
                }
            })
            ->groupBy('lead_sources.id', 'lead_sources.type')
            ->orderByDesc('total')
            ->toBase()
            ->get([
                'lead_sources.id',
                'lead_sources.type as name',
                DB::raw('COUNT(leads.id) as total'),
                DB::raw('SUM(leads.first_contacted_at IS NOT NULL) as contacted'),
                DB::raw("SUM(EXISTS(SELECT 1 FROM deals d WHERE d.lead_id = leads.id AND d.outcome_status = 'won')) as won"),
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'count' => (int) $row->total,
                'contacted' => (int) $row->contacted,
                'won' => (int) $row->won,
            ])
            ->all();
    }

    /**
     * Median days a deal spends in each stage, keyed by stage id.
     *
     * crm_events is the only stage-change record that is actually written:
     * deal_histories holds a couple of rows database-wide, because the paths
     * that move stages either use saveQuietly(), mass-update past the observer,
     * or used to throw on a null user. Three writers emit deal_stage_changed
     * with different metadata key names, but all three write from_stage_id and
     * to_stage_id, and only the ids are read here — so the whole divergence
     * collapses to one (int) cast.
     *
     * Closed dwells (event → next event) and open dwells (stage_entered_at →
     * now) are reported separately and never mixed. An open dwell is
     * right-censored: folding it in drags every figure down by exactly the
     * amount that makes a slow stage look fast.
     *
     * ponytail: the event set is loaded into PHP (~150 rows today) and the
     * arithmetic done there. Move it into SQL past a few tens of thousands.
     *
     * @return array<int, array{median_days: float|null, samples: int, open_count: int, open_median_days: float|null}>
     */
    public function medianDaysInStage(array $agentIds, ?int $pipelineId = null): array
    {
        $dealIds = Deal::query()
            ->when(! empty($agentIds), fn ($q) => $q->whereIn('deals.agent_id', $agentIds))
            ->when($pipelineId, fn ($q) => $q->where('deals.lead_pipeline_id', $pipelineId))
            ->toBase()
            ->pluck('deals.id');

        if ($dealIds->isEmpty()) {
            return [];
        }

        $dwellDays = [];

        // ── Closed dwells, from consecutive stage-change events ──────
        $events = DB::table('crm_events')
            ->join('crm_event_types', 'crm_event_types.id', '=', 'crm_events.event_type_id')
            ->where('crm_event_types.slug', 'deal_stage_changed')
            ->where('crm_events.model_type', Deal::class)
            ->whereIn('crm_events.model_id', $dealIds)
            ->orderBy('crm_events.model_id')
            ->orderBy('crm_events.occurred_at')
            ->get(['crm_events.model_id', 'crm_events.metadata', 'crm_events.occurred_at'])
            ->groupBy('model_id');

        foreach ($events as $dealEvents) {
            $rows = $dealEvents->values();

            foreach ($rows as $index => $event) {
                $stageId = $this->stageIdFromEvent($event->metadata, 'to_stage_id');
                $next = $rows[$index + 1] ?? null;

                if (is_null($stageId) || is_null($next)) {
                    continue;
                }

                $dwellDays[$stageId][] = Carbon::parse($event->occurred_at)
                    ->diffInHours(Carbon::parse($next->occurred_at)) / 24;
            }
        }

        // ── Open dwells, from the stage the deal is sitting in now ───
        $open = Deal::query()
            ->whereIn('deals.id', $dealIds)
            ->whereNull('deals.outcome_status')
            ->whereNotNull('deals.stage_entered_at')
            ->whereNotNull('deals.pipeline_stage_id')
            ->toBase()
            ->get(['deals.pipeline_stage_id', 'deals.stage_entered_at'])
            ->groupBy('pipeline_stage_id');

        $stageIds = collect($dwellDays)->keys()->merge($open->keys())->unique();

        return $stageIds->mapWithKeys(function ($stageId) use ($dwellDays, $open) {
            $closed = $dwellDays[$stageId] ?? [];
            $openDwells = ($open[$stageId] ?? collect())
                ->map(fn ($row) => Carbon::parse($row->stage_entered_at)->diffInHours(now()) / 24)
                ->all();

            $median = $this->median($closed);
            $openMedian = $this->median($openDwells);

            return [(int) $stageId => [
                'median_days' => $median === null ? null : round($median, 1),
                'samples' => count($closed),
                'open_count' => count($openDwells),
                'open_median_days' => $openMedian === null ? null : round($openMedian, 1),
            ]];
        })->all();
    }

    /**
     * Pull a stage id out of a deal_stage_changed event's metadata.
     *
     * DealObserver writes it as a string, DealAutomationService as an int, and
     * they disagree on the *name* keys (from_stage_name vs from_stage) — which
     * this never reads, because stage names come from pipeline_stages anyway.
     */
    private function stageIdFromEvent(?string $metadata, string $key): ?int
    {
        $decoded = json_decode((string) $metadata, true);

        return isset($decoded[$key]) ? (int) $decoded[$key] : null;
    }

    /**
     * Per-agent detail with the one column a manager acts on: what's slipping.
     *
     * The median contact rate rides along so the UI can mark it on each bar —
     * an agent at 75% means nothing until you know the set sits at 68%.
     *
     * @return array{rows: array, median_contact_rate: float|null, sla_hours: int}
     */
    public function teamAgents(array $agentIds, int $days = 30): array
    {
        if (empty($agentIds)) {
            return ['rows' => [], 'median_contact_rate' => null, 'sla_hours' => $this->slaHours()];
        }

        $agents = LeadAgent::with('user:id,name,image')->whereIn('id', $agentIds)->get();
        $slaHours = $this->slaHours();
        $since = now()->subDays($days)->startOfDay();
        $ownerIds = $agents->pluck('user_id')->filter()->all() ?: [0];

        // Same exclusion as teamKpis, but as a second counter rather than a
        // filter: `total` is displayed as the agent's lead count, so narrowing
        // the query would quietly under-report their workload. Only the rate's
        // denominator drops the leads that predate tracking and those still
        // inside an open SLA window with no contact yet.
        $trackingSince = $this->firstContactTrackingSince();
        $judgeable = $this->slaJudgeableSql($slaHours, $trackingSince);

        $leadStats = Lead::query()
            ->whereIn('lead_owner', $ownerIds)
            ->where('leads.created_at', '>=', $since)
            ->groupBy('lead_owner')
            ->toBase()
            ->get([
                'lead_owner',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM({$judgeable}) as sla_eligible"),
                DB::raw("SUM({$judgeable} AND first_contacted_at IS NOT NULL AND first_contacted_at <= DATE_ADD(leads.created_at, INTERVAL {$slaHours} HOUR)) as in_sla"),
            ])
            ->keyBy('lead_owner');

        // Open breaches are counted without the window: a lead that has been
        // waiting 200 days is the manager's problem today, not last month's.
        $openBreaches = Lead::query()
            ->whereIn('lead_owner', $ownerIds)
            ->whereNull('first_contacted_at')
            ->where('leads.created_at', '<', now()->subHours($slaHours))
            ->when($this->firstContactTrackingSince(), fn ($q, $since) => $q->where('leads.created_at', '>=', $since))
            ->groupBy('lead_owner')
            ->toBase()
            ->get(['lead_owner', DB::raw('COUNT(*) as total')])
            ->keyBy('lead_owner');

        $dealStats = Deal::query()
            ->whereIn('agent_id', $agentIds)
            ->groupBy('agent_id')
            ->toBase()
            ->get([
                'agent_id',
                DB::raw('SUM(outcome_status IS NULL) as open_deals'),
                DB::raw("SUM(outcome_status = 'won') as won_all_time"),
                DB::raw("SUM(created_at >= '{$since->toDateTimeString()}') as created_in_window"),
                DB::raw("SUM(outcome_status = 'won' AND COALESCE(won_at, updated_at) >= '{$since->toDateTimeString()}') as won_in_window"),
            ])
            ->keyBy('agent_id');

        $meetings = self::heldMeetings()
            ->whereIn('lead_follow_up.added_by', $ownerIds)
            ->where('lead_follow_up.next_follow_up_date', '>=', $since)
            ->groupBy('lead_follow_up.added_by')
            ->toBase()
            ->get(['lead_follow_up.added_by', DB::raw('COUNT(*) as total')])
            ->keyBy('added_by');

        $stalledByAgent = $this->stalledDealCountsByAgent($agentIds);

        $rows = $agents->map(function (LeadAgent $agent) use (
            $leadStats, $openBreaches, $dealStats, $meetings, $stalledByAgent
        ) {
            $leads = $leadStats->get($agent->user_id);
            $deals = $dealStats->get($agent->id);
            $total = (int) ($leads->total ?? 0);
            // Judgeable leads only — see the sla_eligible note above.
            $judgeable = (int) ($leads->sla_eligible ?? 0);
            $breaches = (int) ($openBreaches->get($agent->user_id)->total ?? 0);
            $agentStalled = (int) ($stalledByAgent[$agent->id] ?? 0);

            return [
                'agent_id' => $agent->id,
                'user_id' => $agent->user_id,
                'name' => $agent->user?->name ?? 'Unknown',
                'image' => $agent->user?->image_url,
                'open_deals' => (int) ($deals->open_deals ?? 0),
                'leads' => $total,
                // NULL, not 0 — an agent with no judgeable leads has no contact
                // rate, which is different from having a rate of zero.
                'contact_rate' => $judgeable > 0
                    ? round((int) ($leads->in_sla ?? 0) / $judgeable * 100)
                    : null,
                'meetings' => (int) ($meetings->get($agent->user_id)->total ?? 0),
                'deals' => (int) ($deals->created_in_window ?? 0),
                'won' => (int) ($deals->won_in_window ?? 0),
                'sla_breaches' => $breaches,
                'stalled_deals' => $agentStalled,
            ];
        })->values();

        return [
            'rows' => $rows
                // Worst contact rate first: the table is a triage list, not a ranking.
                ->sortBy(fn ($row) => [$row['sla_breaches'] > 0 ? 0 : 1, $row['contact_rate'] ?? 999])
                ->values()
                ->all(),
            'median_contact_rate' => $this->median(
                $rows->pluck('contact_rate')->filter(fn ($r) => $r !== null)->all()
            ),
            'sla_hours' => $slaHours,
            'stalled_total' => array_sum($stalledByAgent),
        ];
    }

    /** Stalled-deal counts keyed by agent, for the needs-attention column. */
    private function stalledDealCountsByAgent(array $agentIds): array
    {
        if (empty($agentIds)) {
            return [];
        }

        return Deal::query()
            ->join('pipeline_stages', 'pipeline_stages.id', '=', 'deals.pipeline_stage_id')
            ->whereIn('deals.agent_id', $agentIds)
            ->whereNull('deals.outcome_status')
            ->whereNotNull('pipeline_stages.target_duration_days')
            ->whereNotNull('deals.stage_entered_at')
            ->whereRaw('deals.stage_entered_at < DATE_SUB(NOW(), INTERVAL pipeline_stages.target_duration_days DAY)')
            ->groupBy('deals.agent_id')
            ->toBase()
            ->get(['deals.agent_id', DB::raw('COUNT(*) as total')])
            ->mapWithKeys(fn ($row) => [(int) $row->agent_id => (int) $row->total])
            ->all();
    }

    // ── Company view ─────────────────────────────────────────────
    //
    // The big picture: revenue, growth, efficiency. Company wide and
    // aggregate — no agent scope, no agent names. Revenue and commission are
    // read in the company currency, converted per deal by its snapshotted
    // exchange rate (MlmCommissionService's convention) — as is the open
    // pipeline. Nothing on this view is split by deal currency.

    /** When a won deal was won. updated_at only where won_at was never stamped. */
    private const WON_AT = 'COALESCE(deals.won_at, deals.updated_at)';

    /**
     * A deal's value in the company currency: its own snapshotted rate, 1
     * where none was stored — MlmCommissionService::preview()'s conversion.
     */
    private const COMPANY_VALUE = 'COALESCE(deals.value, 0) * COALESCE(deals.exchange_rate, 1)';

    /**
     * What a deal is worth to the company, as a SQL expression in the company
     * currency. The same figure feeds revenue won, its monthly line and the
     * average deal, so the three can't drift apart.
     *
     *  - Package deal (an attached, non-deleted package configures a commission): the whole
     *    deal value — the client pays the company that amount.
     *  - Property deal: the deal's max commission — the company's revenue is
     *    its commission on the sale, not the property price. The engine splits
     *    exactly that amount between the agent, their upline and the house, so
     *    the persisted, non-reverted commission legs sum to it and the figure
     *    reconciles with mlm_commissions. A won deal with no legs yet (not
     *    distributed, or from before commissions existed) falls back to its
     *    own max-commission override, else the company-wide default.
     *
     * Built from a config value and column names only — never request input.
     */
    private function companyRevenueSql(): string
    {
        $fallbackPct = (float) config('mlm.max_commission_percentage', 10);
        $reverted = MlmCommissionStatus::Reverted->value;

        return 'CASE
            WHEN EXISTS (
                SELECT 1 FROM deal_package dp
                JOIN packages pk ON pk.id = dp.package_id
                WHERE dp.deal_id = deals.id AND pk.commission_type IS NOT NULL AND pk.deleted_at IS NULL
            ) THEN '.self::COMPANY_VALUE."
            WHEN EXISTS (
                SELECT 1 FROM mlm_commissions mc
                WHERE mc.deal_id = deals.id AND mc.status <> '{$reverted}'
            ) THEN (
                SELECT SUM(mc.amount) FROM mlm_commissions mc
                WHERE mc.deal_id = deals.id AND mc.status <> '{$reverted}'
            )
            ELSE ".self::COMPANY_VALUE." * COALESCE(NULLIF(deals.max_commission_percentage, 0), {$fallbackPct}) / 100
        END";
    }

    /**
     * Revenue from deals won inside the window, in the company currency,
     * against the window of the same length just before it.
     *
     * Revenue is what a deal is worth to the company — the full value of a
     * package deal, the max commission of a property deal — see
     * companyRevenueSql(). Each deal is converted with its own snapshotted
     * deals.exchange_rate, the conversion MlmCommissionService applies before
     * it writes a leg, so revenue and the commission paid on it are in the
     * same money. A deal with no rate is taken at 1, as the engine does.
     *
     * Counted by the date the deal was won — reading updated_at alone moved
     * any old won deal into the current period the moment someone edited it.
     * `previous` is null for "all time", which has no window before it.
     *
     * @return array{currency: string|null, total: float, deal_count: int, previous: float|null, previous_count: int|null}
     */
    public function wonRevenue(DashboardDateRange $range): array
    {
        [$prevFrom] = $this->previousWindow($range);
        $wonAt = self::WON_AT;
        $value = $this->companyRevenueSql();

        $row = Deal::query()
            ->where('deals.outcome_status', 'won')
            ->whereRaw("{$wonAt} BETWEEN ? AND ?", [$prevFrom ?? $range->from, $range->to])
            ->toBase()
            ->selectRaw("SUM(CASE WHEN {$wonAt} >= ? THEN {$value} ELSE 0 END) as total", [$range->from])
            ->selectRaw("SUM(CASE WHEN {$wonAt} >= ? THEN 1 ELSE 0 END) as deal_count", [$range->from])
            ->selectRaw("SUM(CASE WHEN {$wonAt} < ? THEN {$value} ELSE 0 END) as previous", [$range->from])
            ->selectRaw("SUM(CASE WHEN {$wonAt} < ? THEN 1 ELSE 0 END) as previous_count", [$range->from])
            ->first();

        return [
            'currency' => $this->defaultCurrencyCode(),
            'total' => round((float) ($row->total ?? 0), 2),
            'deal_count' => (int) ($row->deal_count ?? 0),
            'previous' => $prevFrom ? round((float) ($row->previous ?? 0), 2) : null,
            'previous_count' => $prevFrom ? (int) ($row->previous_count ?? 0) : null,
        ];
    }

    /**
     * The non-money headline: demand, conversion, speed, and the sales force.
     * Counts only, company wide, each against the window before it (null for
     * "all time"). Cheap aggregates, so they share one deferred group.
     *
     *  - new_leads: leads created.
     *  - win_rate: of deals decided in the window, the share won. Won deals
     *    are dated by won_at; lost deals carry no outcome timestamp, so they
     *    are dated by their last update — the closest record of when the
     *    deal was given up.
     *  - days_to_win: median days from a won deal's lead being created (the
     *    deal's own creation when it has no lead) to the win.
     *  - agents: enabled agents with an active account today, and how many
     *    lead_agent records were created in the window.
     *
     * @return array{new_leads: array, win_rate: array, days_to_win: array, agents: array}
     */
    public function companyHeadline(DashboardDateRange $range): array
    {
        [$prevFrom, $prevTo] = $this->previousWindow($range);
        $wonAt = self::WON_AT;

        $leads = fn ($from, $to) => Lead::query()->whereBetween('leads.created_at', [$from, $to])->count();

        $decided = fn ($from, $to) => Deal::query()
            ->toBase()
            ->selectRaw(
                "SUM(CASE WHEN deals.outcome_status = 'won' AND {$wonAt} BETWEEN ? AND ? THEN 1 ELSE 0 END) as won",
                [$from, $to]
            )
            ->selectRaw(
                "SUM(CASE WHEN deals.outcome_status = 'lost' AND deals.updated_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as lost",
                [$from, $to]
            )
            ->first();

        $rate = function ($row): ?float {
            $won = (int) ($row->won ?? 0);
            $total = $won + (int) ($row->lost ?? 0);

            return $total > 0 ? round($won / $total * 100, 1) : null;
        };

        $cycle = fn ($from, $to) => Deal::query()
            ->leftJoin('leads', 'leads.id', '=', 'deals.lead_id')
            ->where('deals.outcome_status', 'won')
            ->whereRaw("{$wonAt} BETWEEN ? AND ?", [$from, $to])
            ->toBase()
            ->get([DB::raw("{$wonAt} as won_at"), DB::raw('COALESCE(leads.created_at, deals.created_at) as started_at')])
            ->filter(fn ($row) => $row->started_at !== null)
            ->map(fn ($row) => max(0, Carbon::parse($row->started_at)->diffInHours(Carbon::parse($row->won_at)) / 24))
            ->all();

        $current = $decided($range->from, $range->to);
        $previous = $prevFrom ? $decided($prevFrom, $prevTo) : null;
        $days = $this->median($cycle($range->from, $range->to));
        $prevDays = $prevFrom ? $this->median($cycle($prevFrom, $prevTo)) : null;

        $joined = fn ($from, $to) => LeadAgent::query()->whereBetween('lead_agents.created_at', [$from, $to])->count();

        return [
            'new_leads' => [
                'value' => $leads($range->from, $range->to),
                'previous' => $prevFrom ? $leads($prevFrom, $prevTo) : null,
            ],
            'win_rate' => [
                'value' => $rate($current),
                'previous' => $previous ? $rate($previous) : null,
                'won' => (int) ($current->won ?? 0),
                'lost' => (int) ($current->lost ?? 0),
            ],
            'days_to_win' => [
                'value' => $days === null ? null : (int) round($days),
                'previous' => $prevDays === null ? null : (int) round($prevDays),
            ],
            'agents' => [
                'active' => count($this->activeAgentIds()),
                'joined' => $joined($range->from, $range->to),
                'previous_joined' => $prevFrom ? $joined($prevFrom, $prevTo) : null,
            ],
        ];
    }

    /**
     * Revenue won by month, in the company currency — worked out per deal
     * exactly as wonRevenue() does, so the months add up to its total.
     *
     * @return array{currency: string|null, points: array<int, array{period: string, label: string, total: float, count: int}>}
     */
    public function wonRevenueTrend(DashboardDateRange $range): array
    {
        $wonAt = self::WON_AT;
        $months = $this->trendMonths(
            $range,
            Deal::query()->where('deals.outcome_status', 'won')->min(DB::raw($wonAt))
        );

        $byMonth = Deal::query()
            ->where('deals.outcome_status', 'won')
            ->whereRaw("{$wonAt} BETWEEN ? AND ?", [$months[0]['from'], end($months)['to']])
            ->groupBy('period')
            ->toBase()
            ->get([
                DB::raw($this->monthExpression($wonAt).' as period'),
                DB::raw('SUM('.$this->companyRevenueSql().') as total'),
                DB::raw('COUNT(*) as total_count'),
            ])
            ->keyBy('period');

        return [
            'currency' => $this->defaultCurrencyCode(),
            'points' => array_map(fn (array $month) => [
                'period' => $month['period'],
                'label' => $month['label'],
                'total' => round((float) ($byMonth->get($month['period'])->total ?? 0), 2),
                'count' => (int) ($byMonth->get($month['period'])->total_count ?? 0),
            ], $months),
        ];
    }

    /**
     * Value of every open deal today, in the company currency — each deal
     * converted by its own snapshotted exchange rate, exactly as revenue and
     * commission are, so the three figures on the company view are in the
     * same money. A deal with no rate is taken at 1.
     *
     * A single figure, never a currency split and never an "unknown" bucket:
     * a deal without a currency of its own is simply a company-currency deal.
     *
     * @return array{currency: string|null, total: float, deal_count: int}
     */
    public function companyPipeline(): array
    {
        $row = Deal::query()
            ->whereNull('deals.outcome_status')
            ->toBase()
            ->selectRaw('SUM('.self::COMPANY_VALUE.') as total')
            ->selectRaw('COUNT(*) as deal_count')
            ->first();

        return [
            'currency' => $this->defaultCurrencyCode(),
            'total' => round((float) ($row->total ?? 0), 2),
            'deal_count' => (int) ($row->deal_count ?? 0),
        ];
    }

    /**
     * Open pipeline value grouped by currency — never summed into one number.
     *
     * Deals now snapshot exchange_rate, but historical rows were backfilled with
     * today's rate and currencies.exchange_rate is unmaintained (EUR and GBP both
     * sit at 1.0). A single rolled-up total would look authoritative and be wrong,
     * so the UI shows the split and says so.
     */
    public function pipelineValueByCurrency(array $agentIds = []): array
    {
        return Deal::query()
            ->leftJoin('currencies', 'currencies.id', '=', 'deals.currency_id')
            ->whereNull('deals.outcome_status')
            ->when(! empty($agentIds), fn ($q) => $q->whereIn('deals.agent_id', $agentIds))
            ->groupBy('currencies.id', 'currencies.currency_code')
            ->orderByDesc('total')
            ->toBase()
            ->get([
                DB::raw("COALESCE(currencies.currency_code, 'unknown') as currency_code"),
                DB::raw('SUM(deals.value) as total'),
                DB::raw('COUNT(deals.id) as deal_count'),
            ])
            ->map(fn ($row) => [
                'currency' => $row->currency_code,
                'total' => (float) $row->total,
                'deal_count' => (int) $row->deal_count,
            ])
            ->all();
    }

    /**
     * Company-wide commission: paid inside the window (against the window
     * before it), and what is still pending today.
     *
     * Straight sums over mlm_commissions — no calculation of its own, so the
     * figures reconcile with the rows. Same reading as the team view's
     * earnings tile: paid is windowed on paid_at; pending is a standing
     * balance with no date of its own, so it is what is owed now. Reverted
     * legs are neither (a clawback is not owed and was not earned) and are
     * reported beside the totals; System legs are the house's retained cut,
     * not a payout.
     *
     * Null currency when the company has none configured — the UI then shows
     * the figure bare rather than wearing a guessed symbol.
     *
     * @return array{currency: string|null, paid: float, previous_paid: float|null, pending: float, reverted: float}
     */
    public function companyCommission(DashboardDateRange $range): array
    {
        [$prevFrom, $prevTo] = $this->previousWindow($range);

        $totals = MlmCommission::query()
            ->where('type', '!=', MlmCommissionType::System->value)
            ->toBase()
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND paid_at BETWEEN ? AND ? THEN amount ELSE 0 END) as paid',
                [MlmCommissionStatus::Paid->value, $range->from, $range->to]
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND paid_at BETWEEN ? AND ? THEN amount ELSE 0 END) as previous_paid',
                [MlmCommissionStatus::Paid->value, $prevFrom ?? $range->from, $prevTo ?? $range->from]
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? THEN amount ELSE 0 END) as pending',
                [MlmCommissionStatus::Pending->value]
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND reverted_at BETWEEN ? AND ? THEN amount ELSE 0 END) as reverted',
                [MlmCommissionStatus::Reverted->value, $range->from, $range->to]
            )
            ->first();

        return [
            'currency' => $this->defaultCurrencyCode(),
            'paid' => round((float) ($totals->paid ?? 0), 2),
            'previous_paid' => $prevFrom ? round((float) ($totals->previous_paid ?? 0), 2) : null,
            'pending' => round((float) ($totals->pending ?? 0), 2),
            'reverted' => round((float) ($totals->reverted ?? 0), 2),
        ];
    }

    /**
     * What the company's open deals would pay out in commission if they
     * closed today, priced by MlmCommissionService::preview() — the arithmetic
     * distribute() later writes, so the forecast cannot drift from it.
     *
     * Not windowed: a forecast prices deals as they stand now. Capped at the
     * team view's TeamDownlineService::FORECAST_MAX_DEALS (most recently
     * touched first) so it costs the same deferred-load budget; past the cap
     * the result says `truncated` rather than passing a sample off as the
     * whole book. System legs are excluded, as everywhere else.
     *
     * @return array{amount: float, deal_count: int, open_deals: int, truncated: bool, currency: string|null}
     */
    public function companyForecast(MlmCommissionService $commissions): array
    {
        $open = Deal::query()->whereNull('deals.outcome_status');
        $openDeals = (clone $open)->count();

        $deals = $open
            ->orderByDesc('deals.updated_at')
            ->limit(TeamDownlineService::FORECAST_MAX_DEALS)
            ->get();

        $amount = $deals->sum(
            fn (Deal $deal) => collect($commissions->preview($deal))
                ->where('type', '!=', MlmCommissionType::System->value)
                ->sum('amount')
        );

        return [
            'amount' => round((float) $amount, 2),
            'deal_count' => $deals->count(),
            'open_deals' => $openDeals,
            'truncated' => $openDeals > $deals->count(),
            'currency' => $this->defaultCurrencyCode(),
        ];
    }

    /**
     * The window of the same length immediately before this one, or nulls for
     * "all time", which has nothing before it to compare against.
     *
     * @return array{0: CarbonInterface|null, 1: CarbonInterface|null}
     */
    private function previousWindow(DashboardDateRange $range): array
    {
        if ($range->preset === 'all') {
            return [null, null];
        }

        $prevTo = $range->from->copy()->subSecond();

        return [$prevTo->copy()->subDays($range->days() - 1)->startOfDay(), $prevTo];
    }

    /**
     * The months a company trend spans: the window itself, but never fewer
     * than twelve — a 30-day window still reads movement over a year — and,
     * for a long window, never reaching back before the first record, so
     * "all time" starts where the data does rather than at the 2000 floor.
     *
     * @return array<int, array{period: string, label: string, from: CarbonInterface, to: CarbonInterface}>
     */
    private function trendMonths(DashboardDateRange $range, ?string $earliest): array
    {
        $last = $range->to->copy()->startOfMonth();
        $first = $last->copy()->subMonths(11);

        if ($range->from->lessThan($first)) {
            $floor = $earliest ? Carbon::parse($earliest) : $first;
            $start = $range->from->greaterThan($floor) ? $range->from : $floor;
            $first = $start->lessThan($first) ? $start->copy()->startOfMonth() : $first;
        }

        $months = [];

        for ($cursor = $first->copy(); $cursor->lessThanOrEqualTo($last); $cursor->addMonth()) {
            $months[] = [
                'period' => $cursor->format('Y-m'),
                'label' => $cursor->format('M y'),
                'from' => $cursor->copy()->startOfMonth(),
                'to' => $cursor->copy()->endOfMonth(),
            ];
        }

        return $months;
    }

    /**
     * Y-m bucket for a date expression. sqlite has no DATE_FORMAT, and the
     * dashboard tests run on it — same split as TeamDownlineService.
     *
     * $column is interpolated, so it must stay a literal from this file.
     */
    private function monthExpression(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    // ── Partner view ─────────────────────────────────────────────

    /**
     * An external partner's own numbers only.
     *
     * Scoped to leads they introduced (referred_by_agent_id) and commissions
     * addressed to them. Deliberately returns no deal values, no contact PII, and
     * nothing about other partners — this view sits outside the trust boundary,
     * so the scoping is enforced here rather than hidden in the UI.
     */
    public function partnerStats(int $leadAgentId): array
    {
        $referred = Lead::query()->where('referred_by_agent_id', $leadAgentId);

        $converted = (clone $referred)
            ->whereExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('deals')
                    ->whereColumn('deals.lead_id', 'leads.id')
                    ->where('deals.outcome_status', 'won');
            })
            ->count();

        // System legs carry the deal agent's id but are the house's retained
        // cut, never payable to them — a partner who also sold the deal would
        // otherwise see the company's margin in their own ledger. Same rule as
        // commissionSummary() and the forecast below.
        $commissions = MlmCommission::query()
            ->where('agent_id', $leadAgentId)
            ->where('type', '!=', MlmCommissionType::System->value)
            ->groupBy('status')
            ->toBase()
            ->get(['status', DB::raw('SUM(amount) as total')])
            ->mapWithKeys(fn ($row) => [
                ($row->status?->value ?? $row->status) => (float) $row->total,
            ])
            ->all();

        $totalReferred = (clone $referred)->count();

        // Referral → notary, measured on the won stamp. Only won deals have an
        // end date, so unconverted referrals can't distort the median.
        $closeDays = (clone $referred)
            ->toBase()
            ->get([
                DB::raw("(SELECT MIN(COALESCE(d.won_at, d.updated_at)) FROM deals d WHERE d.lead_id = leads.id AND d.outcome_status = 'won') as won_at"),
                'leads.created_at',
            ])
            ->filter(fn ($row) => $row->won_at !== null)
            ->map(fn ($row) => Carbon::parse($row->created_at)->diffInHours(Carbon::parse($row->won_at)) / 24)
            ->all();

        $inProgress = (clone $referred)
            ->whereExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('deals')
                    ->whereColumn('deals.lead_id', 'leads.id')
                    ->whereNull('deals.outcome_status');
            })
            ->count();

        return [
            'referredLeads' => $totalReferred,
            'inProgressLeads' => $inProgress,
            'convertedLeads' => $converted,
            'conversionRate' => $totalReferred > 0
                ? round($converted / $totalReferred * 100, 1)
                : null,
            'medianDaysToClose' => ($median = $this->median($closeDays)) === null
                ? null
                : (int) round($median),
            'commissionsByStatus' => $commissions,
            // mlm_commissions has no currency of its own. Every leg is stored
            // in the company currency, the same convention as commissionSummary.
            'currency' => $this->defaultCurrencyCode(),
        ];
    }

    /**
     * Open partner flags on leads this team owns.
     *
     * A notification with nowhere to answer it is not a workflow, so the
     * manager view carries the queue.
     */
    public function openPartnerFlags(array $agentIds): array
    {
        $ownerIds = $this->ownerIdsFor($agentIds);

        if (empty($ownerIds)) {
            return [];
        }

        return PartnerFlag::query()
            ->open()
            ->whereIn('lead_id', Lead::query()
                ->whereIn('lead_owner', $ownerIds)
                ->toBase()
                ->select('leads.id'))
            ->with(['partner.user:id,name', 'lead:id,client_name,lead_owner'])
            ->orderBy('created_at')
            ->limit(self::QUEUE_ROWS)
            ->get()
            ->map(fn (PartnerFlag $flag) => [
                'id' => $flag->id,
                'partner' => $flag->partner?->user?->name,
                'client' => $flag->lead?->client_name,
                'reason' => $flag->reason,
                'message' => $flag->message,
                'status' => $flag->status,
                'days_open' => (int) $flag->created_at->diffInDays(now()),
            ])
            ->all();
    }

    /**
     * What this partner's open referred deals would pay them if every one closed.
     *
     * Runs the real commission engine per deal and keeps only this agent's
     * legs, so the forecast cannot drift from what eventually gets written.
     *
     * Returns a single sum and a count, never a per-deal figure: a partner
     * knows their own rate, so one exposed leg is an exposed deal value — the
     * one thing this view must not leak. Below three deals the sum is
     * suppressed for the same reason.
     *
     * Counts the legs preview() would write to this partner, including a
     * referral leg on deals whose lead they introduced. The company (system)
     * leg is excluded. Upline legs still pay nothing while agent_hierarchy is
     * empty. Below three deals that actually pay this partner, the sum is
     * suppressed. A deal that pays nothing does not count toward that three.
     *
     * ponytail: N previews for N open referred deals (single digits today).
     * Batch the level and hierarchy lookups if a partner ever carries hundreds.
     *
     * @return array{deal_count: int, amount: float|null, suppressed: bool, currency: string|null}
     */
    public function partnerForecast(int $leadAgentId, MlmCommissionService $commissions): array
    {
        $deals = Deal::query()
            ->whereNull('deals.outcome_status')
            ->whereIn('deals.lead_id', Lead::query()
                ->where('referred_by_agent_id', $leadAgentId)
                ->toBase()
                ->select('leads.id'))
            ->get();

        // Only the legs distribute() would write *to this partner*: the System
        // leg is addressed to the deal's own agent too, so a partner who sold
        // the deal themselves would otherwise be forecast the house's cut.
        $contributions = $deals->map(
            fn (Deal $deal) => round((float) collect($commissions->preview($deal))
                ->where('agent_id', $leadAgentId)
                ->where('type', '!=', MlmCommissionType::System->value)
                ->sum('amount'), 2)
        );
        $amount = round((float) $contributions->sum(), 2);
        $contributing = $contributions->filter(fn (float $share) => $share > 0)->count();

        // A deal that pays nothing must not pad the count. Two agreed-zero
        // referrals plus one paying deal would otherwise publish that one amount.
        // With the referral feature off, the cohort size alone decides, as before it.
        $suppressed = FeatureFlags::enabled('crm.partner-referral-commission')
            ? $contributing > 0 && $contributing < self::FORECAST_MIN_DEALS
            : $deals->count() > 0 && $deals->count() < self::FORECAST_MIN_DEALS;

        return [
            'deal_count' => $deals->count(),
            'amount' => $suppressed ? null : round((float) $amount, 2),
            'suppressed' => $suppressed,
            // preview() already converts each leg into the company currency.
            'currency' => $this->defaultCurrencyCode(),
        ];
    }

    /**
     * Referrals submitted against referrals completed, by month.
     *
     * Two separate series rather than a conversion line: completions lag
     * submissions by months, so plotting a ratio per month would read as a
     * collapse every time the partner has a strong intake month.
     */
    public function partnerTrend(int $leadAgentId, int $months = 12): array
    {
        $since = now()->subMonths($months - 1)->startOfMonth();

        $submitted = Lead::query()
            ->where('referred_by_agent_id', $leadAgentId)
            ->where('leads.created_at', '>=', $since)
            ->groupBy('period')
            ->toBase()
            ->get([
                DB::raw("DATE_FORMAT(leads.created_at, '%Y-%m') as period"),
                DB::raw('COUNT(*) as total'),
            ])
            ->keyBy('period');

        $completed = Lead::query()
            ->where('referred_by_agent_id', $leadAgentId)
            ->join('deals', 'deals.lead_id', '=', 'leads.id')
            ->where('deals.outcome_status', 'won')
            ->whereRaw('COALESCE(deals.won_at, deals.updated_at) >= ?', [$since])
            ->groupBy('period')
            ->toBase()
            ->get([
                DB::raw("DATE_FORMAT(COALESCE(deals.won_at, deals.updated_at), '%Y-%m') as period"),
                DB::raw('COUNT(DISTINCT leads.id) as total'),
            ])
            ->keyBy('period');

        return collect(range(0, $months - 1))
            ->map(function (int $offset) use ($months, $submitted, $completed) {
                $date = now()->subMonths($months - 1 - $offset);
                $period = $date->format('Y-m');

                return [
                    'period' => $period,
                    'label' => $date->format('M'),
                    'submitted' => (int) ($submitted->get($period)->total ?? 0),
                    'completed' => (int) ($completed->get($period)->total ?? 0),
                ];
            })
            ->all();
    }

    /**
     * Where a partner's referrals stand — stage counts only, no client detail.
     */
    public function partnerFunnel(int $leadAgentId): array
    {
        $rows = Lead::query()
            ->where('referred_by_agent_id', $leadAgentId)
            ->toBase()
            ->get([
                'leads.id',
                'leads.first_contacted_at',
                DB::raw($this->firstMeetingSubquery().' as met_at'),
                DB::raw('(SELECT COUNT(*) FROM deals d WHERE d.lead_id = leads.id AND d.outcome_status IS NULL) as open_deals'),
                DB::raw("(SELECT COUNT(*) FROM deals d WHERE d.lead_id = leads.id AND d.outcome_status = 'won') as won_deals"),
            ]);

        return [
            ['label' => 'Submitted', 'count' => $rows->count()],
            ['label' => 'Contacted', 'count' => $rows->whereNotNull('first_contacted_at')->count()],
            ['label' => 'Meeting held', 'count' => $rows->whereNotNull('met_at')->count()],
            ['label' => 'Deal open', 'count' => $rows->where('open_deals', '>', 0)->count()],
            ['label' => 'Completed', 'count' => $rows->where('won_deals', '>', 0)->count()],
        ];
    }

    /**
     * When on, a partner referral is stalled only after someone has worked it
     * and then left it idle. Off keeps the earlier rule: 30 days since the
     * lead row last changed, whether or not anyone touched it.
     */
    public const PARTNER_LEAD_STALLED_FLAG = 'crm.partner.lead-stalled';

    /**
     * A partner's open referrals, one row each.
     *
     * The client name is the full name. No email, phone or deal value is
     * selected at all — the partner sits outside the trust boundary, so that
     * redaction happens in the query rather than by the UI choosing not to
     * render a field it was handed. Source is the first-touch UTM source when
     * the lead has one, otherwise the lead source.
     *
     * Stalled, behind PARTNER_LEAD_STALLED_FLAG: the lead was touched (first
     * contact, a held meeting, or any deal) and leads.updated_at is then at
     * least $stalledAfterDays old. A referral nobody has started is not
     * stalled, however long it has sat there. With the flag off, age alone
     * is enough, which is the behaviour this replaces.
     */
    public function partnerReferrals(int $leadAgentId, int $stalledAfterDays = 30): array
    {
        try {
            $requireTouch = FeatureFlags::enabled(self::PARTNER_LEAD_STALLED_FLAG);
        } catch (\Throwable $e) {
            report($e);
            $requireTouch = false;
        }

        return Lead::query()
            ->where('referred_by_agent_id', $leadAgentId)
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('deals')
                    ->whereColumn('deals.lead_id', 'leads.id')
                    ->where('deals.outcome_status', 'won');
            })
            // Same query, no extra round trip: the row needs to know whether
            // this partner already flagged it, and what came back.
            ->leftJoin('partner_flags', function ($join) use ($leadAgentId) {
                $join->on('partner_flags.lead_id', '=', 'leads.id')
                    ->where('partner_flags.lead_agent_id', $leadAgentId)
                    ->whereIn('partner_flags.status', [
                        PartnerFlag::STATUS_OPEN,
                        PartnerFlag::STATUS_ACKNOWLEDGED,
                    ]);
            })
            ->leftJoin('lead_sources', 'lead_sources.id', '=', 'leads.source_id')
            ->orderBy('leads.created_at')
            ->limit(50)
            ->toBase()
            ->get([
                'leads.id',
                'leads.client_name',
                'leads.created_at',
                'leads.updated_at',
                'leads.first_contacted_at',
                'lead_sources.type as lead_source_type',
                'partner_flags.status as flag_status',
                'partner_flags.response as flag_response',
                DB::raw($this->firstTouchUtmSourceSql().' as first_touch_utm_source'),
                DB::raw($this->firstMeetingSubquery().' as met_at'),
                DB::raw('(SELECT COUNT(*) FROM deals d WHERE d.lead_id = leads.id AND d.outcome_status IS NULL) as open_deals'),
                DB::raw('(SELECT COUNT(*) FROM deals dx WHERE dx.lead_id = leads.id) as deal_count'),
            ])
            ->map(function ($row) use ($stalledAfterDays, $requireTouch) {
                $lastUpdate = Carbon::parse($row->updated_at);
                $idleDays = (int) $lastUpdate->diffInDays(now());
                $touched = $row->first_contacted_at !== null
                    || $row->met_at !== null
                    || (int) $row->deal_count > 0;

                $stage = match (true) {
                    $row->open_deals > 0 => 'Deal open',
                    $row->met_at !== null => 'Meeting held',
                    $row->first_contacted_at !== null => 'Contacted',
                    default => 'Not contacted',
                };

                return [
                    'id' => $row->id,
                    'client' => PartnerRole::fullName($row->client_name),
                    ...PartnerRole::sourceLabels($row->first_touch_utm_source, $row->lead_source_type),
                    'stage' => $stage,
                    'stalled' => self::referralIsStalled($touched, $idleDays, $stalledAfterDays, $requireTouch),
                    'days_open' => (int) Carbon::parse($row->created_at)->diffInDays(now()),
                    'added_at' => $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : null,
                    'idle_days' => $idleDays,
                    'flag_status' => $row->flag_status,
                    'flag_response' => $row->flag_response,
                ];
            })
            ->all();
    }

    /**
     * Idle long enough, and — when the flag is on — only if someone has
     * already worked the lead. An untouched referral is waiting, not stalled.
     */
    private static function referralIsStalled(bool $touched, int $idleDays, int $stalledAfterDays, bool $requireTouch): bool
    {
        if ($idleDays < $stalledAfterDays) {
            return false;
        }

        return $requireTouch ? $touched : true;
    }

    /**
     * This partner's flags, newest first, including ones already answered.
     *
     * The referral table only joins a flag while it is still open, so a reply
     * would vanish from that row the moment it was sent. This list is where
     * the partner reads it.
     */
    public function partnerFlags(int $leadAgentId): array
    {
        return PartnerFlag::query()
            ->where('lead_agent_id', $leadAgentId)
            ->with(['lead:id,client_name'])
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (PartnerFlag $flag) => [
                'id' => $flag->id,
                'lead_id' => $flag->lead_id,
                'client' => PartnerRole::fullName($flag->lead?->client_name),
                'reason' => $flag->reason,
                'message' => $flag->message,
                'status' => $flag->status,
                'response' => $flag->response,
            ])
            ->all();
    }

    // ── Internals ────────────────────────────────────────────────

    private function agentIdsForUser(int $userId): array
    {
        return LeadAgent::where('user_id', $userId)->pluck('id')->all();
    }

    /**
     * The moment first-contact tracking started, so SLA figures don't reach back
     * into leads that never had a chance to be stamped.
     */
    private function firstContactTrackingSince(): ?Carbon
    {
        // Memoised: three panels ask for this in one request and it is a MIN
        // over the whole leads table each time.
        if (! $this->trackingSinceResolved) {
            $earliest = Lead::whereNotNull('first_contacted_at')->min('first_contacted_at');
            $this->trackingSince = $earliest ? Carbon::parse($earliest) : null;
            $this->trackingSinceResolved = true;
        }

        return $this->trackingSince;
    }

    /**
     * Hours an agent has to make first contact. Configurable per company on the
     * lead settings screen; 24 is the fallback when nothing is set.
     */
    private function slaHours(): int
    {
        return self::clampSlaHours(LeadSetting::value('first_contact_sla_hours'));
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<Lead>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Lead>
     */
    private function applySlaJudgeableScope($query, int $slaHours)
    {
        $deadline = now()->subHours($slaHours);

        return $query->where(function ($builder) use ($deadline) {
            $builder->whereNotNull('first_contacted_at')
                ->orWhere('leads.created_at', '<', $deadline);
        });
    }

    private function slaJudgeableSql(int $slaHours, ?Carbon $trackingSince): string
    {
        $deadline = now()->subHours($slaHours)->toDateTimeString();
        $judgeable = "(first_contacted_at IS NOT NULL OR leads.created_at < '{$deadline}')";

        if ($trackingSince) {
            $judgeable = "({$judgeable} AND leads.created_at >= '{$trackingSince->toDateTimeString()}')";
        }

        return $judgeable;
    }

    /**
     * @return 'good'|'ok'|'warn'|'bad'
     */
    private function responseBucketSeverity(int $floorMinutes, ?int $maxMinutes, int $slaMinutes): string
    {
        if ($floorMinutes >= $slaMinutes) {
            return 'bad';
        }

        if ($maxMinutes !== null && $maxMinutes <= $slaMinutes) {
            return match (true) {
                $maxMinutes <= 60 => 'good',
                $maxMinutes <= 240 => 'ok',
                default => 'ok',
            };
        }

        return 'warn';
    }

    /**
     * Kept next to the only reader so the bound and the default cannot drift
     * from what the settings form validates against.
     */
    public static function clampSlaHours($hours): int
    {
        $hours = (int) $hours;

        return $hours >= self::SLA_HOURS_MIN && $hours <= self::SLA_HOURS_MAX
            ? $hours
            : self::SLA_HOURS_DEFAULT;
    }

    /** The user ids behind a set of lead_agent ids — leads are owned by users. */
    private function ownerIdsFor(array $agentIds): array
    {
        if (empty($agentIds)) {
            return [];
        }

        return LeadAgent::whereIn('id', $agentIds)->pluck('user_id')->filter()->all();
    }

    /**
     * Meetings that have actually happened.
     *
     * From the day the dashboard gained a "Mark held" button,
     * lead_follow_up.status is authoritative: a past-dated meeting nobody
     * marked held did not happen. Before that day nothing wrote 'completed'
     * through a working path — the two endpoints that tried both had bugs that
     * made them fail outright — so past-and-not-cancelled is the only reading
     * the older data supports.
     *
     * One constant rather than two parallel metrics: a dashboard showing two
     * different meeting counts is a dashboard nobody trusts. Every surface that
     * shows this says which side of the line it is reading.
     *
     * `lead_follow_up` carries no CompanyScope, so callers must constrain it —
     * by owning user (visibleToUser / added_by) or by joining a scoped model.
     *
     * Public so the yearly Wrapped totals count meetings by the same rule.
     */
    public static function heldMeetings()
    {
        return DealFollowUp::query()
            ->whereNotNull('lead_follow_up.next_follow_up_date')
            ->where('lead_follow_up.next_follow_up_date', '<=', now())
            ->where(fn ($q) => $q
                ->where(fn ($old) => $old
                    ->where('lead_follow_up.next_follow_up_date', '<', self::STATUS_TRUSTED_FROM)
                    ->where('lead_follow_up.status', '<>', 'cancelled'))
                ->orWhere(fn ($new) => $new
                    ->where('lead_follow_up.next_follow_up_date', '>=', self::STATUS_TRUSTED_FROM)
                    ->where('lead_follow_up.status', 'completed')));
    }

    /** Explains how "held" is counted, without naming the cutover date. */
    public function meetingsHeldNote(): string
    {
        return 'Marked held; older meetings count if past and not cancelled';
    }

    /**
     * First-touch UTM source: the touch flagged as first, then the marketing
     * row, which keeps that same first set and is never overwritten.
     */
    private function firstTouchUtmSourceSql(): string
    {
        return "COALESCE(
            (SELECT t.utm_source FROM lead_utm_touches t
             WHERE t.lead_id = leads.id AND t.is_first_touch = 1
               AND t.utm_source IS NOT NULL AND t.utm_source <> ''
             ORDER BY t.id ASC LIMIT 1),
            (SELECT lm.utm_source FROM lead_marketing lm
             WHERE lm.lead_id = leads.id
               AND lm.utm_source IS NOT NULL AND lm.utm_source <> ''
             ORDER BY lm.id ASC LIMIT 1)
        )";
    }

    /**
     * Correlated subquery for a lead's first held meeting, reached either
     * directly (`lead_id`) or through one of its deals.
     */
    private function firstMeetingSubquery(): string
    {
        return "(SELECT MIN(f.next_follow_up_date)
                 FROM lead_follow_up f
                 LEFT JOIN deals fd ON fd.id = f.deal_id
                 WHERE f.status <> 'cancelled'
                   AND f.next_follow_up_date <= NOW()
                   AND (f.lead_id = leads.id OR fd.lead_id = leads.id))";
    }

    /**
     * Daily counts, keyed Y-m-d. The caller buckets them.
     *
     * $expression is interpolated, so it must stay a literal from this file —
     * never a request value.
     */
    private function countByDay($query, string $expression, Carbon $from): Collection
    {
        return $query
            ->whereRaw("{$expression} >= ?", [$from])
            ->groupBy('day')
            ->toBase()
            ->get([
                DB::raw("DATE({$expression}) as day"),
                DB::raw('COUNT(*) as total'),
            ])
            ->mapWithKeys(fn ($row) => [(string) $row->day => (int) $row->total]);
    }

    /**
     * Collapse a day => count map into this window's total, the previous
     * window's total, and a short sparkline.
     *
     * @return array{value: int, previous: int, spark: array<int, int>}
     */
    private function series(
        Collection $byDay,
        Carbon $start,
        Carbon $prevStart,
        int $days,
        int $buckets = 6
    ): array {
        $value = 0;
        $previous = 0;
        $spark = array_fill(0, $buckets, 0);
        $perBucket = max(1, (int) ceil($days / $buckets));

        foreach ($byDay as $day => $count) {
            $date = Carbon::parse($day)->startOfDay();

            if ($date < $prevStart) {
                continue;
            }

            if ($date < $start) {
                $previous += $count;

                continue;
            }

            $value += $count;

            $index = min($buckets - 1, intdiv((int) $start->diffInDays($date), $perBucket));
            $spark[$index] += $count;
        }

        return ['value' => $value, 'previous' => $previous, 'spark' => $spark];
    }

    /** @param array<int, float|int> $values */
    private function median(array $values): ?float
    {
        return $this->percentile($values, 50);
    }

    /**
     * Nearest-rank percentile. Nothing in this file needs interpolation, and
     * nearest-rank always returns a value that actually occurred.
     *
     * @param  array<int, float|int>  $values
     */
    private function percentile(array $values, float $percentile): ?float
    {
        $values = array_values(array_filter($values, fn ($v) => $v !== null));

        if (empty($values)) {
            return null;
        }

        sort($values);

        $rank = (int) ceil($percentile / 100 * count($values));

        return (float) $values[max(0, $rank - 1)];
    }
}
