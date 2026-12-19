<?php

namespace App\Http\Controllers;

use App\Helper\Reply;
use App\Models\Deal;
use App\Models\DealAutomation;
use App\Models\DealAutomationAction;
use App\Models\DealAutomationLog;
use App\Models\EmailTemplate;
use App\Models\Lead;
use App\Models\LeadPipeline;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\AutomationFieldCatalog;
use App\Services\DealAutomationService;
use App\Services\MetaConversionsService;
use App\Support\AutomationV2Feature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DealAutomationController extends AccountBaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->pageTitle = 'app.menu.dealAutomations';
        $this->activeSettingMenu = 'deal_automations';
        $this->middleware(function ($request, $next) {
            return user()->permission('manage_company_setting') !== 'all' ? redirect()->route('profile-settings.index') : $next($request);
        });
    }

    /**
     * List automations with conditions/actions eager-loaded — used by the
     * React Settings/Automation UI. No Blade view owns this route name (the
     * classic list page is SettingsController::deal_automations), so a
     * non-JSON hit just redirects there.
     */
    public function index(Request $request)
    {
        if ($request->wantsJson() || $request->expectsJson()) {
            abort_403(! AutomationV2Feature::enabled());
        }

        $automations = DealAutomation::with(['conditions', 'actions.targetStage', 'actions.emailTemplate'])
            ->listOrder()
            ->get();

        if ($request->wantsJson() || $request->expectsJson()) {
            return Reply::dataOnly(['status' => 'success', 'data' => $automations]);
        }

        return redirect()->route(
            AutomationV2Feature::enabled() ? 'settings-automation.index' : 'company-settings.deal_automations'
        );
    }

    public function create()
    {
        $this->automation = new DealAutomation(['subject_type' => DealAutomation::SUBJECT_DEAL]);
        $this->shareFormData();

        return view('company-settings.deal-automation.edit', $this->data);
    }

    public function store(Request $request)
    {
        $this->assertLegacyAutomationRequest($request);

        $subjectType = $request->subject_type === DealAutomation::SUBJECT_LEAD
            ? DealAutomation::SUBJECT_LEAD
            : DealAutomation::SUBJECT_DEAL;

        $this->validateAutomationRequest($request, $subjectType);

        DB::beginTransaction();

        try {
            $automation = DealAutomation::create([
                'name' => $request->name,
                'category' => $this->resolvedCategory($request),
                'subject_type' => $subjectType,
                'pipeline_id' => $subjectType === DealAutomation::SUBJECT_DEAL ? ($request->pipeline_id ?: null) : null,
                'trigger' => $request->trigger ?: null,
                'date_field' => $this->resolvedTriggerDateField($request),
                'date_recurrence' => $this->resolvedTriggerDateRecurrence($request),
                'meeting_type_ids' => $this->resolvedMeetingTypeIds($request),
                'entry_channel_uuids' => $this->resolvedEntryChannelUuids($request),
                'entry_channel_include_descendants' => $this->resolvedEntryChannelIncludeDescendants($request),
                'wait_duration_value' => $this->resolvedWaitDurationValue($request),
                'wait_duration_unit' => $this->resolvedWaitDurationUnit($request),
                'active' => $request->input('active') ? 1 : 0,
                'priority' => $request->priority,
                'condition_logic' => $request->condition_logic === DealAutomation::CONDITION_LOGIC_ANY
                    ? DealAutomation::CONDITION_LOGIC_ANY
                    : DealAutomation::CONDITION_LOGIC_ALL,
            ]);

            $this->syncConditions($automation, $request);
            $this->syncActions($automation, $request, $subjectType);

            DB::commit();

            if ($request->wantsJson() || $request->expectsJson()) {
                return Reply::successWithData(__('messages.recordSaved'), [
                    'data' => $automation->load(['conditions', 'actions.targetStage', 'actions.emailTemplate']),
                ]);
            }

            return Reply::redirect(route('company-settings.deal_automations'), __('messages.recordSaved'));

        } catch (\Exception $e) {
            DB::rollBack();

            return Reply::error($e->getMessage());
        }
    }

    public function edit($id)
    {
        $this->automation = DealAutomation::with(['conditions', 'actions'])->findOrFail($id);
        $this->shareFormData();

        return view('company-settings.deal-automation.edit', $this->data);
    }

    public function update(Request $request, $id)
    {
        $this->assertLegacyAutomationRequest($request);

        $automation = DealAutomation::findOrFail($id);

        $subjectType = $request->subject_type === DealAutomation::SUBJECT_LEAD
            ? DealAutomation::SUBJECT_LEAD
            : DealAutomation::SUBJECT_DEAL;

        $this->validateAutomationRequest($request, $subjectType);

        DB::beginTransaction();

        try {
            $automation->update([
                'name' => $request->name,
                'category' => $this->resolvedCategory($request),
                'subject_type' => $subjectType,
                'pipeline_id' => $subjectType === DealAutomation::SUBJECT_DEAL ? ($request->pipeline_id ?: null) : null,
                'trigger' => $request->trigger ?: null,
                'date_field' => $this->resolvedTriggerDateField($request),
                'date_recurrence' => $this->resolvedTriggerDateRecurrence($request),
                'meeting_type_ids' => $this->resolvedMeetingTypeIds($request),
                'entry_channel_uuids' => $this->resolvedEntryChannelUuids($request),
                'entry_channel_include_descendants' => $this->resolvedEntryChannelIncludeDescendants($request),
                'wait_duration_value' => $this->resolvedWaitDurationValue($request),
                'wait_duration_unit' => $this->resolvedWaitDurationUnit($request),
                'active' => $request->input('active') ? 1 : 0,
                'priority' => $request->priority,
                'condition_logic' => $request->condition_logic === DealAutomation::CONDITION_LOGIC_ANY
                    ? DealAutomation::CONDITION_LOGIC_ANY
                    : DealAutomation::CONDITION_LOGIC_ALL,
            ]);

            $automation->conditions()->delete();
            $this->syncConditions($automation, $request);

            $automation->actions()->delete();
            $this->syncActions($automation, $request, $subjectType);

            DB::commit();

            if ($request->wantsJson() || $request->expectsJson()) {
                return Reply::successWithData(__('messages.updateSuccess'), [
                    'data' => $automation->load(['conditions', 'actions.targetStage', 'actions.emailTemplate']),
                ]);
            }

            return Reply::redirect(route('company-settings.deal_automations'), __('messages.updateSuccess'));

        } catch (\Exception $e) {
            DB::rollBack();

            return Reply::error($e->getMessage());
        }
    }

    public function destroy($id)
    {
        DealAutomation::destroy($id);

        return Reply::success(__('messages.deleteSuccess'));
    }

    public function changeStatus(Request $request)
    {
        $automation = DealAutomation::findOrFail($request->id);
        $automation->active = $request->status == 'active' ? 1 : 0;
        $automation->save();

        return Reply::success(__('messages.updateSuccess'));
    }

    /**
     * Records an automation can be run on by hand — leads for a lead automation, deals for a deal
     * one (a deal automation scoped to one pipeline only offers that pipeline's deals). Searched as
     * the admin types, so the picker never loads either table whole.
     */
    public function manualRunRecords(Request $request, $id)
    {
        abort_403(! AutomationV2Feature::enabled());

        $automation = DealAutomation::findOrFail($id);
        $search = trim((string) $request->query('q', ''));

        if ($search === '') {
            return Reply::dataOnly(['status' => 'success', 'data' => []]);
        }

        $like = '%'.addcslashes($search, '\\%_').'%';

        if ($automation->subject_type === DealAutomation::SUBJECT_LEAD) {
            $records = Lead::query()
                ->where(fn ($q) => $q->where('client_name', 'like', $like)->orWhere('client_email', 'like', $like))
                ->orderBy('client_name')
                ->limit(20)
                ->get(['id', 'client_name', 'client_email'])
                ->map(fn (Lead $lead) => [
                    'id' => $lead->id,
                    'label' => $lead->client_name,
                    'sublabel' => $lead->client_email,
                ]);
        } else {
            $records = Deal::query()
                ->with('contact:id,client_name,client_email')
                ->when($automation->pipeline_id, fn ($q, $pipelineId) => $q->where('lead_pipeline_id', $pipelineId))
                ->where(fn ($q) => $q->where('name', 'like', $like)
                    ->orWhereHas('contact', fn ($l) => $l->where('client_name', 'like', $like)->orWhere('client_email', 'like', $like)))
                ->orderBy('name')
                ->limit(20)
                ->get(['id', 'name', 'lead_id'])
                ->map(fn (Deal $deal) => [
                    'id' => $deal->id,
                    'label' => $deal->name,
                    'sublabel' => $deal->contact?->client_name,
                ]);
        }

        return Reply::dataOnly(['status' => 'success', 'data' => $records->values()]);
    }

    /**
     * Run one automation by hand on one lead or deal ("Run now"). Rules and outcomes live in
     * DealAutomationService::runManual(); this only finds the record and words the result. The
     * response carries the automation's fresh run stats so the list can update its Runs column
     * without a reload.
     */
    public function runManual(Request $request, $id)
    {
        abort_403(! AutomationV2Feature::enabled());

        $automation = DealAutomation::with(['conditions', 'actions.emailTemplate'])->findOrFail($id);

        $request->validate(['record_id' => ['required', 'integer']]);

        $subject = $automation->subject_type === DealAutomation::SUBJECT_LEAD
            ? Lead::find($request->integer('record_id'))
            : Deal::find($request->integer('record_id'));

        if (! $subject) {
            return response()->json(Reply::error(__('app.automation.manualRun.recordNotFound')), 404);
        }

        try {
            $result = app(DealAutomationService::class)->runManual($subject, $automation);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(Reply::error(__('app.automation.manualRun.failed')), 500);
        }

        $outcome = $result['outcome'];
        $ok = in_array($outcome, [
            DealAutomationService::MANUAL_RAN,
            DealAutomationService::MANUAL_QUEUED,
        ], true);

        $stat = DealAutomationLog::runStats($automation->id)->get($automation->id);

        $payload = [
            'status' => $ok ? 'success' : 'fail',
            'message' => __('app.automation.manualRun.outcomes.'.$outcome),
            'data' => [
                'outcome' => $outcome,
                'run_id' => $result['run_id'],
                'stat' => $stat ? [
                    'automation_id' => $automation->id,
                    'runs' => (int) $stat->runs,
                    'last_run_at' => $stat->last_run_at,
                ] : null,
            ],
        ];

        // Not-run outcomes are an answer ("conditions not met"), not a server fault: 422 lets the
        // client show the reason without treating it as a crash.
        return response()->json($payload, $ok ? 200 : 422);
    }

    /**
     * Paginated, filterable run history for the React Run History screen.
     */
    public function logs(Request $request)
    {
        abort_403(! AutomationV2Feature::enabled());

        $perPage = min(max($request->integer('per_page', 25), 1), 100);

        // Paginate *runs*, not steps: one execution of a three-action
        // automation is one row here, with its three steps nested under it.
        // Status is applied to the derived run status, not individual steps.
        $runs = DB::query()
            ->fromSub($this->runsQuery($this->logFilters($request, exceptStatus: true))->getQuery(), 'runs')
            ->when($request->filled('status'), fn ($q) => $q->whereRaw($this->derivedRunStatusSql().' = ?', [$request->status]))
            ->orderByDesc('executed_at')
            ->paginate($perPage);

        $runIds = collect($runs->items())->pluck('run_id')->all();

        // Every step of the matched runs, filters deliberately not reapplied —
        // filtering to status=failed should surface the runs that failed, but
        // still show what else happened in them.
        $steps = DealAutomationLog::with(['automation:id,name', 'deal:id,name', 'lead:id,client_name'])
            ->whereIn('run_id', $runIds)
            ->orderBy('executed_at')
            ->orderBy('id')
            ->get()
            ->groupBy('run_id');

        $runs->setCollection(
            collect($runs->items())->map(function ($run) use ($steps) {
                $runSteps = $steps->get($run->run_id, collect());
                $first = $runSteps->first();

                return [
                    'run_id' => $run->run_id,
                    'automation_id' => $first?->automation_id,
                    'automation' => $first?->automation,
                    'deal' => $first?->deal,
                    'lead' => $first?->lead,
                    'status' => $this->worstStepStatus($runSteps),
                    'steps_count' => $runSteps->count(),
                    'started_at' => $runSteps->min('executed_at'),
                    'executed_at' => $runSteps->max('executed_at') ?? $run->executed_at,
                    'steps' => $runSteps->map(fn (DealAutomationLog $step) => $this->summarizeLogStep($step))->values(),
                ];
            })->values()
        );

        return Reply::dataOnly(['status' => 'success', 'data' => $runs]);
    }

    /**
     * Structured diagnostics for one log step — fetched on demand when a run
     * history row is expanded, so the list payload stays a step summary.
     */
    public function logDetail($id)
    {
        abort_403(! AutomationV2Feature::enabled());

        $log = DealAutomationLog::findOrFail($id);

        return Reply::dataOnly(['status' => 'success', 'data' => [
            'id' => $log->id,
            'details' => $log->details,
        ]]);
    }

    /**
     * Manually re-send ONE failed Meta conversion event from Run History.
     *
     * Meta sends are never retried automatically (see SendMetaConversionEventJob),
     * so this is the recovery path: it re-sends just this step's event with the
     * event name and value that were originally sent, and records the attempt as
     * its own run. It deliberately does not re-run the automation, touch other
     * actions, or reset any dispatch marker (e.g. payments.automations_dispatched_at).
     */
    public function retryMetaLog($id)
    {
        abort_403(! AutomationV2Feature::enabled());

        $log = DealAutomationLog::findOrFail($id);
        $details = (array) ($log->details ?? []);
        $original = (array) ($details['meta'] ?? []);

        $eventName = $details['event_name'] ?? $original['event_name'] ?? null;
        $value = $details['value'] ?? $original['value'] ?? null;

        if ($log->channel !== 'meta'
            || $log->status !== DealAutomationLog::STATUS_FAILED
            || ($details['stage'] ?? null) !== 'delivery'
            || ! is_string($eventName) || $eventName === ''
            || ! is_numeric($value)) {
            return response()->json(Reply::error('Only a failed Meta delivery step can be retried.'), 422);
        }

        if (! empty($details['resolved_by_log_id'])) {
            return response()->json(Reply::error('This event was already re-sent successfully.'), 409);
        }

        $subject = $log->deal_id
            ? Deal::find($log->deal_id)
            : ($log->lead_id ? Lead::find($log->lead_id) : null);

        if (! $subject) {
            return response()->json(Reply::error('The deal or lead for this step no longer exists.'), 404);
        }

        // A double click must not send the same conversion twice.
        $lockKey = "deal-automation-meta-retry:{$log->id}";
        if (! Cache::add($lockKey, 1, now()->addSeconds(30))) {
            return response()->json(Reply::error('A retry for this step is already in progress.'), 409);
        }

        try {
            $result = app(MetaConversionsService::class)->send($eventName, (float) $value, $subject);
            $success = (bool) ($result['success'] ?? false);

            $description = $success
                ? "Manual retry: Meta Conversion event \"{$eventName}\" accepted by Meta".(isset($result['status_code']) ? " (HTTP {$result['status_code']})" : '')
                : "Manual retry: Meta Conversion event \"{$eventName}\" failed: ".($result['error'] ?? 'unknown error');

            $retryLog = DealAutomationLog::create([
                'company_id' => $log->company_id,
                'deal_id' => $log->deal_id,
                'lead_id' => $log->lead_id,
                'automation_id' => $log->automation_id,
                'run_id' => (string) Str::uuid(),
                'action' => $description,
                'status' => $success ? DealAutomationLog::STATUS_SUCCESS : DealAutomationLog::STATUS_FAILED,
                'channel' => 'meta',
                'details' => [
                    'stage' => 'delivery',
                    'source' => 'manual_retry',
                    'automation_name' => $details['automation_name'] ?? null,
                    'event_name' => $eventName,
                    'value' => (float) $value,
                    'retry_of_log_id' => $log->id,
                    'retried_by_user_id' => user()->id,
                    'meta' => $result,
                ],
                'executed_at' => now(),
            ]);

            if ($success) {
                $log->details = array_merge($details, ['resolved_by_log_id' => $retryLog->id]);
                $log->save();
            }
        } finally {
            Cache::forget($lockKey);
        }

        return Reply::dataOnly(['status' => 'success', 'data' => [
            'success' => $success,
            'log_id' => $retryLog->id,
            'error' => $result['error'] ?? null,
            'status_code' => $result['status_code'] ?? null,
        ]]);
    }

    /**
     * Step summary for the run-history list — omits the heavy `details` blob.
     *
     * @return array<string, mixed>
     */
    protected function summarizeLogStep(DealAutomationLog $step): array
    {
        return [
            'id' => $step->id,
            'automation_id' => $step->automation_id,
            'run_id' => $step->run_id,
            'deal_id' => $step->deal_id,
            'lead_id' => $step->lead_id,
            'action' => $step->action,
            'status' => $step->status,
            'channel' => $step->channel,
            'executed_at' => $step->executed_at,
            'has_details' => ! empty($step->details),
            'automation' => $step->automation,
            'deal' => $step->deal,
            'lead' => $step->lead,
        ];
    }

    /**
     * The shared filter set for the log/stat endpoints. Applied to steps —
     * a run matches when any of its steps does.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function logFilters(Request $request, bool $exceptStatus = false)
    {
        return DealAutomationLog::query()
            ->when($request->filled('automation_id'), fn ($q) => $q->where('automation_id', $request->automation_id))
            ->when(! $exceptStatus && $request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('channel'), fn ($q) => $q->where('channel', $request->channel))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('executed_at', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('executed_at', '<=', $request->date_to));
    }

    /**
     * Collapse step rows into one row per execution. Everything that counts
     * "runs" goes through this, so a multi-action automation stops counting
     * once per action.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $base
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function runsQuery($base)
    {
        // CASE rather than MySQL's `SUM(status = ...)` so the same query runs
        // under the sqlite connection the test suite uses. deal_id/lead_id are
        // constant within a run, so MIN() just picks that shared value.
        return (clone $base)
            ->selectRaw('run_id')
            ->selectRaw('MIN(deal_id) as deal_id, MIN(lead_id) as lead_id')
            ->selectRaw('COUNT(*) as steps')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed_steps', [DealAutomationLog::STATUS_FAILED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as successful_steps', [DealAutomationLog::STATUS_SUCCESS])
            ->selectRaw('MAX(executed_at) as executed_at')
            ->groupBy('run_id');
    }

    /** SQL expression for a run's derived status from grouped step counts. */
    protected function derivedRunStatusSql(): string
    {
        return "CASE WHEN failed_steps > 0 THEN 'failed' WHEN successful_steps = 0 THEN 'skipped' ELSE 'success' END";
    }

    /**
     * A run is only as good as its worst step: one failed action makes the
     * whole run failed, and an all-skipped run is skipped rather than a
     * success it never was.
     *
     * @param  \Illuminate\Support\Collection<int, DealAutomationLog>  $steps
     */
    protected function worstStepStatus($steps): string
    {
        if ($steps->contains('status', DealAutomationLog::STATUS_FAILED)) {
            return DealAutomationLog::STATUS_FAILED;
        }

        if ($steps->isNotEmpty() && ! $steps->contains('status', DealAutomationLog::STATUS_SUCCESS)) {
            return DealAutomationLog::STATUS_SKIPPED;
        }

        return DealAutomationLog::STATUS_SUCCESS;
    }

    /**
     * Aggregate run stats — company-wide, or scoped to one automation via
     * ?automation_id=. Used by Overview.tsx (no id) and AutomationDetail.tsx
     * (with id).
     */
    public function stats(Request $request)
    {
        abort_403(! AutomationV2Feature::enabled());

        $base = DealAutomationLog::query()
            ->when($request->filled('automation_id'), fn ($q) => $q->where('automation_id', $request->automation_id));

        // Every count here is over executions, not the individual action rows
        // that make them up — a three-action automation is one run, not three.
        $totalRuns = $this->countRuns($base);
        $successCount = $this->countRuns($base, fn ($q) => $q->where('failed_steps', 0)->where('successful_steps', '>', 0));
        $lastRun = (clone $base)->orderByDesc('executed_at')->value('executed_at');

        $daily = DB::query()
            ->fromSub($this->runsQuery((clone $base)->where('executed_at', '>=', now()->subDays(6)->startOfDay()))->getQuery(), 'runs')
            ->selectRaw('DATE(executed_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $chart = collect(range(6, 0))->map(function ($daysAgo) use ($daily) {
            $date = now()->subDays($daysAgo)->format('Y-m-d');

            return ['day' => $date, 'value' => (int) ($daily[$date] ?? 0)];
        })->values();

        // Costs two extra grouped queries, so it's only built when the caller
        // asks for it — today that's the Fired-for panel, which is behind a
        // front-end toggle (SHOW_FIRED_FOR) and currently off.
        $firedFor = $request->boolean('fired_for')
            ? $this->firedForBreakdown($base, min(max($request->integer('fired_for_limit', 25), 1), 100))
            : ['rows' => [], 'total' => 0];

        return Reply::dataOnly(['status' => 'success', 'data' => [
            'total_runs' => $totalRuns,
            'success_rate' => $totalRuns > 0 ? round($successCount / $totalRuns * 100, 1) : null,
            'last_run_at' => $lastRun,
            'runs_last_7_days' => $chart,
            'fired_for' => $firedFor['rows'],
            'fired_for_total' => $firedFor['total'],
        ]]);
    }

    /**
     * Count executions matching the filters, optionally narrowed by a
     * condition on the grouped run (e.g. `failed_steps = 0`).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $base
     */
    protected function countRuns($base, ?callable $constrain = null): int
    {
        $query = DB::query()->fromSub($this->runsQuery($base)->getQuery(), 'runs');

        if ($constrain) {
            $constrain($query);
        }

        return $query->count();
    }

    /**
     * Who the automation actually fired for — one entry per deal/lead it ran
     * against, with that record's own run tally, rather than a single opaque
     * "N runs" number. Ordered by run count so the records an automation keeps
     * re-firing on (usually the interesting ones) come first.
     *
     * Names are hydrated in two follow-up queries instead of a join so the
     * grouped aggregate stays a single simple statement — the log table is the
     * only thing that grows here.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $base
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    protected function firedForBreakdown($base, int $limit): array
    {
        // Runs per record, rolled up from the per-run subquery — so a record an
        // automation fired for twice reads as 2, not as its total action count.
        $grouped = DB::query()
            ->fromSub($this->runsQuery($base)->getQuery(), 'runs')
            ->selectRaw('deal_id, lead_id, COUNT(*) as runs')
            ->selectRaw('SUM(CASE WHEN failed_steps > 0 THEN 1 ELSE 0 END) as failed_runs')
            ->selectRaw('SUM(CASE WHEN failed_steps = 0 AND successful_steps > 0 THEN 1 ELSE 0 END) as success_runs')
            ->selectRaw('SUM(steps) as total_steps')
            ->selectRaw('MAX(executed_at) as last_run_at')
            ->groupBy('deal_id', 'lead_id')
            ->orderByDesc('runs')
            ->limit($limit)
            ->get();

        // Distinct subjects overall, so the UI can say "showing 25 of 300".
        // Counted over a grouped subquery rather than MySQL's multi-column
        // COUNT(DISTINCT a, b), which sqlite (the test connection) rejects.
        $total = DB::query()->fromSub(
            (clone $base)->select('deal_id', 'lead_id')->groupBy('deal_id', 'lead_id')->getQuery(),
            'subjects'
        )->count();

        $deals = Deal::with('contact:id,client_name,client_email')
            ->whereIn('id', $grouped->pluck('deal_id')->filter()->all())
            ->get(['id', 'name', 'lead_id'])
            ->keyBy('id');

        $leads = Lead::whereIn('id', $grouped->pluck('lead_id')->filter()->all())
            ->get(['id', 'client_name', 'client_email'])
            ->keyBy('id');

        $rows = $grouped->map(function ($row) use ($deals, $leads) {
            $deal = $row->deal_id ? $deals->get($row->deal_id) : null;
            $lead = $row->lead_id ? $leads->get($row->lead_id) : ($deal?->contact);

            return [
                'subject_type' => $deal ? 'deal' : 'lead',
                'deal_id' => $row->deal_id,
                'lead_id' => $row->lead_id ?: $deal?->lead_id,
                // The record the automation ran against…
                'record_name' => $deal?->name ?? $lead?->client_name,
                // …and the person behind it (a deal's linked contact).
                'person_name' => $lead?->client_name,
                'person_email' => $lead?->client_email,
                'runs' => (int) $row->runs,
                'success_runs' => (int) $row->success_runs,
                'failed_runs' => (int) $row->failed_runs,
                // Actions performed across those runs — the number the old
                // "runs" figure was actually showing.
                'total_steps' => (int) $row->total_steps,
                'last_run_at' => $row->last_run_at,
            ];
        })->values()->all();

        return ['rows' => $rows, 'total' => (int) $total];
    }

    /**
     * Data shared by create()/edit(): pipelines/stages for deal-subject actions,
     * the merge-field catalog for the condition builder, and available templates.
     */
    protected function shareFormData(): void
    {
        $this->pipelines = LeadPipeline::all();
        $this->stages = PipelineStage::all();
        $this->customFields = AutomationFieldCatalog::dealCustomFields();
        $this->leadCustomFields = AutomationFieldCatalog::leadCustomFields();
        $this->hibarrFields = AutomationFieldCatalog::HIBARR_FIELDS;
        $this->leadMarketingFields = AutomationFieldCatalog::LEAD_MARKETING_FIELDS;
        $this->leadFinancial = AutomationFieldCatalog::leadFinancial((int) company()->id);
        $this->relatedFields = AutomationFieldCatalog::RELATED_FIELDS;
        $this->leadFields = AutomationFieldCatalog::LEAD_FIELDS;
        // The classic builder only has a free-text Value box, so it keeps the four fields it always
        // had, labelled with the id they expect. The React builder offers the full list as dropdowns.
        $this->leadSettableFields = [
            'temperature' => 'Lead Temperature',
            'category_id' => 'Lead Category (ID)',
            'lead_lifecycle_status_id' => 'Lead Status (ID)',
            'lead_owner' => 'Lead Owner (User ID)',
        ];
        $this->emailTemplates = EmailTemplate::orderBy('name')->get();
        $this->assignmentTypes = AutomationFieldCatalog::ASSIGNMENT_TYPES;
        $this->recipientTypes = AutomationFieldCatalog::RECIPIENT_TYPES;
        $this->novaRecipientTypes = AutomationFieldCatalog::NOVA_RECIPIENT_TYPES;
        $this->dueDateDeltaUnits = AutomationFieldCatalog::DUE_DATE_DELTA_UNITS;
        $this->dateFields = AutomationFieldCatalog::DATE_FIELDS;
        $this->dateRecurrences = AutomationFieldCatalog::DATE_RECURRENCES;
        $this->waitDurationUnits = AutomationFieldCatalog::WAIT_DURATION_UNITS;
        $this->users = User::allEmployees(null, false);
        $this->metaEventNames = AutomationFieldCatalog::knownMetaEventNames();
    }

    /**
     * The date_field column is only meaningful for trigger = 'date_based' —
     * cleared for every other trigger so stale config never lingers.
     */
    protected function resolvedTriggerDateField(Request $request): ?string
    {
        return $request->trigger === DealAutomation::TRIGGER_DATE_BASED
            ? ($request->trigger_date_field ?: null)
            : null;
    }

    /**
     * Meeting-type scope — only meaningful for trigger = 'meeting_attended';
     * cleared for every other trigger. An empty selection is stored as null,
     * meaning "every meeting type".
     *
     * @return array<int, int>|null
     */
    protected function resolvedMeetingTypeIds(Request $request): ?array
    {
        if ($request->trigger !== DealAutomation::TRIGGER_MEETING_ATTENDED) {
            return null;
        }

        $ids = collect($request->input('trigger_meeting_type_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $ids === [] ? null : $ids;
    }

    /**
     * Channel scope: only meaningful for trigger = 'lead_entry_received'; cleared for every other
     * trigger. An empty selection is stored as null, meaning "every channel". Uuids are OL's, so
     * they are checked for shape only (the CRM does not own the channel list).
     *
     * @return array<int, string>|null
     */
    protected function resolvedEntryChannelUuids(Request $request): ?array
    {
        if ($request->trigger !== DealAutomation::TRIGGER_LEAD_ENTRY_RECEIVED) {
            return null;
        }

        $uuids = collect($request->input('trigger_entry_channel_uuids', []))
            ->map(fn ($uuid) => strtolower(trim((string) $uuid)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $uuids === [] ? null : $uuids;
    }

    /** On unless explicitly switched off; only meaningful for lead_entry_received. */
    protected function resolvedEntryChannelIncludeDescendants(Request $request): bool
    {
        return $request->trigger !== DealAutomation::TRIGGER_LEAD_ENTRY_RECEIVED
            || $request->boolean('trigger_entry_channel_include_descendants', true);
    }

    protected function resolvedTriggerDateRecurrence(Request $request): ?string
    {
        return $request->trigger === DealAutomation::TRIGGER_DATE_BASED
            ? ($request->trigger_date_recurrence ?: null)
            : null;
    }

    /**
     * Wait config: value drives everything — a missing/zero value means "no
     * wait" and the unit is cleared with it. Unit defaults to days when a
     * value is set without one.
     */
    protected function resolvedWaitDurationValue(Request $request): ?int
    {
        return $request->filled('wait_duration_value') ? (int) $request->wait_duration_value : null;
    }

    protected function resolvedWaitDurationUnit(Request $request): ?string
    {
        if (! $request->filled('wait_duration_value')) {
            return null;
        }

        return in_array($request->wait_duration_unit, array_keys(AutomationFieldCatalog::WAIT_DURATION_UNITS))
            ? $request->wait_duration_unit
            : 'days';
    }

    /**
     * Trigger keys valid for $subjectType — matches the frontend's
     * TRIGGER_SUBJECT map (resources/js/Pages/Settings/Automation/shared.ts)
     * exactly. Without this, a request could save e.g. subject_type=lead
     * with trigger=deal_created_api; the API write paths only ever emit
     * the trigger matching the subject they actually wrote, so a mismatched
     * automation would silently never fire.
     *
     * @return array<int, string>
     */
    protected function allowedTriggersFor(string $subjectType): array
    {
        $anyTriggers = [
            'custom_field_updated',
            DealAutomation::TRIGGER_MEETING_ATTENDED,
            DealAutomation::TRIGGER_DATE_BASED,
            DealAutomation::TRIGGER_MANUAL,
        ];

        $dealTriggers = [
            'deal_created', 'deal_updated', 'followup_created',
            DealAutomation::TRIGGER_DEAL_PAYMENT_RECEIVED,
            DealAutomation::TRIGGER_DEAL_CREATED_API,
            DealAutomation::TRIGGER_DEAL_UPDATED_API,
        ];

        $leadTriggers = [
            'lead_created', 'lead_updated',
            DealAutomation::TRIGGER_LEAD_FOLLOWUP_CREATED,
            DealAutomation::TRIGGER_LEAD_CREATED_API,
            DealAutomation::TRIGGER_LEAD_UPDATED_API,
            DealAutomation::TRIGGER_FINANCIAL_ASSESSMENT_FINALISED,
            DealAutomation::TRIGGER_FINANCIAL_ASSESSMENT_VERIFIED,
            DealAutomation::TRIGGER_FINANCIAL_ASSESSMENT_STALE,
            DealAutomation::TRIGGER_LEAD_ENTRY_RECEIVED,
        ];

        return array_merge(
            $anyTriggers,
            $subjectType === DealAutomation::SUBJECT_LEAD ? $leadTriggers : $dealTriggers
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function validationRules(string $subjectType): array
    {
        $allowedActionTypes = $subjectType === DealAutomation::SUBJECT_LEAD
            ? AutomationFieldCatalog::LEAD_ACTION_TYPES
            : AutomationFieldCatalog::DEAL_ACTION_TYPES;

        return [
            'name' => 'required|string|max:255',
            'category' => 'nullable|string|max:100',
            'subject_type' => ['required', Rule::in([DealAutomation::SUBJECT_DEAL, DealAutomation::SUBJECT_LEAD])],
            'pipeline_id' => 'nullable|exists:lead_pipelines,id',
            'trigger' => ['nullable', Rule::in($this->allowedTriggersFor($subjectType))],
            'trigger_date_field' => ['required_if:trigger,'.DealAutomation::TRIGGER_DATE_BASED, 'nullable', 'string'],
            'trigger_date_recurrence' => ['required_if:trigger,'.DealAutomation::TRIGGER_DATE_BASED, 'nullable', Rule::in(array_keys(AutomationFieldCatalog::DATE_RECURRENCES))],
            'trigger_meeting_type_ids' => ['nullable', 'array'],
            'trigger_meeting_type_ids.*' => ['integer', Rule::exists('meeting_types', 'id')->where('company_id', company()->id)],
            'trigger_entry_channel_uuids' => ['nullable', 'array'],
            'trigger_entry_channel_uuids.*' => ['uuid'],
            'trigger_entry_channel_include_descendants' => ['nullable', 'boolean'],
            'wait_duration_value' => 'nullable|integer|min:1|max:3650',
            'wait_duration_unit' => ['nullable', Rule::in(array_keys(AutomationFieldCatalog::WAIT_DURATION_UNITS))],
            'priority' => 'required|integer',
            'condition_logic' => ['nullable', Rule::in([DealAutomation::CONDITION_LOGIC_ALL, DealAutomation::CONDITION_LOGIC_ANY])],
            'conditions' => 'array',
            'conditions.*.field' => 'required|string|max:255',
            'conditions.*.operator' => ['required', Rule::in(['=', '>', '<', 'contains', 'exists', 'changed'])],
            'conditions.*.value' => 'nullable|string|max:65535',
            'actions' => 'required|array|min:1',
            'actions.*.action_type' => ['required', Rule::in($allowedActionTypes)],
            'actions.*.target_stage_id' => 'required_if:actions.*.action_type,stage_transition|nullable|exists:pipeline_stages,id',
            'actions.*.field_name' => 'required_if:actions.*.action_type,set_field_value|nullable|string',
            'actions.*.field_value' => 'required_if:actions.*.action_type,set_field_value|nullable|string',
            'actions.*.email_template_id' => 'required_if:actions.*.action_type,send_email|nullable|exists:email_templates,id',
            'actions.*.recipient_types' => 'required_if:actions.*.action_type,send_email,send_nova_message|nullable|array|min:1',
            'actions.*.recipient_types.*' => [
                Rule::in(array_keys(AutomationFieldCatalog::RECIPIENT_TYPES)),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (preg_match('/^actions\.(\d+)\.recipient_types\./', $attribute, $matches)) {
                        $actionType = request()->input("actions.{$matches[1]}.action_type");
                        if ($actionType === 'send_nova_message' && ! array_key_exists((string) $value, AutomationFieldCatalog::NOVA_RECIPIENT_TYPES)) {
                            $fail("The recipient type '{$value}' is not supported for Nova messages.");
                        }
                    }
                },
            ],
            'actions.*.recipient_user_ids' => 'nullable|array',
            'actions.*.recipient_user_ids.*' => [
                'exists:users,id',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (preg_match('/^actions\.(\d+)\.recipient_user_ids\./', $attribute, $matches)) {
                        $actionType = request()->input("actions.{$matches[1]}.action_type");
                        if ($actionType === 'send_nova_message') {
                            $recipientUser = User::find($value);
                            if (! AutomationFieldCatalog::isAllowedNovaEmail($recipientUser?->email)) {
                                $label = $recipientUser?->name ?? "#{$value}";
                                $fail("User {$label} does not have an @".AutomationFieldCatalog::NOVA_ALLOWED_EMAIL_DOMAIN.' email address and cannot receive Nova messages.');
                            }
                        }
                    }
                },
            ],
            'actions.*.recipient_emails' => [
                'nullable',
                'string',
                'max:2000',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && trim($value) !== '' && preg_match('/^actions\.(\d+)\.recipient_emails$/', $attribute, $matches)) {
                        $actionType = request()->input("actions.{$matches[1]}.action_type");
                        if ($actionType === 'send_nova_message') {
                            $parsed = AutomationFieldCatalog::parseNovaEmailTokens($value);
                            if (! empty($parsed['invalid'])) {
                                $fail('Nova recipients must be valid @'.AutomationFieldCatalog::NOVA_ALLOWED_EMAIL_DOMAIN.' email addresses. Invalid: '.implode(', ', $parsed['invalid']));
                            }
                        }
                    }
                },
            ],
            'actions.*.title' => 'required_if:actions.*.action_type,create_task|nullable|string|max:255',
            'actions.*.content' => [
                'required_if:actions.*.action_type,create_note,send_nova_message',
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && preg_match('/^actions\.(\d+)\.content$/', $attribute, $matches)) {
                        $actionType = request()->input("actions.{$matches[1]}.action_type");
                        if ($actionType === 'send_nova_message' && mb_strlen($value) > 5000) {
                            $fail('Nova message content may not exceed 5000 characters.');
                        }
                    }
                },
            ],
            'actions.*.assignee_type' => ['required_if:actions.*.action_type,create_task', 'nullable', Rule::in(array_keys(AutomationFieldCatalog::ASSIGNMENT_TYPES))],
            'actions.*.assignee_user_id' => 'required_if:actions.*.assignee_type,specific_user|nullable|exists:users,id',
            'actions.*.assigner_type' => ['nullable', Rule::in(array_keys(AutomationFieldCatalog::ASSIGNMENT_TYPES))],
            'actions.*.assigner_user_id' => 'required_if:actions.*.assigner_type,specific_user|nullable|exists:users,id',
            'actions.*.due_date_delta_value' => 'nullable|integer|min:1|max:3650',
            'actions.*.due_date_delta_unit' => ['nullable', Rule::in(array_keys(AutomationFieldCatalog::DUE_DATE_DELTA_UNITS))],
            // Browsers' native <input type="time"> can hand back either
            // "H:i" or "H:i:s" (seconds present or not, depending on
            // browser/OS) — accept both rather than fighting it; downstream
            // consumption (DealAutomationService::performCreateTask() via
            // Carbon::parse()) already handles either format fine.
            'actions.*.due_time' => 'nullable|date_format:H:i,H:i:s',
            'actions.*.meta_event_name' => 'required_if:actions.*.action_type,meta_conversion|nullable|string|max:255',
            'actions.*.meta_event_value' => 'nullable|numeric|min:0',
            'actions.*.meta_event_value_source' => ['nullable', Rule::in([DealAutomationAction::META_VALUE_SOURCE_FIXED, DealAutomationAction::META_VALUE_SOURCE_DEAL_VALUE])],
            'actions.*.wait_duration_value' => 'nullable|integer|min:1|max:3650',
            'actions.*.wait_duration_unit' => ['nullable', Rule::in(array_keys(AutomationFieldCatalog::WAIT_DURATION_UNITS))],
            'actions.*.assign_strategy' => ['required_if:actions.*.action_type,assign_lead_owner', 'nullable', Rule::in(array_keys(AutomationFieldCatalog::OWNER_STRATEGIES))],
            'actions.*.assign_user_id' => ['required_if:actions.*.assign_strategy,specific_user', 'required_if:actions.*.action_type,assign_relationship_manager', 'nullable', Rule::exists('users', 'id')->where('company_id', company()->id)],
            'actions.*.assign_pool_id' => ['required_if:actions.*.assign_strategy,round_robin', 'nullable', Rule::exists('lead_assignment_pools', 'id')->where('company_id', company()->id)],
            'actions.*.assign_when_owned' => ['nullable', Rule::in(array_keys(AutomationFieldCatalog::WHEN_OWNED_OPTIONS))],
            'actions.*.assign_notify' => ['nullable', 'boolean'],
            'actions.*.assign_can_see_commission' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Validate a create/update request, answering every failure with a message that
     * names the step and says what to do (see validation.automation in the lang files).
     *
     * Actions are reduced to the fields their type owns first: the builder keeps every
     * field a step has ever had, so without this a leftover value from a previous step
     * type (e.g. "assign owner → specific user" on a step switched to "Meta conversion")
     * would trip a cross-field rule and reject a save for a reason the user can't see.
     */
    protected function validateAutomationRequest(Request $request, string $subjectType): void
    {
        $actions = $request->input('actions');

        if (is_array($actions)) {
            $request->merge([
                'actions' => array_map(
                    fn ($action) => is_array($action) ? AutomationFieldCatalog::normalizeAction($action) : $action,
                    $actions
                ),
            ]);
        }

        $validator = Validator::make(
            $request->all(),
            $this->validationRules($subjectType),
            $this->validationMessages(),
            $this->validationAttributes(),
        );

        $validator->after(function ($validator) use ($request, $subjectType) {
            if ($subjectType === DealAutomation::SUBJECT_LEAD) {
                $this->validateLeadSetFieldActions($validator, (array) $request->input('actions', []));
            }
        });

        $validator->validate();
    }

    /**
     * @return array<string, string>
     */
    protected function validationMessages(): array
    {
        $m = fn (string $key) => __("validation.automation.{$key}");

        return [
            'name.required' => $m('name_required'),
            'priority.required' => $m('priority_required'),
            'priority.integer' => $m('priority_required'),
            'actions.required' => $m('actions_required'),
            'actions.min' => $m('actions_required'),
            'trigger_date_field.required_if' => $m('trigger_date_field_required'),
            'trigger_date_recurrence.required_if' => $m('trigger_date_recurrence_required'),
            'conditions.*.field.required' => $m('condition_field_required'),
            'actions.*.action_type.required' => $m('action_type_required'),
            'actions.*.action_type.in' => $m('action_type_invalid'),
            'actions.*.target_stage_id.required_if' => $m('target_stage_required'),
            'actions.*.field_name.required_if' => $m('field_name_required'),
            'actions.*.field_value.required_if' => $m('field_value_required'),
            'actions.*.email_template_id.required_if' => $m('email_template_required'),
            'actions.*.recipient_types.required_if' => $m('recipients_required'),
            'actions.*.recipient_types.min' => $m('recipients_required'),
            'actions.*.title.required_if' => $m('task_title_required'),
            'actions.*.content.required_if' => $m('note_content_required'),
            'actions.*.assignee_type.required_if' => $m('task_assignee_required'),
            'actions.*.assignee_user_id.required_if' => $m('task_assignee_user_required'),
            'actions.*.assigner_user_id.required_if' => $m('task_assigner_user_required'),
            'actions.*.due_date_delta_value.min' => $m('due_date_invalid'),
            'actions.*.due_date_delta_value.integer' => $m('due_date_invalid'),
            'actions.*.due_time.date_format' => $m('due_time_invalid'),
            'actions.*.meta_event_name.required_if' => $m('meta_event_name_required'),
            'actions.*.meta_event_value.numeric' => $m('meta_event_value_invalid'),
            'actions.*.meta_event_value.min' => $m('meta_event_value_invalid'),
            'actions.*.wait_duration_value.min' => $m('wait_invalid'),
            'actions.*.wait_duration_value.integer' => $m('wait_invalid'),
            'actions.*.assign_strategy.required_if' => $m('assign_strategy_required'),
            'actions.*.assign_user_id.required_if' => $m('assign_user_required'),
            'actions.*.assign_pool_id.required_if' => $m('assign_pool_required'),
        ];
    }

    /**
     * Readable names for the fields a generic rule message ("The :attribute must be…") can name.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        $attributes = __('validation.automation.attributes');

        return is_array($attributes) ? $attributes : [];
    }

    /**
     * Lead "Set field value" steps may only write the fields in LEAD_SETTABLE_FIELDS, and
     * a dropdown-backed field only a value that exists — the model casts throw on a bad
     * enum value, and a missing lookup row would silently orphan the lead.
     *
     * @param  array<int|string, mixed>  $actions
     */
    protected function validateLeadSetFieldActions($validator, array $actions): void
    {
        $enums = AutomationFieldCatalog::leadSettableEnumOptions();
        $keys = array_keys($actions);

        foreach (array_values($actions) as $i => $action) {
            if (! is_array($action) || ($action['action_type'] ?? null) !== 'set_field_value') {
                continue;
            }

            $field = $action['field_name'] ?? null;
            $value = $action['field_value'] ?? null;

            if (! is_string($field) || $field === '' || $value === null || $value === '') {
                continue; // the required_if rules already report a missing field or value
            }

            $position = $i + 1;
            $label = AutomationFieldCatalog::LEAD_SETTABLE_FIELDS[$field] ?? $field;

            if (! array_key_exists($field, AutomationFieldCatalog::LEAD_SETTABLE_FIELDS)) {
                $validator->errors()->add("actions.{$keys[$i]}.field_name", __('validation.automation.lead_field_not_settable', ['position' => $position, 'field' => $field]));

                continue;
            }

            $invalid = false;

            if (isset($enums[$field])) {
                $invalid = ! in_array((string) $value, $enums[$field], true);
            } elseif (isset(AutomationFieldCatalog::LEAD_SETTABLE_MULTI_LOOKUPS[$field])) {
                $ids = AutomationFieldCatalog::parseIdList($value);
                $model = AutomationFieldCatalog::LEAD_SETTABLE_MULTI_LOOKUPS[$field];
                $invalid = $ids === [] || $model::query()->whereKey($ids)->count() !== count($ids);
            } elseif (isset(AutomationFieldCatalog::LEAD_SETTABLE_LOOKUPS[$field])) {
                $model = AutomationFieldCatalog::LEAD_SETTABLE_LOOKUPS[$field];
                $invalid = ! is_numeric($value) || ! $model::query()->whereKey((int) $value)->exists();
            } elseif (! in_array($field, ['note', 'address'], true)) {
                $invalid = mb_strlen((string) $value) > 255;
            }

            if ($invalid) {
                $validator->errors()->add("actions.{$keys[$i]}.field_value", __('validation.automation.lead_field_value_invalid', ['position' => $position, 'field' => __($label)]));
            }
        }
    }

    protected function resolvedCategory(Request $request): ?string
    {
        $category = trim((string) $request->input('category', ''));

        return $category === '' ? null : Str::limit($category, 100, '');
    }

    protected function syncConditions(DealAutomation $automation, Request $request): void
    {
        if (! $request->has('conditions')) {
            return;
        }

        foreach ($request->conditions as $condition) {
            if (! empty($condition['field'])) {
                $automation->conditions()->create([
                    'field' => $condition['field'],
                    'operator' => $condition['operator'],
                    'value' => $condition['value'] ?? '',
                ]);
            }
        }
    }

    /**
     * The assign_lead_owner config, stored in the action's payload column.
     *
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    protected function assignOwnerPayload(array $action): array
    {
        $strategy = $action['assign_strategy'] ?? 'specific_user';

        return [
            'strategy' => $strategy,
            'user_id' => $strategy === 'specific_user' ? (int) ($action['assign_user_id'] ?? 0) ?: null : null,
            'pool_id' => $strategy === 'round_robin' ? (int) ($action['assign_pool_id'] ?? 0) ?: null : null,
            'when_owned' => in_array($action['assign_when_owned'] ?? null, array_keys(AutomationFieldCatalog::WHEN_OWNED_OPTIONS), true)
                ? $action['assign_when_owned']
                : 'skip',
            'notify' => ! empty($action['assign_notify']),
        ];
    }

    /**
     * The assign_relationship_manager config, stored in the action's payload column.
     * Commission visibility is off unless the author turns it on (decision D14).
     *
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    protected function assignRelationshipManagerPayload(array $action): array
    {
        return [
            'user_id' => (int) ($action['assign_user_id'] ?? 0) ?: null,
            'can_see_commission' => ! empty($action['assign_can_see_commission']),
        ];
    }

    protected function syncActions(DealAutomation $automation, Request $request, string $subjectType): void
    {
        $allowedActionTypes = $subjectType === DealAutomation::SUBJECT_LEAD
            ? AutomationFieldCatalog::LEAD_ACTION_TYPES
            : AutomationFieldCatalog::DEAL_ACTION_TYPES;

        foreach ($request->actions as $action) {
            $actionType = $action['action_type'] ?? $allowedActionTypes[0];

            if (! in_array($actionType, $allowedActionTypes)) {
                continue;
            }

            $isTaskOrNote = in_array($actionType, ['create_task', 'create_note']);
            $isSendEmail = $actionType === 'send_email';
            $isSendNova = $actionType === 'send_nova_message';
            $hasRecipients = $isSendEmail || $isSendNova;
            $hasTitleAndContent = $isTaskOrNote || $isSendNova;
            $isCreateTask = $actionType === 'create_task';
            $isMetaConversion = $actionType === 'meta_conversion';
            $isWait = $actionType === 'wait';
            $isAssignOwner = $actionType === 'assign_lead_owner';
            $isAssignRm = $actionType === 'assign_relationship_manager';
            $defaultRecipient = $isSendNova
                ? [$subjectType === DealAutomation::SUBJECT_LEAD ? 'lead_owner' : 'deal_agent']
                : ['client'];
            $recipientTypes = $hasRecipients ? array_values((array) ($action['recipient_types'] ?? $defaultRecipient)) : null;

            $automation->actions()->create([
                'action_type' => $actionType,
                'target_stage_id' => $actionType === 'stage_transition' ? ($action['target_stage_id'] ?? null) : null,
                'target_pipeline_id' => $actionType === 'stage_transition' ? ($action['target_pipeline_id'] ?? null) : null,
                // The React builder sends a real boolean (false must stay off — isset() would
                // read it as set); the classic form only submits the checkbox when ticked.
                'forward_only' => $actionType === 'stage_transition' && filter_var($action['forward_only'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'field_name' => $actionType === 'set_field_value' ? ($action['field_name'] ?? null) : null,
                'field_value' => $actionType === 'set_field_value' ? ($action['field_value'] ?? null) : null,
                'email_template_id' => $isSendEmail ? ($action['email_template_id'] ?? null) : null,
                'recipient_types' => $recipientTypes,
                'recipient_user_ids' => $hasRecipients && in_array('specific_user', $recipientTypes ?? [])
                    ? array_values(array_map('intval', (array) ($action['recipient_user_ids'] ?? [])))
                    : null,
                'recipient_emails' => $hasRecipients && in_array('custom_email', $recipientTypes ?? [])
                    ? ($action['recipient_emails'] ?? null)
                    : null,
                'title' => $hasTitleAndContent ? ($action['title'] ?? null) : null,
                'content' => $hasTitleAndContent ? ($action['content'] ?? null) : null,
                'assignee_type' => $actionType === 'create_task' ? ($action['assignee_type'] ?? null) : null,
                'assignee_user_id' => $actionType === 'create_task' && ($action['assignee_type'] ?? null) === 'specific_user' ? ($action['assignee_user_id'] ?? null) : null,
                'assigner_type' => $isTaskOrNote ? ($action['assigner_type'] ?? null) : null,
                'assigner_user_id' => $isTaskOrNote && ($action['assigner_type'] ?? null) === 'specific_user' ? ($action['assigner_user_id'] ?? null) : null,
                'due_date_delta_value' => $isCreateTask ? ($action['due_date_delta_value'] ?? null) : null,
                'due_date_delta_unit' => $isCreateTask ? ($action['due_date_delta_unit'] ?? 'days') : null,
                'due_time' => $isCreateTask ? ($action['due_time'] ?? null) : null,
                'meta_event_name' => $isMetaConversion ? ($action['meta_event_name'] ?? null) : null,
                'meta_event_value' => $isMetaConversion ? ($action['meta_event_value'] ?? null) : null,
                // "Deal value" only exists for a deal-subject automation; a lead has none.
                'meta_event_value_source' => $isMetaConversion && $subjectType === DealAutomation::SUBJECT_DEAL
                    && ($action['meta_event_value_source'] ?? null) === DealAutomationAction::META_VALUE_SOURCE_DEAL_VALUE
                    ? DealAutomationAction::META_VALUE_SOURCE_DEAL_VALUE
                    : null,
                'payload' => $isAssignOwner
                    ? $this->assignOwnerPayload($action)
                    : ($isAssignRm ? $this->assignRelationshipManagerPayload($action) : null),
                'wait_duration_value' => $isWait ? ($action['wait_duration_value'] ?? null) : null,
                'wait_duration_unit' => $isWait && ! empty($action['wait_duration_value'])
                    ? (in_array($action['wait_duration_unit'] ?? null, array_keys(AutomationFieldCatalog::WAIT_DURATION_UNITS))
                        ? $action['wait_duration_unit']
                        : 'days')
                    : null,
            ]);
        }
    }

    /**
     * When automation v2 is off, reject create/update payloads that use v2-only
     * subject types, triggers, waits, or action types — legacy Blade UI stays
     * on deal stage/set-field/lock automations only.
     */
    protected function assertLegacyAutomationRequest(Request $request): void
    {
        if (AutomationV2Feature::enabled()) {
            return;
        }

        $subjectType = $request->subject_type === DealAutomation::SUBJECT_LEAD
            ? DealAutomation::SUBJECT_LEAD
            : DealAutomation::SUBJECT_DEAL;

        abort_403($subjectType !== DealAutomation::SUBJECT_DEAL);

        abort_403(in_array($request->trigger, [
            'lead_created',
            'lead_updated',
            DealAutomation::TRIGGER_LEAD_FOLLOWUP_CREATED,
            DealAutomation::TRIGGER_MEETING_ATTENDED,
            DealAutomation::TRIGGER_DEAL_PAYMENT_RECEIVED,
            DealAutomation::TRIGGER_DATE_BASED,
            DealAutomation::TRIGGER_LEAD_CREATED_API,
            DealAutomation::TRIGGER_LEAD_UPDATED_API,
            DealAutomation::TRIGGER_DEAL_CREATED_API,
            DealAutomation::TRIGGER_DEAL_UPDATED_API,
            DealAutomation::TRIGGER_MANUAL,
        ], true));

        abort_403($request->filled('wait_duration_value'));

        foreach ($request->input('actions', []) as $action) {
            $type = $action['action_type'] ?? 'stage_transition';
            abort_403(! AutomationV2Feature::supportsActionType($type));
        }
    }
}
