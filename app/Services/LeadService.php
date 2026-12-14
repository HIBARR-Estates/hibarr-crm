<?php

namespace App\Services;

use App\Models\CustomField;
use App\Models\CustomFieldCategory;
use App\Models\CustomFieldGroup;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Models\PipelineStage;
use App\Models\Task;
use App\Models\TaskboardColumn;
use App\Models\User;
use App\Services\FinancialAssessment\LeadFinancialFilters;
use App\Services\Visibility\Ability;
use App\Services\Visibility\Entity;
use App\Services\Visibility\FollowUpAccess;
use App\Services\Visibility\LeadAccess;
use App\Services\Visibility\RecordAccessPresenter;
use App\Services\Visibility\RecordScope;
use App\Services\Visibility\RecordVisibility;
use App\Support\ExclusionFilter;
use App\Support\LeadSearchQuery;
use App\Support\TaskWallClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LeadService
{
    /**
     * Every query param applyFilters() understands. Single source of truth for the
     * Leads index whitelist and for sanitising saved-view filter payloads.
     */
    public const FILTER_KEYS = [
        'search',
        'lead_type',
        'start_date',
        'end_date',
        'lead_source',
        'lead_origin',
        'category_id',
        'lead_owner_id',
        'relationship_manager_id',
        'added_by_id',
        'referred_by_agent_id',
        'lifecycle_status_id',
        'qualification_segment_key',
        'qualification_answer_values',
        'language',
        'temperature',
        'preferred_contact_time',
        'gender',
        'age_range',
        'nationality',
        'country',
        'has_joined_the_facebook_group',
        'has_registered_for_the_webinar',
        'has_attended_the_webinar',
        'has_joined_the_whatsapp_group',
        'min_contact_score',
        'max_contact_score',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'utm_audience',
        'next_action',
        'contact_status',
        // Financial assessment filters (LeadFinancialFilters; ignored while the feature flag is off).
        'fa_has',
        'fa_verified',
        'fa_age_days_max',
        'fa_type',
        'fa_certainty',
        'min_fa_available_now',
        'max_fa_available_now',
        'min_fa_income_monthly',
        'max_fa_income_monthly',
        'min_fa_disposable_monthly',
        'max_fa_disposable_monthly',
    ];

    /**
     * Urgency buckets the Next Action column can be filtered by. `not_overdue`
     * is everything except Overdue: due later, or nothing planned at all.
     */
    public const NEXT_ACTION_BUCKETS = ['overdue', 'today', 'week', 'none', 'not_overdue'];

    /**
     * How a multi-value filter reads its values, sent as the companion param
     * `<key>_mode`. No mode means "is one of" (the original behaviour).
     *  - not_in: everything except the values — leads with no value still match
     *  - empty:  the lead has no value at all (values are ignored)
     *  - any:    the lead has some value (values are ignored)
     */
    public const FILTER_MODES = ['not_in', 'empty', 'any'];

    /**
     * Modes a filter offers where that is fewer than "not in" and "empty" (the
     * default) or more. The filter modal's field config is the contract: a mode
     * it does not offer would filter with no chip, badge or switch to show it,
     * so it is ignored here and dropped from saved views.
     */
    private const MODE_FILTER_MODES = [
        'lead_owner_id' => ['not_in', 'empty', 'any'],
        'relationship_manager_id' => ['not_in', 'empty', 'any'],
        'referred_by_agent_id' => ['not_in', 'empty', 'any'],
        'added_by_id' => ['not_in'],
        'contact_score' => ['empty'],
        // "Has no line of these types" — a lead with no assessment has none, so it matches too.
        'fa_type' => ['not_in'],
    ];

    /**
     * The modes a `<key>_mode` may carry. Custom fields (`cf_12`) and every
     * other multi-value filter take "not in" and "empty".
     *
     * @return list<string>
     */
    public static function modesFor(string $key): array
    {
        return self::MODE_FILTER_MODES[$key] ?? ['not_in', 'empty'];
    }

    /** Filters that accept the `<key>_mode` companion param. */
    public const MODE_FILTER_KEYS = [
        'lead_source',
        'lead_origin',
        'category_id',
        'lead_owner_id',
        'relationship_manager_id',
        'added_by_id',
        'referred_by_agent_id',
        'lifecycle_status_id',
        'language',
        'temperature',
        'preferred_contact_time',
        'gender',
        'age_range',
        'nationality',
        'country',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'utm_audience',
        // Contact score only takes `empty` ("no score"); the qualification
        // answers take `not_in` (answer is not X) and `empty` (no answer yet).
        'contact_score',
        'qualification_answer_values',
        'fa_type',
    ];

    /** Option-valued custom field types that can appear in the Leads filter modal. */
    public const OPTION_CUSTOM_FIELD_TYPES = [
        'select',
        'radio',
        'checkbox',
        'multiselect',
    ];

    /** URL / saved-view key prefix for custom field filters (`cf_{id}`). */
    public const CUSTOM_FIELD_FILTER_PREFIX = 'cf_';

    public function __construct(
        private readonly LeadCoreFieldsService $coreFieldsService,
    ) {}

    /**
     * Get paginated leads with optimized queries
     */
    public function getPaginatedLeads(Request $request, $dataTable = null): LengthAwarePaginator
    {
        $viewPermission = user()->permission('view_lead');

        // Q2: eager-load only relations the Leads Index actually consumes.
        // - leadOwner: lead owner column (image_url, name)
        // - addedBy: edit-from-Index modal reads lead.added_by.id
        // - leadSource / category: table columns
        // The lifecycle column uses the lead_lifecycle_status_id scalar + the
        // leadLifecycleStatuses page prop (not the lifecycleStatus relation).
        // Custom field values are fetched on edit open (M4/S3), not per row.
        $query = Lead::query()
            ->with([
                'leadOwner:id,name,email,image',
                'addedBy:id,name,email',
                'leadSource:id,type',
                'category:id,category_name',
                'categories:id,category_name',
            ])
            ->select([
                'leads.id', 'leads.company_id', 'leads.client_name', 'leads.client_email',
                'leads.company_name', 'leads.mobile', 'leads.created_at', 'leads.updated_at',
                'leads.lead_owner', 'leads.added_by', 'leads.source_id', 'leads.category_id', 'leads.client_id',
                'leads.lead_lifecycle_status_id', 'leads.referred_by_agent_id',
                'leads.salutation', 'leads.gender', 'leads.temperature', 'leads.preferred_contact_time', 'leads.preferred_contact_times', 'leads.address', 'leads.city', 'leads.state',
                'leads.country', 'leads.postal_code', 'leads.website', 'leads.cell', 'leads.office',
                'leads.languages', 'leads.date_of_birth', 'leads.age', 'leads.age_range', 'leads.nationality', 'leads.occupation',
            ]);

        // The figures the optional "Available now" column shows (one indexed row per lead).
        if (LeadFinancialFilters::enabled()) {
            $query->with('financialSummary:lead_id,currency,available_now,available_now_overridden,verified,as_of_date,refresh_due_on');
        }

        // Next action date as a select expression so the column can be sorted
        // and filtered server-side; the display payload is attached per page
        // below by attachNextActions().
        [$nextActionSql, $nextActionBindings] = $this->nextActionAtSql();
        $query->selectRaw("{$nextActionSql} as next_action_at", $nextActionBindings);

        // Apply permission-based filtering
        $this->applyPermissionScope($query, $viewPermission);

        // Apply filters
        $this->applyFilters($query, $request);

        // Apply sorting
        $this->applySorting($query, $request);

        $leads = $query->paginate($request->get('per_page', 15));

        // S3: do not call withCustomFields() / mergeOntoLead here — SaveLeadModal
        // fetches custom field values on edit open (M4). Keep enum scalar helpers
        // the Index / edit modal still read from the row.
        $leads->getCollection()->transform(function ($lead) {
            $lead->salutation_value = $lead->salutation instanceof \App\Enums\Salutation ? $lead->salutation->value : $lead->salutation;
            $lead->gender_value = $lead->gender instanceof \App\Enums\Gender ? $lead->gender->value : $lead->gender;
            $lead->exposePreferredContactTimesForFrontend();

            return $lead;
        });

        $this->attachNextActions($leads->getCollection());
        $this->attachVisibleVia($leads->getCollection());

        return $leads;
    }

    /**
     * SQL for a lead's next action: the earliest open task due date or upcoming
     * scheduled meeting, whichever comes first, NULL when the lead has neither.
     *
     * A meeting qualifies only while its status is scheduled and its start is
     * strictly later than now. One that has started or ended is not "next",
     * even when nobody has marked it completed or cancelled.
     *
     * Raw SQL rather than a relation because the Leads index sorts and filters
     * on it — eager-loading tasks + meetings to read one date per row would
     * pull every open item belonging to the page.
     *
     * @return array{0: string, 1: array<int, mixed>} [sql, bindings]
     */
    private function nextActionAtSql(): array
    {
        // ponytail: sqlite has no LEAST (its MIN/2 is the equivalent), and both
        // return NULL if either argument is NULL — hence the sentinel round-trip.
        $least = DB::connection()->getDriverName() === 'sqlite' ? 'MIN' : 'LEAST';
        $bindings = [];

        // Start is a UTC instant. `>` matches the meetings list and Lead detail:
        // at the start instant the meeting is live, not upcoming.
        $meeting = "(SELECT MIN(f.next_follow_up_date) FROM lead_follow_up f
            WHERE f.lead_id = leads.id AND f.status = 'scheduled'
              AND f.next_follow_up_date IS NOT NULL
              AND f.next_follow_up_date > ?";
        $bindings[] = TaskWallClock::utcNowDateTimeString();

        // Mirrors LeadContactController@show: with 'added' the user only sees
        // meetings they created (plus teammate creators when agent-teams grants),
        // so those are the only ones that can be "next".
        if (user()->permission('view_lead_follow_up') === 'added') {
            $ids = FollowUpAccess::addedByIds(user());
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $meeting .= " AND f.added_by IN ($placeholders)";
            array_push($bindings, ...$ids);
        }

        $meeting .= ')';

        // Both columns hold true UTC instants (tasks.due_date via
        // UserTimezone::interpretWallClock, lead_follow_up.next_follow_up_date
        // via DealController::followUpStore's ->setTimezone('UTC')), so the
        // comparison below needs no shifting at all — LEAST() on two UTC
        // instants is the sooner action, unambiguously.
        $task = '(SELECT MIN(t.due_date) FROM taskables tb
            JOIN tasks t ON t.id = tb.task_id
            WHERE tb.taskable_id = leads.id AND tb.taskable_type = ?
              AND t.deleted_at IS NULL AND t.due_date IS NOT NULL';
        $bindings[] = (new Lead)->getMorphClass();

        if ($doneColumnId = $this->doneTaskColumnId()) {
            $task .= ' AND t.board_column_id <> ?';
            $bindings[] = $doneColumnId;
        }

        $task .= ')';

        $sql = "NULLIF({$least}(COALESCE({$meeting}, '9999-12-31'), COALESCE({$task}, '9999-12-31')), '9999-12-31')";

        return [$sql, $bindings];
    }

    /** Whether `first_contacted_at` has been stamped yet. */
    private function applyContactStatusFilter(Builder $query, mixed $status): void
    {
        match ($status) {
            'contacted' => $query->whereNotNull('leads.first_contacted_at'),
            'uncontacted' => $query->whereNull('leads.first_contacted_at'),
            default => null,
        };
    }

    /**
     * A date-only bound is a closed calendar day. Datetimes from the dashboard
     * already carry a time and are left alone.
     */
    private function dateBound(mixed $value, string $time): string
    {
        $value = (string) $value;

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? "{$value} {$time}"
            : $value;
    }

    private function applyNextActionFilter(Builder $query, mixed $bucket): void
    {
        [$sql, $bindings] = $this->nextActionAtSql();
        // Both branches of that expression are raw UTC instants, so "now" has to
        // be raw UTC too. Comparing against a company-local clock here would
        // bucket a task up to a full day early for anyone whose company is not
        // on UTC.
        $now = TaskWallClock::utcNowDateTimeString();

        match ($bucket) {
            'overdue' => $query->whereRaw("{$sql} < ?", [...$bindings, $now]),
            // Viewer-day bounds rather than a UTC calendar day: a viewer whose
            // day starts before theirs must still see everything due before their
            // own midnight as "today".
            // Still "not yet overdue, and due before the viewer's midnight" — the same
            // two boundaries nextActionUrgency() on the frontend applies, so
            // the filter and the coloured pill cannot disagree. The upper bound
            // is the viewer's day end in UTC digits, which is a different
            // instant per viewer; the lower bound stays "now" so an already
            // overdue action stays in the overdue bucket rather than appearing
            // in both.
            'today' => $query->whereRaw(
                "{$sql} between ? and ?",
                [...$bindings, $now, TaskWallClock::utcTodayBounds()[1]]
            ),
            'week' => $query->whereRaw(
                "{$sql} between ? and ?",
                [...$bindings, $now, now()->utc()->addDays(7)->format('Y-m-d H:i:s')]
            ),
            'none' => $query->whereRaw("{$sql} is null", $bindings),
            // Everything except Overdue: nothing planned, or due from now on.
            // The expression appears twice, so its bindings do too.
            'not_overdue' => $query->whereRaw(
                "({$sql} is null or {$sql} >= ?)",
                [...$bindings, ...$bindings, $now]
            ),
            default => null,
        };
    }

    /**
     * Attach the next action payload (type/title/date) to each lead on the page.
     *
     * Two indexed queries for the whole page, keyed off the already-paginated
     * ids: nextActionAtSql() only yields a date, and the cell needs to say what
     * the action is. Predicates here must stay in step with that expression.
     */
    /**
     * Marks the rows the viewer sees only because of their agent team or a relationship-manager
     * link, so the list can say why (crm.record-access-ui). Rows they own or added, and every row
     * for a role that lists everyone's leads, get nothing.
     */
    private function attachVisibleVia(EloquentCollection $leads): void
    {
        $user = user();
        // Team / RM labels follow crm.record-access-ui; the referral label follows
        // crm.lead-referrer-access on its own, since that flag alone puts the rows in the list.
        $grants = RecordAccessPresenter::enabled();
        $referrals = LeadAccess::referrerAccessEnabled();
        if ($user === null || $leads->isEmpty() || (! $grants && ! $referrals)) {
            return;
        }
        $scope = (string) $user->permission('view_lead');
        if ($scope === 'all') {
            return;
        }

        $me = (int) $user->id;
        $rv = app(RecordVisibility::class);
        $mates = $grants ? $rv->teammateIds($user, Entity::Leads, Ability::View) : [];
        $managed = $grants && $rv->rmEnabled() ? array_flip($rv->managedLeadIdList($me)) : [];
        $team = $mates === [] ? null : ($rv->teamOf($me)['name'] ?? null);
        $myAgents = $referrals ? $rv->agentIdsOf($me) : [];
        // Team and RM grants widen only the owned / both list; an added-scope list holds no such rows.
        $grantsList = in_array($scope, ['owned', 'both'], true);

        foreach ($leads as $lead) {
            $owner = $lead->lead_owner !== null ? (int) $lead->lead_owner : null;
            $mine = $owner === $me;
            $added = (int) $lead->added_by === $me;
            // Direct only when the viewer's own scope lists it: an owned-scope viewer who merely
            // added a lead (or an added-scope owner) sees it through another grant.
            $direct = match ($scope) {
                'owned' => $mine,
                'added' => $added,
                'both' => $mine || $added,
                default => false,
            };
            $via = null;
            if ($direct) {
                $via = null;
            } elseif ($grantsList && isset($managed[(int) $lead->id])) {
                $via = 'rm';
            } elseif ($grantsList && $owner !== null && in_array($owner, $mates, true)) {
                $via = 'team';
            } elseif (in_array((int) $lead->referred_by_agent_id, $myAgents, true)) {
                $via = 'referral';
            }
            $lead->setAttribute('visible_via', $via);
            $lead->setAttribute('visible_team', $via === 'team' ? $team : null);

            // What the row menu may offer for a lead seen only through a grant. Rows the viewer's
            // own scope lists keep the role-based menu (null), as before.
            $rules = ['added' => 'added_by', 'owned' => LeadAccess::OWNER_RULE];
            $lead->setAttribute('row_access', $via === null ? null : [
                'can_edit' => PermissionService::checkAccess($user, 'edit_lead', $lead, $rules)['canAccess'],
                'can_delete' => PermissionService::checkAccess($user, 'delete_lead', $lead, $rules)['canAccess'],
            ]);
        }
    }

    private function attachNextActions(EloquentCollection $leads): void
    {
        $leadIds = $leads->pluck('id')->all();

        if (empty($leadIds)) {
            return;
        }

        $meetingQuery = DealFollowUp::query()
            ->whereIn('lead_id', $leadIds)
            ->where('status', 'scheduled')
            ->whereNotNull('next_follow_up_date')
            // Same instant as nextActionAtSql(): started and ended meetings
            // stay scheduled until someone records an outcome, and must not
            // hide a later meeting or an open task.
            ->where('next_follow_up_date', '>', TaskWallClock::utcNowDateTimeString())
            ->with('meetingType:id,name')
            ->orderBy('next_follow_up_date');

        if (user()->permission('view_lead_follow_up') === 'added') {
            $meetingQuery->whereIn('added_by', FollowUpAccess::addedByIds(user()));
        }

        // ponytail: no per-lead LIMIT — one page carries tens of open items, so
        // take the earliest in PHP. ROW_NUMBER() if leads ever hold hundreds.
        $meetings = $meetingQuery
            ->get(['id', 'lead_id', 'next_follow_up_date', 'remark', 'meeting_type_id'])
            ->groupBy('lead_id');

        $doneColumnId = $this->doneTaskColumnId();

        $tasks = Task::query()
            ->without(['company', 'project', 'users'])
            ->join('taskables', 'taskables.task_id', '=', 'tasks.id')
            ->where('taskables.taskable_type', (new Lead)->getMorphClass())
            ->whereIn('taskables.taskable_id', $leadIds)
            ->whereNotNull('tasks.due_date')
            ->when($doneColumnId, fn ($q) => $q->where('tasks.board_column_id', '<>', $doneColumnId))
            ->orderBy('tasks.due_date')
            ->get(['tasks.id', 'tasks.heading', 'tasks.due_date', 'taskables.taskable_id as lead_id'])
            ->groupBy('lead_id');

        $leads->each(function ($lead) use ($meetings, $tasks) {
            $meeting = $meetings->get($lead->id)?->first();
            $task = $tasks->get($lead->id)?->first();

            // `instant` is the raw UTC digits. Sorting those, not the converted
            // wall clock, is what keeps this pick aligned with LEAST() in
            // nextActionAtSql() across a daylight-saving fallback.
            $candidates = [];

            if ($meeting) {
                $candidates[] = [
                    'instant' => $this->utcInstant($meeting->next_follow_up_date),
                    'action' => [
                        'type' => 'meeting',
                        'id' => $meeting->id,
                        'title' => trim(strip_tags((string) $meeting->remark))
                            ?: ($meeting->meetingType?->name ?? 'Meeting'),
                        'due_at' => $this->wallClockString($meeting->next_follow_up_date),
                        'meta' => $meeting->meetingType?->name,
                    ],
                ];
            }

            if ($task) {
                $candidates[] = [
                    'instant' => $this->utcInstant($task->due_date),
                    'action' => [
                        'type' => 'task',
                        'id' => $task->id,
                        'title' => $task->heading,
                        // tasks.due_date is a true UTC instant — every live write
                        // runs through UserTimezone::interpretWallClock(), which is
                        // not feature-flagged — so the raw column holds UTC digits
                        // and must be converted before it leaves here. Formatting it
                        // directly made the list disagree with the task modal: a
                        // task due 17:00 was rendered as 14:00, three hours early.
                        //
                        // Same helper as the task modal, so the two surfaces cannot
                        // drift, and it honours crm.user-timezone (a viewer's own
                        // zone wins over the company default).
                        'due_at' => $this->wallClockString($task->due_date),
                        'meta' => null,
                    ],
                ];
            }

            $lead->next_action = collect($candidates)->sortBy('instant')->value('action');
        });
    }

    /** UTC `Y-m-d H:i:s` digits, comparable with the raw columns and with each other. */
    private function utcInstant(?\DateTimeInterface $date): ?string
    {
        return $date ? Carbon::instance($date)->copy()->utc()->format('Y-m-d H:i:s') : null;
    }

    /**
     * A UTC instant as viewer wall-clock digits, for `next_action.due_at`.
     *
     * One conversion for both candidate types so the two branches of the cell
     * cannot land on different bases — which is what previously let the sort pick
     * one "next action" and the cell render another's date.
     */
    private function wallClockString(?\DateTimeInterface $date): ?string
    {
        return $date ? Carbon::instance($date)->copy()->setTimezone($this->viewerTimezone())->format('Y-m-d H:i:s') : null;
    }

    private function viewerTimezone(): string
    {
        return TaskWallClock::timezone();
    }

    private ?int $doneTaskColumnId = null;

    /** Board column meaning "done"; null when the company has none. */
    private function doneTaskColumnId(): ?int
    {
        return $this->doneTaskColumnId ??= TaskboardColumn::completeColumn()?->id;
    }

    /**
     * Lead IDs matching the current index filters + view_lead scope.
     * Used by bulk "select all matching" so actions hit the filtered set, not one page.
     *
     * @return list<int>
     */
    public function getMatchingLeadIds(Request $request): array
    {
        $viewPermission = user()->permission('view_lead');

        $query = Lead::query()->select('leads.id');
        $this->applyPermissionScope($query, $viewPermission);
        $this->applyFilters($query, $request);

        return $query->pluck('leads.id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Count of leads (current filters + permission scope) whose next action
     * falls in the given urgency bucket. Toolbar summary pill — one indexed
     * COUNT, same predicate applyNextActionFilter() uses for the column itself.
     */
    public function countNextActionBucket(Request $request, string $bucket): int
    {
        $viewPermission = user()->permission('view_lead');

        $query = Lead::query()->select('leads.id');
        $this->applyPermissionScope($query, $viewPermission);
        $this->applyFilters($query, $request);
        $this->applyNextActionFilter($query, $bucket);

        return $query->count();
    }

    /**
     * Count of leads matching the current filters and the viewer's scope, with
     * no next-action bucket applied. The People list's "All" chip.
     */
    public function countMatching(Request $request): int
    {
        $viewPermission = user()->permission('view_lead');

        $query = Lead::query()->select('leads.id');
        $this->applyPermissionScope($query, $viewPermission);
        $this->applyFilters($query, $request);

        return $query->count();
    }

    /**
     * Count of leads (current filters + permission scope) at the given
     * temperature. Same shape as countNextActionBucket() — one indexed COUNT.
     */
    public function countByTemperature(Request $request, string $temperature): int
    {
        $viewPermission = user()->permission('view_lead');

        $query = Lead::query()->select('leads.id');
        $this->applyPermissionScope($query, $viewPermission);
        $this->applyFilters($query, $request);
        $query->where('leads.temperature', $temperature);

        return $query->count();
    }

    /**
     * Get dropdown leads (limited for performance). $search, when given,
     * filters by name or email — a lighter-weight alternative to
     * getPaginatedLeads()'s fuller filter set (which also matches phone
     * numbers via LeadSearchQuery) for callers that just need a quick
     * type-to-find picker.
     */
    public function getDropdownLeads(int $limit = 100, ?string $search = null): \Illuminate\Support\Collection
    {
        return Lead::select('id', 'client_name', 'client_email', 'salutation', 'lead_owner')
            ->where('company_id', company()->id)
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('client_name', 'like', '%'.$search.'%')
                        ->orWhere('client_email', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('client_name')
            ->limit($limit)
            ->get()
            ->map(function ($contact) {
                $salutation = $contact->salutation;
                if ($salutation instanceof \App\Enums\Salutation) {
                    $salutation = $salutation->label();
                }

                $salutationDisplay = $salutation ? $salutation.' ' : '';

                return [
                    'id' => $contact->id,
                    'client_name' => $contact->client_name,
                    'client_name_salutation' => $salutationDisplay.$contact->client_name,
                    'client_email' => $contact->client_email,
                    'lead_owner' => $contact->lead_owner,
                ];
            });
    }

    /**
     * Get lead stages for the UI
     */
    public function getLeadStages(): \Illuminate\Support\Collection
    {
        return PipelineStage::select('id', 'name', 'lead_pipeline_id', 'label_color')
            ->get()
            ->map(function ($stage) {
                return [
                    'id' => $stage->id,
                    'name' => $stage->name,
                    'lead_pipeline_id' => $stage->lead_pipeline_id,
                    'label_color' => $stage->label_color,
                ];
            });
    }

    /**
     * Get lead custom fields and categories for forms
     */
    public function getLeadCustomFieldsData(): array
    {
        // Get custom fields
        $lead = new Lead;
        $getCustomFieldGroupsWithFields = $lead->getCustomFieldGroupsWithFields();
        $customFields = $getCustomFieldGroupsWithFields ? $getCustomFieldGroupsWithFields->fields : [];

        // Get custom field categories
        $leadCustomFieldGroup = CustomFieldGroup::where('model', Lead::CUSTOM_FIELD_MODEL)->first();
        $customFieldCategories = collect();
        if ($leadCustomFieldGroup) {
            $customFieldCategories = CustomFieldCategory::where('custom_field_group_id', $leadCustomFieldGroup->id)
                ->where('company_id', company()->id)
                ->orderBy(DB::raw('`order`'), 'asc')
                ->orderBy('id', 'asc')
                ->get();
        }

        return [
            'customFields' => $this->coreFieldsService
                ->filterPromotedFieldDefinitions($customFields)
                ->all(),
            'customFieldCategories' => $customFieldCategories,
        ];
    }

    /**
     * A Lead query already narrowed to what the current user may view.
     * Facet counts must use this so totals never leak leads the user can't see.
     */
    public function scopedQuery(): Builder
    {
        $query = Lead::query();
        $this->applyPermissionScope($query, user()->permission('view_lead'));

        return $query;
    }

    /**
     * Apply permission-based filtering
     */
    private function applyPermissionScope(Builder $query, string $viewPermission): void
    {
        LeadAccess::applyListScope($query, user(), $viewPermission);
    }

    /**
     * Apply request filters.
     *
     * Every lead column is qualified with `leads.`: applySorting() left-joins
     * users / lead_category / lead_sources, which share column names with
     * leads (added_by, created_at, mobile, gender, company_id, ...), so an
     * unqualified predicate fails as ambiguous once a joined sort is active.
     */
    /**
     * The Mine / Team / All pill (crm.record-scope-pills). Only narrows the role scope applied
     * before it. Mine = leads I own, plus leads I added when my role lists those, plus leads I
     * manage as relationship manager. Team = leads owned by a teammate, minus any that are also
     * mine through the RM link and any I referred. Referred by me = leads I referred; they show
     * under no other pill but All, unless I also own, added or manage them. As relationship
     * manager = leads I am RM of. All = no extra filter.
     */
    private function applyRecordScope(Builder $query, Request $request): void
    {
        $user = user();
        $scope = $user ? RecordScope::requested($request, $user, Entity::Leads) : null;
        if ($scope === null || $scope === RecordScope::ALL) {
            return;
        }

        $me = (int) $user->id;
        $rv = app(RecordVisibility::class);
        $managed = $rv->rmEnabled() ? $rv->managedLeadIds($me) : null;

        // The two lead-only pills (offered only when they apply; see RecordScope::options()).
        if ($scope === RecordScope::REFERRED) {
            $agentIds = $rv->agentIdsOf($me);
            $query->whereIn('leads.referred_by_agent_id', $agentIds === [] ? [0] : $agentIds);

            return;
        }
        if ($scope === RecordScope::MANAGED) {
            $managed === null ? $query->whereRaw('1 = 0') : $query->whereIn('leads.id', $managed);

            return;
        }

        if ($scope === RecordScope::TEAM) {
            $mates = $rv->teammateIds($user, Entity::Leads, Ability::View);
            $query->whereIn('leads.lead_owner', $mates === [] ? [0] : $mates);
            if ($managed !== null) {
                $query->whereNotIn('leads.id', $managed);
            }
            // Leads I referred are listed under Referred by me only, so Team leaves them out.
            $myAgents = LeadAccess::referrerAccessEnabled() ? $rv->agentIdsOf($me) : [];
            if ($myAgents !== []) {
                $query->where(fn ($w) => $w->whereNull('leads.referred_by_agent_id')
                    ->orWhereNotIn('leads.referred_by_agent_id', $myAgents));
            }

            return;
        }

        $addedToo = in_array((string) $user->permission('view_lead'), ['added', 'both'], true);
        $query->where(function ($w) use ($me, $addedToo, $managed) {
            $w->where('leads.lead_owner', $me);
            if ($addedToo) {
                $w->orWhere('leads.added_by', $me);
            }
            if ($managed !== null) {
                $w->orWhereIn('leads.id', $managed);
            }
            // Leads I only referred are not mine: they sit under Referred by me alone.
        });
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $search = $this->normalizeSearch($request->get('search'));
        if ($search !== '') {
            $this->applySearch($query, $search);
        }

        if ($request->filled('lead_type')) {
            match ($request->get('lead_type')) {
                'lead' => $query->whereNull('leads.client_id'),
                'client' => $query->whereNotNull('leads.client_id'),
                default => null,
            };
        }

        $this->applyRecordScope($query, $request);

        $this->applyColumnFilter($query, $this->listFilter($request, 'lead_source'), 'leads.source_id');
        $this->applyColumnFilter($query, $this->listFilter($request, 'lead_origin'), 'leads.lead_origin_id');
        $this->applyCategoryFilter($query, $this->listFilter($request, 'category_id'));
        $this->applyColumnFilter($query, $this->listFilter($request, 'lead_owner_id'), 'leads.lead_owner');
        $this->applyRelationshipManagerFilter($query, $this->listFilter($request, 'relationship_manager_id'));
        $this->applyColumnFilter($query, $this->listFilter($request, 'added_by_id'), 'leads.added_by');
        $this->applyColumnFilter($query, $this->listFilter($request, 'referred_by_agent_id'), 'leads.referred_by_agent_id');

        // Each bound applies on its own: an open-ended range ("created since")
        // used to be dropped entirely, returning every lead.
        if ($request->filled('start_date')) {
            $query->where('leads.created_at', '>=', $this->dateBound($request->get('start_date'), '00:00:00'));
        }

        if ($request->filled('end_date')) {
            $query->where('leads.created_at', '<=', $this->dateBound($request->get('end_date'), '23:59:59'));
        }

        $this->applyColumnFilter($query, $this->listFilter($request, 'lifecycle_status_id'), 'leads.lead_lifecycle_status_id');
        // Text columns: "empty" also covers a blank string, not just NULL.
        $this->applyColumnFilter($query, $this->listFilter($request, 'temperature'), 'leads.temperature', true);
        $this->applyColumnFilter($query, $this->listFilter($request, 'preferred_contact_time'), 'leads.preferred_contact_time', true);
        $this->applyColumnFilter($query, $this->listFilter($request, 'gender'), 'leads.gender', true);
        $this->applyColumnFilter($query, $this->listFilter($request, 'age_range'), 'leads.age_range', true);
        $this->applyColumnFilter($query, $this->listFilter($request, 'nationality'), 'leads.nationality', true);
        $this->applyColumnFilter($query, $this->listFilter($request, 'country'), 'leads.country', true);

        if ($request->filled('next_action')) {
            $this->applyNextActionFilter($query, $request->get('next_action'));
        }

        if ($request->filled('contact_status')) {
            $this->applyContactStatusFilter($query, $request->get('contact_status'));
        }

        $this->applyLanguageFilter($query, $this->listFilter($request, 'language'));

        $this->applyMarketingFilters($query, $request);
        $this->applyQualificationFilter($query, $request);
        $this->applyCustomFieldFilters($query, $request);
        app(LeadFinancialFilters::class)->apply($query, $request);
    }

    /**
     * Read a multi-value filter and how to read it. Null when the filter is
     * idle (no mode that needs no values, and no values picked).
     *
     * @return array{0: string, 1: array<int, string>}|null [mode, values]
     */
    private function listFilter(Request $request, string $key): ?array
    {
        return ExclusionFilter::resolve(
            $this->exclusionMode($request, $key),
            $this->toValueArray($request->get($key))
        );
    }

    /** `in` (the default), or one of the modes this filter offers from `<key>_mode`. */
    private function exclusionMode(Request $request, string $key): string
    {
        return ExclusionFilter::modeOf($request, $key, self::modesFor($key));
    }

    /**
     * One scalar column. A lead with no value is "not in" any list of values:
     * SQL's NOT IN drops NULLs, so they are added back explicitly.
     *
     * @param  array{0: string, 1: array<int, string>}|null  $filter
     */
    private function applyColumnFilter(Builder $query, ?array $filter, string $column, bool $isText = false): void
    {
        ExclusionFilter::column($query, $filter, $column, $isText);
    }

    /**
     * Relationship managers (RMs) are many-to-many (`lead_relationship_managers`), so this uses the
     * relation form of the shared filter: is one of / not in / empty / any. It does nothing while the
     * RM feature is off: the table is unused then, and "empty" would match every lead.
     *
     * @param  array{0: string, 1: array<int, string>}|null  $filter
     */
    private function applyRelationshipManagerFilter(Builder $query, ?array $filter): void
    {
        if ($filter === null || ! app(RecordVisibility::class)->rmEnabled()) {
            return;
        }

        ExclusionFilter::relation($query, $filter, 'relationshipManagers', 'users.id');
    }

    /**
     * Categories live in two places: the legacy `leads.category_id` and the
     * `categories` pivot. A lead has a category if either says so.
     *
     * @param  array{0: string, 1: array<int, string>}|null  $filter
     */
    private function applyCategoryFilter(Builder $query, ?array $filter): void
    {
        if ($filter === null) {
            return;
        }

        [$mode, $ids] = $filter;

        match ($mode) {
            'not_in' => $query
                ->where(function ($q) use ($ids) {
                    $q->whereNull('leads.category_id')->orWhereNotIn('leads.category_id', $ids);
                })
                ->whereDoesntHave('categories', fn ($cq) => $cq->whereIn('lead_category.id', $ids)),
            'empty' => $query->whereNull('leads.category_id')->whereDoesntHave('categories'),
            'any' => $query->where(function ($q) {
                $q->whereNotNull('leads.category_id')->orWhereHas('categories');
            }),
            default => $query->where(function ($q) use ($ids) {
                $q->whereIn('leads.category_id', $ids)
                    ->orWhereHas('categories', function ($cq) use ($ids) {
                        $cq->whereIn('lead_category.id', $ids);
                    });
            }),
        };
    }

    /**
     * Languages are a JSON list on the lead. Empty is NULL or `[]`; "not in"
     * keeps leads with no languages (JSON "does not contain" is NULL on a NULL
     * column, which would silently drop them).
     *
     * @param  array{0: string, 1: array<int, string>}|null  $filter
     */
    private function applyLanguageFilter(Builder $query, ?array $filter): void
    {
        if ($filter === null) {
            return;
        }

        [$mode, $codes] = $filter;

        match ($mode) {
            'not_in' => $query->where(function ($q) use ($codes) {
                $q->whereNull('leads.languages')->orWhere(function ($none) use ($codes) {
                    foreach ($codes as $code) {
                        $none->whereJsonDoesntContain('leads.languages', $code);
                    }
                });
            }),
            'empty' => $query->where(function ($q) {
                $q->whereNull('leads.languages')->orWhereJsonLength('leads.languages', '=', 0);
            }),
            'any' => $query->whereNotNull('leads.languages')->whereJsonLength('leads.languages', '>', 0),
            default => $query->where(function ($q) use ($codes) {
                foreach ($codes as $code) {
                    $q->orWhereJsonContains('leads.languages', $code);
                }
            }),
        };
    }

    /**
     * Qualification answers, always read from the lead's latest qualification.
     *  - values given, no mode: the answer contains every value (original)
     *  - not_in:  the answer to the segment contains none of the values
     *  - empty:   no answer recorded for the segment (no segment: no
     *             qualification at all)
     */
    private function applyQualificationFilter(Builder $query, Request $request): void
    {
        $mode = $this->exclusionMode($request, 'qualification_answer_values');
        $segmentKey = $request->get('qualification_segment_key');
        $hasSegment = is_scalar($segmentKey) && (string) $segmentKey !== '';
        // The filter UI sends a comma-separated string; casting it with
        // (array) kept "a,b" as one value that no answer could contain.
        $answerValues = $this->toValueArray($request->get('qualification_answer_values'));

        $latestAnswers = function ($sub) use ($segmentKey) {
            $sub->select(DB::raw(1))
                ->from('lead_qualification_answers as lqa')
                ->join('lead_qualifications as lq', 'lq.id', '=', 'lqa.lead_qualification_id')
                ->whereColumn('lq.lead_id', 'leads.id')
                ->where('lqa.segment_key', $segmentKey)
                ->whereRaw('lq.id = (
                    SELECT lq2.id FROM lead_qualifications lq2
                    WHERE lq2.lead_id = leads.id
                    ORDER BY lq2.started_at DESC, lq2.id DESC
                    LIMIT 1
                )');
        };

        if ($mode === 'empty') {
            if ($hasSegment) {
                $query->whereNotExists($latestAnswers);
            } else {
                $query->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('lead_qualifications as lq')
                        ->whereColumn('lq.lead_id', 'leads.id');
                });
            }

            return;
        }

        if (! $hasSegment) {
            return;
        }

        if ($mode === 'not_in') {
            if ($answerValues === []) {
                return;
            }

            $query->whereNotExists(function ($sub) use ($latestAnswers, $answerValues) {
                $latestAnswers($sub);
                $sub->where(function ($any) use ($answerValues) {
                    foreach ($answerValues as $value) {
                        $any->orWhereJsonContains('lqa.answer_values', $value);
                    }
                });
            });

            return;
        }

        $query->whereExists(function ($sub) use ($latestAnswers, $answerValues) {
            $latestAnswers($sub);

            foreach ($answerValues as $value) {
                $sub->whereJsonContains('lqa.answer_values', $value);
            }
        });
    }

    /** Trimmed search text with inner whitespace collapsed; '' when absent. */
    private function normalizeSearch(mixed $search): string
    {
        if (! is_scalar($search)) {
            return '';
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $search));
    }

    /**
     * Free-text search. A phone-shaped term ("+49 176 123") is matched as one
     * number. Anything else is split into words and every word must match
     * some field, so "smith john" still finds "John Smith" and an extra word
     * narrows the result instead of matching nothing.
     */
    private function applySearch(Builder $query, string $search): void
    {
        $terms = LeadSearchQuery::looksLikePhone($search)
            ? [$search]
            : array_slice(array_values(array_unique(explode(' ', $search))), 0, 6);

        foreach ($terms as $term) {
            $query->where(function ($q) use ($term) {
                $like = '%'.$term.'%';
                $q->where('leads.client_name', 'like', $like)
                    ->orWhere('leads.client_email', 'like', $like)
                    ->orWhere('leads.company_name', 'like', $like)
                    ->orWhere('leads.country', 'like', $like);
                LeadSearchQuery::applyMobileMatch($q, $term, 'leads.mobile');
                LeadSearchQuery::applyContactMethodMatch($q, $term);
            });
        }
    }

    /**
     * Pull core FILTER_KEYS plus any `cf_{id}` custom-field params from a request.
     *
     * @return array<string, mixed>
     */
    public static function filtersFromRequest(Request $request): array
    {
        $filters = $request->only(self::allowedFilterKeys());

        foreach ($request->all() as $key => $value) {
            if (! is_string($key) || ! self::isCustomFieldFilterKey($key)) {
                continue;
            }
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $filters[$key] = $value;
        }

        return $filters;
    }

    /**
     * Every core param applyFilters() reads: the plain filters plus each
     * `<key>_mode` companion that goes with a multi-value filter.
     *
     * @return list<string>
     */
    public static function allowedFilterKeys(): array
    {
        return [
            ...self::FILTER_KEYS,
            ...array_map(fn (string $key) => $key.'_mode', self::MODE_FILTER_KEYS),
        ];
    }

    /** `cf_12` (the values) or `cf_12_mode` (how to read them). */
    public static function isCustomFieldFilterKey(string $key): bool
    {
        return (bool) preg_match('/^'.preg_quote(self::CUSTOM_FIELD_FILTER_PREFIX, '/').'\d+(?:_mode)?$/', $key);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function sanitizeFilterPayload(array $filters): array
    {
        $allowed = array_flip(self::allowedFilterKeys());
        $cleaned = [];

        foreach ($filters as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            if (! isset($allowed[$key]) && ! (is_string($key) && self::isCustomFieldFilterKey($key))) {
                continue;
            }
            // A mode is one of the few words its filter offers; anything else is not a mode.
            if (
                is_string($key)
                && str_ends_with($key, '_mode')
                && ! in_array($value, self::modesFor(substr($key, 0, -strlen('_mode'))), true)
            ) {
                continue;
            }

            // Financial filters carry a fixed word or a number; anything else would filter nothing.
            if (is_string($key) && ! self::isValidFinancialFilterValue($key, $value)) {
                continue;
            }

            $cleaned[$key] = $value;
        }

        return $cleaned;
    }

    private static function isValidFinancialFilterValue(string $key, mixed $value): bool
    {
        return match (true) {
            $key === 'fa_has' => is_string($value) && in_array($value, LeadFinancialFilters::HAS, true),
            $key === 'fa_verified' => in_array((string) $value, ['1', '0'], true),
            $key === 'fa_age_days_max' => is_numeric($value) && (int) $value >= 0,
            (bool) preg_match('/^(min|max)_fa_/', $key) => is_numeric($value),
            default => true,
        };
    }

    /**
     * Filter by option-valued lead custom fields (`cf_{id}=a,b` = match any).
     */
    private function applyCustomFieldFilters(Builder $query, Request $request): void
    {
        /** @var array<int, array{0: string, 1: list<string>}> $byFieldId  [mode, values] */
        $byFieldId = [];

        // A field can be filtered by `cf_12` alone, by `cf_12_mode` alone
        // (empty / any carry no values), or both.
        foreach (array_keys($request->all()) as $key) {
            if (! is_string($key) || ! preg_match('/^'.preg_quote(self::CUSTOM_FIELD_FILTER_PREFIX, '/').'(\d+)(?:_mode)?$/', $key, $m)) {
                continue;
            }

            $fieldId = (int) $m[1];
            if ($fieldId < 1 || isset($byFieldId[$fieldId])) {
                continue;
            }

            $filter = $this->listFilter($request, self::CUSTOM_FIELD_FILTER_PREFIX.$fieldId);
            if ($filter === null) {
                continue;
            }

            $byFieldId[$fieldId] = $filter;
        }

        if ($byFieldId === []) {
            return;
        }

        $fields = CustomField::query()
            ->whereIn('id', array_keys($byFieldId))
            ->whereIn('type', self::OPTION_CUSTOM_FIELD_TYPES)
            ->whereHas('fieldGroup', function (Builder $groupQuery) {
                $groupQuery->where('model', Lead::CUSTOM_FIELD_MODEL);
            })
            ->get(['id', 'type', 'values'])
            ->keyBy('id');

        foreach ($byFieldId as $fieldId => [$mode, $values]) {
            $field = $fields->get($fieldId);
            if (! $field) {
                continue;
            }

            $matchValues = $this->expandCustomFieldMatchValues($field, $values);
            $isMultiStored = in_array($field->type, ['checkbox', 'multiselect'], true);

            $answers = function ($sub) use ($fieldId) {
                $sub->select(DB::raw(1))
                    ->from('custom_fields_data')
                    ->whereColumn('custom_fields_data.model_id', 'leads.id')
                    ->where('custom_fields_data.model', Lead::CUSTOM_FIELD_MODEL)
                    ->where('custom_fields_data.custom_field_id', $fieldId);
            };
            $matching = function ($sub) use ($answers, $matchValues, $isMultiStored) {
                $answers($sub);
                $sub->where(function ($valueQuery) use ($matchValues, $isMultiStored) {
                    foreach ($matchValues as $value) {
                        $valueQuery->orWhere(function ($or) use ($value, $isMultiStored) {
                            $or->where('custom_fields_data.value', $value);
                            if ($isMultiStored) {
                                $or->orWhereJsonContains('custom_fields_data.value', $value);
                            }
                        });
                    }
                });
            };
            // A stored value only counts when something was actually chosen;
            // cleared multi-selects are saved as an empty list.
            $filled = function ($sub) use ($answers) {
                $answers($sub);
                $sub->whereNotNull('custom_fields_data.value')
                    ->where('custom_fields_data.value', '<>', '')
                    ->where('custom_fields_data.value', '<>', '[]');
            };

            match ($mode) {
                'not_in' => $query->whereNotExists($matching),
                'empty' => $query->whereNotExists($filled),
                'any' => $query->whereExists($filled),
                default => $query->whereExists($matching),
            };
        }
    }

    /**
     * Match stored option labels and legacy 0-based indices.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    private function expandCustomFieldMatchValues(CustomField $field, array $values): array
    {
        $options = $field->values;
        if (is_string($options)) {
            $decoded = json_decode($options, true);
            $options = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($options)) {
            $options = [];
        }
        $options = array_values(array_map('strval', $options));

        $expanded = [];
        foreach ($values as $value) {
            $value = (string) $value;
            $expanded[] = $value;

            $index = array_search($value, $options, true);
            if ($index !== false) {
                $expanded[] = (string) $index;
            }
        }

        return array_values(array_unique($expanded));
    }

    /**
     * Normalize a filter param into an array of non-empty values.
     * Multiselect filters arrive as a comma-joined string (see FilterContext.tsx);
     * a native array param (e.g. `key[]=a&key[]=b`) is also accepted as-is.
     *
     * @return array<int, string>
     */
    private function toValueArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter($value, fn ($v) => $v !== null && $v !== ''));
        }

        if ($value === null || $value === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', (string) $value)),
            fn ($v) => $v !== ''
        ));
    }

    /**
     * Marketing engagement filters (lead_marketing relation): boolean flags,
     * contact score range, and free-text UTM values.
     */
    private function applyMarketingFilters(Builder $query, Request $request): void
    {
        $booleanFields = [
            'has_joined_the_facebook_group',
            'has_registered_for_the_webinar',
            'has_attended_the_webinar',
            'has_joined_the_whatsapp_group',
        ];

        foreach ($booleanFields as $field) {
            if (! $request->filled($field)) {
                continue;
            }

            // A third state beside Yes and No: the lead was never recorded in
            // the marketing funnel at all (or the flag itself is unset).
            if ($request->get($field) === 'unknown') {
                $query->where(function ($q) use ($field) {
                    $q->whereDoesntHave('marketing')
                        ->orWhereHas('marketing', fn ($m) => $m->whereNull($field));
                });

                continue;
            }

            $this->applyMarketingBooleanFilter($query, $field, $request->boolean($field));
        }

        if ($this->exclusionMode($request, 'contact_score') === 'empty') {
            // "No score" replaces the range: a lead with no marketing record,
            // or one whose score was never set. A score of 0 is a real score.
            $query->where(function ($q) {
                $q->whereDoesntHave('marketing')
                    ->orWhereHas('marketing', fn ($m) => $m->whereNull('contact_score'));
            });
        } elseif ($request->filled('min_contact_score') || $request->filled('max_contact_score')) {
            $query->whereHas('marketing', function ($q) use ($request) {
                if ($request->filled('min_contact_score')) {
                    $q->where('contact_score', '>=', (int) $request->get('min_contact_score'));
                }
                if ($request->filled('max_contact_score')) {
                    $q->where('contact_score', '<=', (int) $request->get('max_contact_score'));
                }
            });
        }

        $utmFields = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_audience'];

        foreach ($utmFields as $field) {
            $this->applyUtmFilter($query, $this->listFilter($request, $field), $field);
        }
    }

    /**
     * A lead has a UTM value on its first touch (lead_marketing) or on any
     * later touch (lead_utm_touches). Both are checked because a first touch
     * written outside LeadUtmService has no history row.
     *
     * Exclusions look at every touch, the same way a positive match does:
     * "not facebook" removes anyone who ever came through facebook, and "no
     * value" means the lead has no recorded touch with that field at all.
     *
     * @param  array{0: string, 1: array<int, string>}|null  $filter
     */
    private function applyUtmFilter(Builder $query, ?array $filter, string $field): void
    {
        if ($filter === null) {
            return;
        }

        [$mode, $values] = $filter;

        $matches = fn ($q) => $q->whereIn($field, $values);
        $hasValue = fn ($q) => $q->whereNotNull($field)->where($field, '<>', '');

        match ($mode) {
            'not_in' => $query
                ->whereDoesntHave('marketing', $matches)
                ->whereDoesntHave('utmTouches', $matches),
            'empty' => $query
                ->whereDoesntHave('marketing', $hasValue)
                ->whereDoesntHave('utmTouches', $hasValue),
            'any' => $query->where(function ($q) use ($hasValue) {
                $q->whereHas('marketing', $hasValue)->orWhereHas('utmTouches', $hasValue);
            }),
            default => $query->where(function ($q) use ($matches) {
                $q->whereHas('marketing', $matches)->orWhereHas('utmTouches', $matches);
            }),
        };
    }

    /**
     * "Yes" requires an explicit true on the marketing row.
     * "No" includes leads with no marketing row at all, not just an explicit false.
     */
    private function applyMarketingBooleanFilter(Builder $query, string $column, bool $wantsYes): void
    {
        if ($wantsYes) {
            $query->whereHas('marketing', function ($q) use ($column) {
                $q->where($column, true);
            });

            return;
        }

        $query->where(function ($q) use ($column) {
            $q->whereDoesntHave('marketing')
                ->orWhereHas('marketing', function ($mq) use ($column) {
                    $mq->where($column, false);
                });
        });
    }

    /**
     * Apply sorting
     */
    private function applySorting(Builder $query, Request $request): void
    {
        if ($request->filled('sort_by')) {
            $sortBy = $request->get('sort_by');
            $sortDirection = $request->get('sort_direction', 'asc');

            // Validate sort direction
            if (! in_array($sortDirection, ['asc', 'desc'])) {
                $sortDirection = 'asc';
            }

            // Leads with nothing scheduled sort last in both directions — an
            // empty cell is never the most urgent row on the page.
            if ($sortBy === 'next_action') {
                $query->orderByRaw("next_action_at is null, next_action_at {$sortDirection}");

                return;
            }

            // Who to contact next: the soonest running contact deadline first (a late one is the soonest
            // of all). Leads with no running clock sort last in both directions.
            if ($sortBy === 'contact_due') {
                $query->orderByRaw(
                    "(select min(lcs.due_at) from lead_contact_slas lcs where lcs.lead_id = leads.id and lcs.status = 'running') is null, "
                    ."(select min(lcs.due_at) from lead_contact_slas lcs where lcs.lead_id = leads.id and lcs.status = 'running') {$sortDirection}"
                );

                return;
            }

            // Available now (financial assessment); leads with no assessment sort last both ways.
            if ($sortBy === LeadFinancialFilters::SORT_KEY && LeadFinancialFilters::enabled()) {
                app(LeadFinancialFilters::class)->applySort($query, $sortDirection);

                return;
            }

            // Map frontend sort fields to database columns
            $sortMapping = [
                'client_name' => 'leads.client_name',
                'category' => 'lead_category.category_name',
                'lead_owner' => 'lead_owner_user.name',
                'created_at' => 'leads.created_at',
                'updated_at' => 'leads.updated_at',
                'company_name' => 'leads.company_name',
                'client_email' => 'leads.client_email',
                'source_id' => 'lead_sources.sort_order',
            ];

            if (isset($sortMapping[$sortBy])) {
                if ($sortBy === 'lead_owner') {
                    $query->leftJoin('users as lead_owner_user', 'leads.lead_owner', '=', 'lead_owner_user.id')
                        ->orderBy($sortMapping[$sortBy], $sortDirection);
                } elseif ($sortBy === 'category') {
                    $query->leftJoin('lead_category', 'leads.category_id', '=', 'lead_category.id')
                        ->orderBy($sortMapping[$sortBy], $sortDirection);
                } elseif ($sortBy === 'source_id') {
                    $query->leftJoin('lead_sources', 'leads.source_id', '=', 'lead_sources.id')
                        ->orderBy($sortMapping[$sortBy], $sortDirection);
                } else {
                    $query->orderBy($sortMapping[$sortBy], $sortDirection);
                }
            } else {
                // Default fallback
                $query->orderBy('leads.created_at', 'desc');
            }
        } else {
            // Default sorting when no sort is specified
            $query->orderBy('leads.created_at', 'desc');
        }
    }

    /**
     * Force-delete leads inside a transaction (used by bulk delete).
     *
     * @param  list<int>  $rowIds
     */
    public function bulkForceDelete(array $rowIds): void
    {
        DB::transaction(function () use ($rowIds) {
            Lead::query()
                ->whereIn('id', $rowIds)
                ->orderBy('id')
                ->chunkById(500, function ($leads) {
                    foreach ($leads as $lead) {
                        if ($lead->forceDelete() === false) {
                            throw new \RuntimeException('Failed to delete lead '.$lead->id);
                        }
                    }
                });
        });
    }
}
