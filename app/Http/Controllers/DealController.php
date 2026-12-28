<?php

namespace App\Http\Controllers;

use App\Actions\Deals\UpdateDealReferralTerms;
use App\DataTables\DealNotesDataTable;
use App\DataTables\DealsDataTable;
use App\DataTables\LeadFollowupDataTable;
use App\DataTables\LeadGDPRDataTable;
use App\DataTables\ProposalDataTable;
use App\Email\EmailFeature;
use App\Email\FollowUps\AttachesSourceEmail;
use App\Enums\AgeRange;
use App\Enums\MlmCommissionStatus;
use App\Enums\OutcomeStatus;
use App\Enums\Salutation;
use App\Events\AutoFollowUpReminderEvent;
use App\Helper\Reply;
use App\Http\Requests\Admin\Employee\ImportProcessRequest;
use App\Http\Requests\Admin\Employee\ImportRequest;
use App\Http\Requests\CommonRequest;
use App\Http\Requests\Deal\PatchRequest;
use App\Http\Requests\Deal\StageChangeRequest;
use App\Http\Requests\Deal\StoreRequest;
use App\Http\Requests\Deal\UpdateRequest;
use App\Http\Requests\FollowUp\StoreRequest as FollowUpStoreRequest;
use App\Imports\DealImport;
use App\Jobs\ImportDealJob;
use App\Models\CommunicationActivity;
use App\Models\CustomField;
use App\Models\CustomFieldCategory;
use App\Models\CustomFieldGroup;
use App\Models\Deal;
use App\Models\DealAutomation;
use App\Models\DealFollowUp;
use App\Models\DealHistory;
use App\Models\DealNote;
use App\Models\GdprSetting;
use App\Models\Lead;
use App\Services\Meetings\MeetingUpdateRoute;
use App\Models\LeadAgent;
use App\Models\LeadCategory;
use App\Models\LeadPipeline;
use App\Models\LeadProduct;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\MlmCommission;
use App\Models\Package;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\PurposeConsent;
use App\Models\PurposeConsentLead;
use App\Models\SallyMeetingInsight;
use App\Models\User;
use App\Notifications\MeetingLinkGenerationFailed;
use App\Scopes\ActiveScope;
use App\Services\AgentWorkspace\ContactDeals;
use App\Services\AgentWorkspace\DealPulse;
use App\Services\AgentWorkspace\LeadVisibility;
use App\Services\CalendarSyncDispatcher;
use App\Services\Deal\DealOutcomeService;
use App\Services\Deal\DealPaymentValueGuard;
use App\Services\DealAgentAssignmentService;
use App\Services\DealFilters;
use App\Services\DealOfferService;
use App\Services\DealValueResolver;
use App\Services\MeetingContactability;
use App\Services\MeetingVisibilityService;
use App\Services\PackagePipelineRouterService;
use App\Services\PackageRoutingFieldCatalog;
use App\Services\PermissionService;
use App\Services\PipelineScopeResolverService;
use App\Services\Qualification\QualificationDealFieldWriter;
use App\Services\Reminders\MeetingReminderSync;
use App\Services\SallyMeetingInsightService;
use App\Services\SallySuggestionLogService;
use App\Services\Visibility\Ability;
use App\Services\Visibility\DealAccess;
use App\Support\CommissionTerms;
use App\Support\FeatureFlags;
use App\Support\UserTimezone;
use App\Traits\DealAutomationTrait;
use App\Traits\ImportExcel;
use App\Traits\NotifiesBulkRunOnce;
use Carbon\Carbon;
use GuzzleHttp\Client;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use ReflectionClass;

class DealController extends AccountBaseController
{
    use \App\Traits\DealFormDataTrait;
    use AttachesSourceEmail;
    use DealAutomationTrait;
    use ImportExcel;
    use NotifiesBulkRunOnce;

    public function __construct()
    {
        parent::__construct();
        $this->pageTitle = 'app.menu.deal';

        $this->middleware(function ($request, $next) {
            abort_403(! in_array('leads', $this->user->modules));

            $this->viewLeadPermission = user()->permission('view_deals');
            $this->viewEmployeePermission = user()->permission('view_employees');
            $this->viewDealLeadPermission = user()->permission('view_lead');
            $this->viewLeadAgentPermission = user()->permission('view_lead_agents');
            $this->viewLeadCategoryPermission = user()->permission('view_lead_category');

            return $next($request);
        });
    }

    public function index(DealsDataTable $dataTable, Request $request)
    {
        $this->destroySession();
        // abort_403(!in_array($this->viewLeadPermission, ['all', 'added', 'both', 'owned']));

        // Index only needs pipelines + defaultPipeline for Inertia props / board pipeline id.
        // Do not use loadDataForView() here (Deal::all(), all leads, watchers, etc.).
        $this->loadDataForInertiaIndex();

        // Mine / Team / All pills (crm.record-scope-pills): resolves the pill this page opens on
        // and merges it into the request, so the table, the board and the stats filter by it.
        $recordScope = \App\Services\Visibility\RecordScope::forPage(
            $request, user(), \App\Services\Visibility\Entity::Deals
        );

        // Use shared query builder for table view (paginated)
        $dealsQuery = $this->getDealsQuery($request);

        // Header stats reflect the same filtered/permission-scoped set as
        // the table — snapshot before sorting/pagination narrow it further.
        $stats = $this->getDealsStats(clone $dealsQuery);

        // Apply sorting if specified
        if ($request->filled('sort_by')) {
            $sortBy = $request->sort_by;
            $sortDirection = $request->get('sort_direction', 'asc');

            // Validate sort direction
            if (! in_array($sortDirection, ['asc', 'desc'])) {
                $sortDirection = 'asc';
            }

            // Map frontend sort fields to database columns
            $sortMapping = [
                'name' => 'deals.name',
                'value' => 'deals.value',
                'next_follow_up_date' => 'deals.next_follow_up',
                'created_at' => 'deals.created_at',
                'updated_at' => 'deals.updated_at',
            ];

            if (isset($sortMapping[$sortBy])) {
                $dealsQuery->orderBy($sortMapping[$sortBy], $sortDirection);
            } else {
                // Default fallback
                $dealsQuery->orderBy('deals.created_at', 'desc');
            }
        } else {
            // Default sorting when no sort is specified
            $dealsQuery->orderBy('deals.created_at', 'desc');
        }

        $paginatedDeals = $dealsQuery->paginate($request->get('per_page', 15));

        // S3: do not hydrate per-row custom_fields_data — SaveDealModal fetches on edit (M4).
        $dealsForIndex = $paginatedDeals->getCollection()->map(function ($deal) {
            $dealArray = $deal->toArray();
            $dealArray['created_at'] = $deal->created_at?->toIso8601String();
            $dealArray['updated_at'] = $deal->updated_at?->toIso8601String();

            return $dealArray;
        });

        // View-aware board columns (K1): skip heavy getBoardColumns for table.
        // Default when missing is table. Frontend syncs localStorage preference via ?view=.
        $view = $request->get('view', 'table');
        $isKanbanView = $view === 'kanban';

        // A board always renders one pipeline's columns, so a multi-pipeline
        // filter ("1,2") or "all" falls back to the first/default pipeline, and
        // an exclusion ("not 2") to the first one it has not ruled out.
        $requestedPipelines = app(DealFilters::class)->includedValues($request, 'lead_pipeline_id');
        $pipelineId = count($requestedPipelines) === 1
            ? $requestedPipelines[0]
            : $this->pipelineOutsideExclusion($request);

        // With every pipeline excluded there is no pipeline left to show: the
        // board stays empty, like the table, instead of showing the default one.
        $boardColumns = $isKanbanView && ! app(DealFilters::class)->pipelineExcluded($request, $pipelineId)
            ? $this->getBoardColumns($request, $pipelineId)
            : [];

        // S1: do not merge getDealFormData() — modals (M1) and filters (M3) fetch via API.
        return Inertia::render('Deals/Index', [
            'pageTitle' => 'Deals',
            'recordScope' => $recordScope,
            'deals' => [
                'data' => $dealsForIndex,
                'current_page' => $paginatedDeals->currentPage(),
                'per_page' => $paginatedDeals->perPage(),
                'total' => $paginatedDeals->total(),
                'last_page' => $paginatedDeals->lastPage(),
                'from' => $paginatedDeals->firstItem(),
                'to' => $paginatedDeals->lastItem(),
            ],
            'boardColumns' => $boardColumns,
            'allPipelines' => $this->pipelines,
            'defaultPipeline' => $this->defaultPipeline,
            'stats' => $stats,
            'filters' => $request->only([
                'lead_pipeline_id',
                'lead_pipeline_id_mode',
                'pipeline_stage_id',
                'pipeline_stage_id_mode',
                'category_id',
                'category_id_mode',
                'source_id',
                'source_id_mode',
                'package_id',
                'package_id_mode',
                'agent_id',
                'agent_id_mode',
                'close_start_mode',
                'value_range_mode',
                'outcome_status',
                'is_locked',
                'search',
                'start_date',
                'end_date',
                'close_start',
                'close_end',
                'min_value_range',
                'max_value_range',
                'view',
                // Echoed so the kanban columns' own fetches carry the pill (crm.record-scope-pills).
                \App\Services\Visibility\RecordScope::PARAM,
            ]),
        ]);
    }

    /**
     * Shared deal query builder with filters applied
     * Used by both index (table view) and kanban API endpoint
     *
     * Eager-loads only what DEAL_TABLE_COLUMNS / DealCard / edit-from-Index need.
     * Counts via withCount; do not reintroduce full tasks graph.
     */
    protected function getDealsQuery(Request $request, $pipelineStageId = null)
    {
        $dealsQuery = Deal::with([
            'leadAgent.user:id,name,email,image',
            // Watchers under the agent in the v2 deals table (crm.deals-table-v2); one extra query per page.
            'dealWatchers:users.id,users.name,users.email,users.image',
            'contact:id,client_name,client_email,mobile,company_name,source_id,salutation,client_id,image,lead_owner',
            'contact.leadSource',
            'leadStage:id,name,label_color,slug',
            'currency:id,currency_symbol,currency_code',
            // Edit-from-Index SaveDealModal prefills products/packages from the row
            'products:id,name',
            'packages:id,name',
        ])
            ->select(
                'deals.id',
                'deals.name',
                'deals.lead_id',
                'deals.lead_pipeline_id',
                'deals.agent_id',
                'deals.added_by',
                'deals.next_follow_up',
                'deals.value',
                'deals.manual_value',
                'deals.calculated_value',
                'deals.value_source',
                'deals.pipeline_stage_id',
                'deals.created_at',
                'deals.close_date',
                'deals.updated_at',
                'deals.currency_id',
                'deals.category_id',
                'deals.is_locked'
            )
            ->withCount([
                'tasks as tasks_count',
                'followups as meetings_count',
                'communicationActivities as activities_count',
            ]);

        // If specific stage is requested (for kanban column)
        if ($pipelineStageId) {
            $dealsQuery->where('deals.pipeline_stage_id', $pipelineStageId);
        }

        // Pipeline/stage are the page's own context, so they stay here; every
        // other filter is shared with the kanban columns (DealFilters).
        $dealFilters = app(DealFilters::class);

        $dealFilters->applyColumn($dealsQuery, $request, 'lead_pipeline_id', 'deals.lead_pipeline_id');

        if (! $pipelineStageId) {
            $dealFilters->applyColumn($dealsQuery, $request, 'pipeline_stage_id', 'deals.pipeline_stage_id');
        }

        $dealFilters->apply($dealsQuery, $request);

        // Apply permission-based filtering
        $dealRules = [
            'added' => 'deals.added_by',
            'owned' => function ($q, $user) {
                DealAccess::applyOwned($q, $user, Ability::View);
            },
        ];
        PermissionService::applyScope($dealsQuery, user(), 'view_deals', $dealRules);

        return $dealsQuery;
    }

    /**
     * Header stats (active count, won this week) for the deals list —
     * computed from the same filtered/permission-scoped query the table
     * uses, before sorting/pagination narrow it further.
     */
    protected function getDealsStats($baseQuery): array
    {
        $activeDeals = (clone $baseQuery)
            ->whereNull('deals.outcome_status')
            ->count();

        $wonThisWeek = (clone $baseQuery)
            ->where('deals.outcome_status', OutcomeStatus::Won->value)
            ->whereRaw('COALESCE(deals.won_at, deals.updated_at) >= ?', [now()->startOfWeek()])
            ->count();

        return [
            'active_deals' => $activeDeals,
            'won_this_week' => $wonThisWeek,
        ];
    }

    /**
     * The pipeline a board opens on when the filter does not name exactly one:
     * the default pipeline, unless the filter excludes it, then the first that
     * it does not. With every pipeline excluded it keeps the default, and the
     * callers then show nothing for it (see pipelineExcluded()).
     */
    private function pipelineOutsideExclusion(Request $request): ?int
    {
        $candidates = [optional($this->defaultPipeline)->id, ...collect($this->pipelines)->pluck('id')->all()];

        return app(DealFilters::class)->firstPipelineNotExcluded($request, $candidates)
            ?? optional($this->defaultPipeline)->id;
    }

    /**
     * Get board columns with deal counts for kanban view
     */
    protected function getBoardColumns(Request $request, $pipelineId)
    {
        $boardColumns = PipelineStage::withCount(['deals as deals_count' => function ($q) use ($request, $pipelineId) {
            // Same filters as the table (minus stage — each column is one).
            if ($pipelineId) {
                $q->where('deals.lead_pipeline_id', $pipelineId);
            }

            app(DealFilters::class)->apply($q, $request);

            // Apply permission-based filtering
            $dealRules = [
                'added' => 'deals.added_by',
                'owned' => function ($q, $user) {
                    DealAccess::applyOwned($q, $user, Ability::View);
                },
            ];
            PermissionService::applyScope($q, user(), 'view_deals', $dealRules);
        }])
            ->where('lead_pipeline_id', $pipelineId)
            ->with('userSetting')
            ->orderBy('priority', 'asc')
            ->get()
            // A stage the filter excludes is not a column of the board.
            ->reject(fn (PipelineStage $stage) => app(DealFilters::class)->stageExcluded($request, $stage->id))
            ->values();

        // Calculate total value per column
        foreach ($boardColumns as $column) {
            $totalValueQuery = Deal::where('pipeline_stage_id', $column->id);

            if ($pipelineId) {
                $totalValueQuery->where('lead_pipeline_id', $pipelineId);
            }

            // Apply same filters for total value calculation
            app(DealFilters::class)->apply($totalValueQuery, $request);

            // Apply permission-based filtering
            $dealRules = [
                'added' => 'added_by',
                'owned' => function ($q, $user) {
                    DealAccess::applyOwned($q, $user, Ability::View);
                },
            ];
            PermissionService::applyScope($totalValueQuery, user(), 'view_deals', $dealRules);

            $column->total_value = $totalValueQuery->sum('value');
            $column->deals = []; // Deals will be fetched via API for infinite scroll
        }

        return $boardColumns;
    }

    /**
     * API endpoint for kanban column deals with pagination (infinite scroll)
     */
    public function getKanbanDeals(Request $request)
    {
        $pipelineStageId = $request->pipeline_stage_id;

        if (! $pipelineStageId) {
            return Reply::dataOnly(['deals' => ['data' => [], 'next_page_url' => null]]);
        }

        $dealsQuery = $this->getDealsQuery($request, $pipelineStageId);
        $dealsQuery->orderBy('deals.created_at', 'desc');

        $deals = $dealsQuery->paginate(10);

        // Transform deals to include custom fields
        $deals->getCollection()->transform(function ($deal) {
            $deal = $deal->withCustomFields();
            $deal->setAttribute('created_at', $deal->created_at?->toIso8601String());
            $deal->setAttribute('updated_at', $deal->updated_at?->toIso8601String());

            return $deal;
        });

        return Reply::dataOnly(['deals' => $deals]);
    }

    /**
     * Minimal data for Inertia Deals Index (docs/leads-deals-index-performance-checklist.md, Tasks D1/D2/S1).
     *
     * index() needs exactly:
     * - $this->pipelines       -> 'allPipelines' Inertia prop
     * - $this->defaultPipeline -> 'defaultPipeline' prop + fallback pipeline id for getBoardColumns()
     *
     * Do not reintroduce Deal::all() / unused Blade stats here.
     * Do not call getDealFormData() from index() (S1) — SaveDealModal (M1) and
     * filters/bulk actions (M3) load reference data via /account/api/form-data.
     */
    protected function loadDataForInertiaIndex(): void
    {
        $this->pipelines = LeadPipeline::visibleInSystem()->get();
        $this->defaultPipeline = LeadPipeline::where('default', 1)->first();
    }

    /**
     * Blade-era kitchen-sink loader. Only show() still calls this.
     * Do NOT call from index(); use loadDataForInertiaIndex() instead
     * (loadDealData() alone loads every deal into memory via Deal::all()).
     */
    protected function loadDataForView()
    {
        $this->loadPipelineData();
        $this->loadDealData();
        $this->loadLeadAgents();
        $this->loadDealWatcher();
        $this->loadDealLeads();
        $this->loadPackages();
    }

    protected function loadPipelineData()
    {
        $this->pipelines = LeadPipeline::visibleInSystem()->get();
        $defaultPipeline = LeadPipeline::where('default', 1)->first();
        $this->defaultPipeline = $defaultPipeline;
        $this->stages = PipelineStage::where('lead_pipeline_id', optional($defaultPipeline)->id)->get();
        $this->categories = LeadCategory::all();
        $this->sources = LeadSource::all();
    }

    protected function loadDealData()
    {
        $this->totalDeals = Deal::all();
        $this->totalClientConverted = $this->totalDeals->whereNotNull('client_id')->count();
        $this->totalLeads = $this->totalDeals->count();
        $this->pendingLeadFollowUps = DealFollowUp::whereDate('next_follow_up_date', '<=', now()->format('Y-m-d'))
            ->join('deals', 'deals.id', 'lead_follow_up.deal_id')
            ->where('deals.next_follow_up', 'yes')
            ->groupBy('lead_follow_up.deal_id')
            ->count();
        $this->dealAgents = LeadAgent::with('user')
            ->whereHas('user', function ($q) {
                $q->where('status', 'active');
            })->where('status', 'enabled')->groupBy('user_id')->get();
    }

    protected function loadLeadAgents()
    {
        $this->leadAgents = LeadAgent::with('user')
            ->whereHas('user', function ($q) {
                $q->where('status', 'active');
            })->groupBy('user_id')->get();

        $this->nonActiveLeadAgents = LeadAgent::with('user')
            ->whereHas('user', function ($q) {
                $q->where('status', '!=', 'active');
            })->groupBy('user_id')->get();
    }

    protected function loadDealWatcher()
    {
        $this->dealWatcher = User::allEmployees(null);

        if (in_array($this->viewEmployeePermission, ['added', 'owned', 'both'])) {
            $this->dealWatcher = $this->dealWatcher->where(function ($query) {
                $query->when($this->viewEmployeePermission == 'added', function ($q) {
                    $q->where('employee_details.added_by', user()->id);
                })->when($this->viewEmployeePermission == 'owned', function ($q) {
                    $q->where('employee_details.user_id', user()->id);
                })->when($this->viewEmployeePermission == 'both', function ($q) {
                    $q->where('employee_details.user_id', user()->id)
                        ->orWhere('employee_details.added_by', user()->id);
                });
            });
        }
    }

    protected function loadDealLeads()
    {
        $this->dealLeads = Lead::select(['id', 'client_name'])->get();
    }

    protected function loadPackages()
    {
        $this->packages = Package::all();
    }

    public function show($id)
    {
        $props = $this->showProps($id);

        return is_array($props) ? Inertia::render('Deals/Show', $props) : $props;
    }

    /**
     * Deferred props the agent workspace's contact page never reads. Inertia
     * fetches every deferred group a response lists, so these are left out
     * rather than loaded and ignored (leadContacts alone is every lead).
     */
    public const AGENT_CONTACT_UNUSED_PROPS = [
        'histories',
        'activities',
        'taskLabels',
        'leadContacts',
        'nonActiveLeadAgents',
        'pipelineCustomFieldCategoryIdsByPipeline',
    ];

    /**
     * The agent workspace's contact page in its deal state
     * (/agent/people/{lead}/deals/{deal}). Same access check and props as
     * show(), plus the person's other deals for the second row.
     */
    public function agentShow($lead, $deal, ContactDeals $contactDeals)
    {
        // The deal must belong to this person; checked before the heavy load.
        $leadId = Deal::whereKey($deal)->value('lead_id');
        abort_if($leadId === null || (int) $leadId !== (int) $lead, 404);

        $props = $this->showProps($deal);
        if (! is_array($props)) {
            return $props;
        }

        // A deal can be visible to someone the lead is not: they get the deal
        // only, with nothing of the lead's own details sent.
        $person = Lead::query()->with('leadOwner:id,name')->whereKey((int) $lead)->first();
        $restricted = $person === null || ! LeadVisibility::canView(user(), $person);
        if ($restricted) {
            $props = LeadVisibility::withoutLeadDetails($props, $person?->leadOwner?->name, (int) user()->id);
        }

        $siblings = $contactDeals->forLead((int) $lead, user());
        if ($restricted) {
            // The lead's other deals are part of the lead: only this deal is sent.
            $siblings = array_values(array_filter($siblings, fn (array $summary) => (int) $summary['id'] === (int) $deal));
        }

        // The person's details stay editable once they have a deal (canvas
        // L8-06): the same permission and options the lead page edits with,
        // the options loaded after first paint.
        $contactEdit = $restricted ? [] : [
            'editLeadPermission' => user()->permission('edit_lead'),
            'contactEditOptions' => Inertia::defer(fn () => [
                'salutations' => collect(Salutation::cases())->map(fn (Salutation $salutation) => [
                    'value' => $salutation->value,
                    'label' => $salutation->label(),
                ])->values(),
                'ageRanges' => collect(AgeRange::cases())->map(fn (AgeRange $ageRange) => [
                    'value' => $ageRange->value,
                    'label' => $ageRange->label(),
                ])->values(),
                'countries' => countries(),
                'sources' => LeadSource::all(),
                'categories' => LeadCategory::all(),
            ]),
        ];

        return Inertia::render('AgentWorkspace/ContactDeal', array_merge(
            Arr::except($props, self::AGENT_CONTACT_UNUSED_PROPS),
            ['contactDeals' => $siblings],
            $contactEdit,
        ));
    }

    /**
     * /agent/deals/{deal}: opens a deal in the agent workspace, on its
     * person's contact page. Links that only know the deal id (Today's tasks
     * and meetings) go through here. A deal with no person opens the deal page.
     * Access is checked by the page it lands on.
     */
    public function agentOpen($deal): RedirectResponse
    {
        $found = Deal::whereKey($deal)->first(['id', 'lead_id']);
        abort_if($found === null, 404);

        if ($found->lead_id === null) {
            return redirect()->route('deals.show', $found->id);
        }

        return redirect()->route('agent.people.deal', ['lead' => $found->lead_id, 'deal' => $found->id]);
    }

    /**
     * Most open deals the board and list carry; a pipeline beyond that is
     * narrowed with the filters (the page says so).
     */
    public const AGENT_DEALS_LIMIT = 500;

    /**
     * Deals: the agent workspace's board and list of one pipeline's open
     * deals. Runs on the Deals index's own filters and view_deals scope. The
     * stage columns and the month's won and lost come with the page; the
     * deals, then what is worked out for them (conditions met, last
     * activity), follow as deferred groups so the page paints first.
     */
    public function agentIndex(Request $request, DealPulse $pulse)
    {
        // A bookmarkable page: a denial is a 403, not a redirect back.
        abort_unless(in_array($this->viewLeadPermission, ['all', 'added', 'owned', 'both']), 403);

        $this->loadDataForInertiaIndex();
        $filters = app(DealFilters::class);

        $requested = $filters->includedValues($request, 'lead_pipeline_id');
        $pipelineId = count($requested) === 1
            ? (int) $requested[0]
            : (int) $this->pipelineOutsideExclusion($request);

        // The page is one pipeline's open deals; the outcome filter, the page
        // and the in-list search (done in the browser) are not part of it.
        $query = $request->except(['outcome_status', 'lead_pipeline_id', 'lead_pipeline_id_mode', 'page', 'view', 'search']);
        $filterRequest = Request::create('/', 'GET', array_merge($query, ['lead_pipeline_id' => $pipelineId]));
        // Every pipeline excluded: the one kept for the page is itself ruled out.
        $nothingToShow = $filters->pipelineExcluded($request, $pipelineId);

        $stages = PipelineStage::query()
            ->where('lead_pipeline_id', $pipelineId)
            ->orderBy('priority')
            ->get(['id', 'name', 'label_color', 'priority']);

        $totals = $this->agentDealsBase($filterRequest, $pipelineId, $nothingToShow)
            ->whereNull('deals.outcome_status')
            ->toBase()
            ->selectRaw('deals.pipeline_stage_id as stage_id, COUNT(*) as deals_count, COALESCE(SUM(deals.value), 0) as total_value')
            ->groupBy('deals.pipeline_stage_id')
            ->get()
            ->keyBy('stage_id');

        $monthStart = now()->startOfMonth();
        $outcome = fn (OutcomeStatus $status, string $dateExpression) => (array) $this->agentDealsBase($filterRequest, $pipelineId, $nothingToShow)
            ->where('deals.outcome_status', $status->value)
            ->whereRaw($dateExpression.' >= ?', [$monthStart])
            ->toBase()
            ->selectRaw('COUNT(*) as deals_count, COALESCE(SUM(deals.value), 0) as total_value')
            ->first();

        $won = $outcome(OutcomeStatus::Won, 'COALESCE(deals.won_at, deals.updated_at)');
        $lost = $outcome(OutcomeStatus::Lost, 'deals.updated_at');

        $mapDeals = fn () => $this->agentDealsBase($filterRequest, $pipelineId, $nothingToShow)
            ->whereNull('deals.outcome_status')
            ->with(['leadAgent.user:id,name', 'contact:id,client_name', 'currency:id,currency_symbol,currency_code'])
            ->select('deals.id', 'deals.name', 'deals.lead_id', 'deals.lead_pipeline_id', 'deals.pipeline_stage_id', 'deals.agent_id', 'deals.added_by', 'deals.value', 'deals.currency_id', 'deals.is_locked', 'deals.created_at')
            ->addSelect(['next_meeting_at' => DealFollowUp::query()
                ->selectRaw('MIN(lead_follow_up.next_follow_up_date)')
                ->whereColumn('lead_follow_up.deal_id', 'deals.id')
                ->where('lead_follow_up.next_follow_up_date', '>=', now())
                ->where(fn ($q) => $q->whereNull('lead_follow_up.status')->orWhereNotIn('lead_follow_up.status', ['cancelled', 'completed'])),
            ])
            ->orderByRaw('next_meeting_at IS NULL')
            ->orderBy('next_meeting_at')
            ->orderBy('deals.id')
            ->limit(self::AGENT_DEALS_LIMIT);

        $navVisibility = FeatureFlags::enabled('crm.pipeline-nav-visibility');

        return Inertia::render('AgentWorkspace/Deals', [
            'pageTitle' => __('pages.agent_workspace.deals.title'),
            'userId' => (int) user()->id,
            // `visible` combines nav-visibility + system-visibility; the default pipeline is always visible.
            'pipelines' => $this->pipelines->map(fn ($pipeline) => [
                'id' => (int) $pipeline->id,
                'name' => $pipeline->name,
                'visible' => ((bool) $pipeline->default || ! $pipeline->hidden_from_system)
                    && (! $navVisibility || (bool) $pipeline->default || ! $pipeline->hidden_from_nav),
            ])->values(),
            'pipelineId' => $pipelineId,
            'filters' => $request->only([
                'lead_pipeline_id', 'pipeline_stage_id', 'category_id', 'source_id', 'package_id', 'agent_id',
                'is_locked', 'start_date', 'end_date', 'close_start', 'close_end', 'min_value_range', 'max_value_range',
            ]),
            'stages' => $stages->map(fn (PipelineStage $stage) => [
                'id' => (int) $stage->id,
                'name' => $stage->name,
                'color' => $stage->label_color,
                'deals_count' => (int) ($totals[$stage->id]->deals_count ?? 0),
                'total_value' => (float) ($totals[$stage->id]->total_value ?? 0),
            ])->values(),
            'currencySymbol' => (is_object($company = company()) ? $company->currency?->currency_symbol : null) ?? '€',
            'month' => [
                'won' => ['count' => (int) ($won['deals_count'] ?? 0), 'value' => (float) ($won['total_value'] ?? 0)],
                'lost' => ['count' => (int) ($lost['deals_count'] ?? 0), 'value' => (float) ($lost['total_value'] ?? 0)],
            ],
            'limit' => self::AGENT_DEALS_LIMIT,
            'deals' => Inertia::defer(fn () => $mapDeals()->get()->map(fn (Deal $deal) => [
                'id' => (int) $deal->id,
                'name' => $deal->name,
                'lead_id' => $deal->lead_id ? (int) $deal->lead_id : null,
                'stage_id' => (int) $deal->pipeline_stage_id,
                'person' => $deal->contact?->client_name,
                'value' => (float) $deal->value,
                'currency' => $deal->currency?->currency_symbol,
                'locked' => (bool) $deal->is_locked,
                'created_at' => $deal->created_at?->toIso8601String(),
                'agent_id' => $deal->leadAgent?->user_id ? (int) $deal->leadAgent->user_id : null,
                'agent_name' => $deal->leadAgent?->user?->name,
                'added_by' => $deal->added_by ? (int) $deal->added_by : null,
                'next_meeting_at' => $deal->getRawOriginal('next_meeting_at')
                    ? \Carbon\Carbon::parse($deal->getRawOriginal('next_meeting_at'), config('app.timezone'))->toIso8601String()
                    : null,
            ])->values(), 'deals'),
            'dealExtras' => Inertia::defer(fn () => $pulse->forDeals(
                // Every deal column, so the automation conditions can read native fields too.
                $mapDeals()->addSelect('deals.*')->with(['hibarrFields', 'contact'])->get()
            ), 'extras'),
        ]);
    }

    /**
     * The deals the viewer may see in a pipeline, narrowed by the Deals
     * filters (the same ones as the Deals index), before any deal columns
     * are chosen.
     */
    private function agentDealsBase(Request $filterRequest, int $pipelineId, bool $nothingToShow = false)
    {
        $filters = app(DealFilters::class);
        $query = Deal::query()->where('deals.lead_pipeline_id', $pipelineId);

        if ($nothingToShow) {
            $query->whereRaw('1 = 0');
        }

        $filters->applyColumn($query, $filterRequest, 'pipeline_stage_id', 'deals.pipeline_stage_id');

        $filters->apply($query, $filterRequest);

        PermissionService::applyScope($query, user(), 'view_deals', [
            'added' => 'deals.added_by',
            'owned' => function ($q, $user) {
                $q->where(function ($query) use ($user) {
                    $query->whereHas('leadAgent', fn ($q) => $q->where('user_id', $user->id))
                        ->orWhereHas('dealParticipants', fn ($q) => $q->where('users.id', $user->id))
                        ->orWhereHas('dealWatchers', fn ($q) => $q->where('users.id', $user->id));
                });
            },
        ]);

        return $query;
    }

    /**
     * The deal page's props: the shell plus the deferred groups. Returns a
     * redirect instead when an Inertia request has no access to the deal
     * (a plain request without access gets a 403).
     *
     * @return array<string, mixed>|RedirectResponse
     */
    protected function showProps($id): array|RedirectResponse
    {
        // Shell vs deferred prop matrix: docs/inertia-react-performance-checklist.md (Task C1).
        // Deferred keys use Inertia::defer (Task C3).

        $deal = Deal::with([
            'leadAgent.user',
            'contact.leadSource',
            'contact.leadOwner',
            'contact.lifecycleStatus',
            'contact.category',
            'contact.categories',
            'contact.marketing',
            'category',
            'pipeline.stages',
            'leadStage',
            'currency',
            'products' => function ($query) {
                $query->select('products.id', 'products.name')
                    ->with(['property' => function ($pq) {
                        // `project_location_id` is selected so the appended
                        // `effective_location` accessor can resolve; the two
                        // location relations are eager-loaded so it does not
                        // lazy-load one query per attached property.
                        $pq->select('id', 'product_id', 'developer_project_id', 'project_location_id', 'title', 'property_type', 'sale_type', 'price', 'bedrooms', 'bathrooms', 'city', 'area', 'land_size', 'status', 'photos', 'unit_style', 'view_types', 'furniture_status', 'primary_category', 'construction_status');
                        $pq->with(['developerProject' => function ($dpq) {
                            $dpq->select('id', 'name', 'availability_link', 'project_location_id')
                                ->with(['location:id,name,city,area']);
                        }]);
                        $pq->with(['projectLocation:id,name,city,area']);
                    }]);
            },
            'packages:id,name,value',
            'hibarrFields',
            'offerApplications.offer',
            'dealWatchers' => function ($query) {
                $query->withoutGlobalScope(ActiveScope::class)
                    ->select('users.id', 'users.name', 'users.image', 'users.email', 'users.status')
                    ->with('employeeDetail.designation:id,name')
                    ->where('users.status', '!=', 'deactive')
                    ->orderBy('users.name')
                    ->orderBy('users.id');
            },
            'dealParticipants' => function ($query) {
                $query->withoutGlobalScope(ActiveScope::class)
                    ->select('users.id', 'users.name', 'users.image', 'users.email', 'users.status')
                    ->with('employeeDetail.designation:id,name')
                    ->where('users.status', '!=', 'deactive')
                    ->orderBy('users.name');
            },
            'leadFlightItineraries',
        ])->findOrFail($id);

        // No loadDataForView() here — same reason index() skips it. It populates
        // $this->* for Blade's $this->data contract (Deal::all(), every lead, all
        // watchers, agents, packages, pipelines), and this action returns an
        // Inertia response that reads none of it: 18 queries for 15 properties
        // referenced zero times.

        // One query for the deal's and its lead's custom field values instead
        // of two (CustomFieldsTrait::loadCustomFieldsDataBatch()) — primes
        // both instances' caches before the reads below run.
        Deal::primeCustomFieldsDataBatch([$deal, $deal->contact]);

        // Load custom fields data
        $deal = $deal->withCustomFields();

        // Get custom fields data explicitly
        $customFieldsData = $deal->getCustomFieldsData();

        // Lead custom fields — computed eagerly so the analysis modal has them on first open.
        // A lead-owned FILE field's value is stored directly on the lead (shared
        // across every deal on that lead), so the lead's own getCustomFieldsData()
        // already has it — no per-deal lookup needed.
        if ($deal->contact) {
            $deal->contact->withCustomFields();
            $leadCustomFieldsData = $deal->contact->getCustomFieldsData()->toArray();
            $leadContactGroup = $deal->contact->getCustomFieldGroupsWithFields();
            $leadCustomFields = $leadContactGroup ? ($leadContactGroup->fields ?? []) : [];
        } else {
            $leadCustomFieldsData = [];
            $leadCustomFields = [];
        }

        $getCustomFieldGroupsWithFields = $deal->getCustomFieldGroupsWithFields();
        $this->fields = $getCustomFieldGroupsWithFields ? $getCustomFieldGroupsWithFields->fields : [];

        $dealRules = [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->isVisibleToUser($user->id),
        ];

        $access = PermissionService::checkAccess(user(), 'view_deals', $deal, $dealRules);

        if (! $access['canAccess']) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $productNames = $deal->products->pluck('name')->toArray();

        $scopeResolver = app(PipelineScopeResolverService::class);

        $visibleDealFieldKeys = $scopeResolver->resolveFieldKeys(
            $deal->lead_pipeline_id,
            $deal->pipeline_stage_id,
            Deal::CUSTOM_FIELD_MODEL,
            $deal->company_id
        );
        $visibleLeadFieldKeys = $scopeResolver->resolveFieldKeys(
            $deal->lead_pipeline_id,
            $deal->pipeline_stage_id,
            Lead::CUSTOM_FIELD_MODEL,
            $deal->company_id
        );

        $fields = $getCustomFieldGroupsWithFields ? $getCustomFieldGroupsWithFields->fields : [];

        $meetingTypes = \App\Models\MeetingType::where('company_id', company()->id)
            ->select('id', 'name', 'color')
            ->get();

        $permissions = [
            'view_deal_note' => user()->permission('view_deal_note'),
            'add_deal_note' => user()->permission('add_deal_note'),
            'edit_deal_note' => user()->permission('edit_deal_note'),
            'delete_deal_note' => user()->permission('delete_deal_note'),
            'view_lead_follow_up' => user()->permission('view_lead_follow_up'),
            'add_lead_follow_up' => user()->permission('add_lead_follow_up'),
            'edit_lead_follow_up' => user()->permission('edit_lead_follow_up'),
            'delete_lead_follow_up' => user()->permission('delete_lead_follow_up'),
            'view_lead_proposals' => user()->permission('view_lead_proposals'),
            'add_lead_proposals' => user()->permission('add_lead_proposals'),
            'edit_lead_proposals' => user()->permission('edit_lead_proposals'),
            'delete_lead_proposals' => user()->permission('delete_lead_proposals'),
            'add_invoices' => user()->permission('add_invoices'),
            'view_lead_files' => user()->permission('view_lead_files'),
            'add_lead_files' => user()->permission('add_lead_files'),
            'edit_lead_files' => user()->permission('edit_lead_files'),
            'delete_lead_files' => user()->permission('delete_lead_files'),
            'delete_deals' => user()->permission('delete_deals'),
            'view_tasks' => user()->permission('view_tasks'),
            'add_tasks' => user()->permission('add_tasks'),
            'edit_tasks' => user()->permission('edit_tasks'),
            'delete_tasks' => user()->permission('delete_tasks'),
            'change_status' => user()->permission('change_status'),
            'add_task_comments' => user()->permission('add_task_comments'),
            'delete_task_comments' => user()->permission('delete_task_comments'),
            'view_task_category' => user()->permission('view_task_category'),
        ];

        $dealWithCustomFields = $deal->append('total_discount')->toArray();
        $dealWithCustomFields['custom_fields_data'] = $customFieldsData;
        $dealWithCustomFields['created_at'] = $deal->created_at?->toIso8601String();
        $dealWithCustomFields['updated_at'] = $deal->updated_at?->toIso8601String();
        $dealWithCustomFields['value_breakdown'] = app(\App\Services\MlmCommissionService::class)->attachCommissionSummary(
            app(DealValueResolver::class)->getBreakdown($deal),
            $deal,
            user()
        );
        $dealWithCustomFields['analysis_status'] = $deal->analysis_status ?? 'pending';
        $dealWithCustomFields['analysis_completed_at'] = $deal->analysis_completed_at?->toIso8601String();
        $dealWithCustomFields['analysis_completed_by'] = $deal->analysis_completed_by;
        // Always an object/array, never absent: the analysis modal reads it on mount.
        $dealWithCustomFields['analysis_unanswered'] = $deal->analysis_unanswered ?? [];

        // C1 shell form metadata only — deferred form keys load via Inertia::defer below.
        $formData = $this->getDealShowShellFormData();

        $dealId = (int) $id;

        return array_merge($formData, [
            'deal' => $dealWithCustomFields,
            'productNames' => $productNames,
            'visibleDealFieldKeys' => $visibleDealFieldKeys,
            'visibleLeadFieldKeys' => $visibleLeadFieldKeys,
            'scopedCustomFieldCategoryIds' => $scopeResolver->resolveCategoryIds(
                $deal->lead_pipeline_id,
                $deal->pipeline_stage_id,
                $deal->company_id
            ),
            'allPipelineCustomFieldCategoryIds' => $scopeResolver->resolveAllCategoryIds(
                $deal->lead_pipeline_id,
                $deal->company_id
            ),
            'fields' => $fields ?: ($formData['customFields'] ?? []),
            'meetingTypes' => $meetingTypes,
            'permissions' => $permissions,
            // Server-decided edit/delete + the grant it comes through; null while crm.record-access-ui is off.
            'access' => app(\App\Services\Visibility\RecordAccessPresenter::class)->forDeal($deal, user()),
            'pageTitle' => $deal->name,
            'dealAiSummary' => \App\Support\FeatureFlags::enabled('sales.ai-entity-summary')
                ? app(\App\Services\EntitySummary\DealSummaryService::class)->getCached($deal)
                : null,
            'restrictPackageOrProperty' => (bool) (\App\Models\LeadSetting::first()->restrict_package_or_property ?? false),
            // Fail-closed Email gate (flag + pilot). Timeline groups (E-28);
            // Quick action / composer follow in E-29.
            'emailQuickAction' => EmailFeature::quickActionFor(user()),

            // Explicit pipeline offering_type: package-only hides properties /
            // recommendations / offers; property-only hides packages; both shows either.
            'pipelineHasPackages' => (bool) optional($deal->pipeline)->isPackageOffering(),
            'pipelineOfferingType' => optional($deal->pipeline)?->offeringType()
                ?? \App\Models\LeadPipeline::OFFERING_PROPERTY,

            // ---- C1 deferred (queries run only when Inertia resolves these) ----
            // notes / dealFollowUps / files / tasks are no longer deferred props —
            // they were all bundled into Inertia's single default group, so one
            // slow/broken closure among the 17 here could stall every one of them
            // at once (notes, tasks, meetings and files tabs all stuck loading
            // together). Each now fetches independently via its own JSON endpoint
            // (deals.notes.index / deals.tasks.index / deals.meetings.index /
            // deals.files.index) the same way offers/recommendations already do —
            // one tab's slow request can no longer block the others.
            // The rest are still deferred, but split into explicit groups so a
            // slow query in one group no longer blocks the others either.
            'proposals' => Inertia::defer(function () use ($dealId) {
                if (! in_array(user()->permission('view_lead_proposals'), ['all', 'added'])) {
                    return collect();
                }

                $proposals = Proposal::with([
                    'addedBy:id,name,image',
                    'currency:id,currency_symbol,currency_code',
                    'signature',
                ])
                    ->where('deal_id', $dealId)
                    ->orderBy('created_at', 'desc')
                    ->get();

                if (user()->permission('view_lead_proposals') == 'added') {
                    return $proposals->where('added_by', user()->id)->values();
                }

                return $proposals;
            }, 'timeline'),
            'histories' => Inertia::defer(fn () => DealHistory::where('deal_id', $dealId)
                ->orderBy('created_at', 'desc')
                ->limit(200)
                ->get(), 'timeline'),
            'activities' => Inertia::defer(fn () => CommunicationActivity::where('deal_id', $dealId)
                ->with(['deal', 'lead'])
                ->orderBy('timestamp', 'desc')
                ->limit(200)
                ->get(), 'timeline'),
            'consents' => Inertia::defer(fn () => PurposeConsent::with(['lead' => function ($query) use ($dealId) {
                $query->where('lead_id', $dealId)->orderByDesc('created_at');
            }])->get(), 'timeline'),
            'gdprSetting' => Inertia::defer(fn () => GdprSetting::first(), 'timeline'),
            'taskCategories' => Inertia::defer(fn () => \App\Models\TaskCategory::all(), 'taskMeta'),
            'taskLabels' => Inertia::defer(fn () => \App\Models\TaskLabelList::all(), 'taskMeta'),
            'taskBoardColumns' => Inertia::defer(fn () => \App\Models\TaskboardColumn::orderBy('priority')->get(), 'taskMeta'),
            // Required by task/meeting assignee pickers — must not wait on formMeta.
            'employees' => User::allEmployees(null, true),
            'projects' => Inertia::defer(fn () => \App\Models\Project::all(), 'formMeta'),
            'leadContacts' => Inertia::defer(fn () => Lead::allLeads(), 'formMeta'),
            'nonActiveLeadAgents' => Inertia::defer(fn () => LeadAgent::with('user')->whereHas('user', function ($q) {
                $q->where('status', '!=', 'active');
            })->get(), 'formMeta'),
            'pipelineCustomFieldCategoryIdsByPipeline' => Inertia::defer(function () {
                return LeadPipeline::query()
                    ->with('customFieldCategories:id')
                    ->get()
                    ->mapWithKeys(function (LeadPipeline $pipeline) {
                        return [
                            (string) $pipeline->id => $pipeline->customFieldCategories->pluck('id')->values()->all(),
                        ];
                    })
                    ->toArray();
            }, 'formMeta'),
            // Powers the pipeline stepper's hover tooltip: what has to be true
            // on the deal before an automation will move it into a given
            // stage. Keyed by target stage id (stage ids are unique across
            // pipelines) — mirrors DealAutomationService::evaluateConditions,
            // read-only here, so it can never drift into actually gating the
            // move.
            'stageAutomationRequirements' => Inertia::defer(
                fn () => $this->buildStageAutomationRequirements(),
                'formMeta'
            ),
            'leadCustomFieldsData' => $leadCustomFieldsData,
            'leadCustomFields' => $leadCustomFields,
            // Synchronous, not deferred: the analysis modal opens on mount, so the
            // script is on the critical path. Deferring it meant first paint had no
            // script and the modal rendered a custom-field-category fallback before
            // snapping to the real sections. Two indexed queries (pipeline_id is
            // unique) is a cheap price for never rendering the wrong structure.
            ...(\App\Support\FeatureFlags::enabled('crm.deal-analysis') ? [
                'analysisScript' => (function () use ($deal) {
                    $script = \App\Models\PipelineAnalysisScript::with('items')
                        ->where('pipeline_id', $deal->lead_pipeline_id)
                        ->first();
                    if (! $script) {
                        return ['items' => []];
                    }

                    return [
                        'items' => $script->items->values()->map(fn ($i) => [
                            'id' => $i->id,
                            'type' => $i->type,
                            'item_key' => $i->item_key,
                            'label_override' => $i->label_override,
                            'guide_text' => $i->guide_text,
                            'is_required' => (bool) $i->is_required,
                            'position' => $i->position,
                        ]),
                    ];
                })(),
            ] : []),
        ]);
    }

    /**
     * Stage-transition automation conditions for the pipeline stepper tooltip,
     * with human-readable field labels and values (not raw custom_field_N / 1|0).
     *
     * @return array<int|string, list<array{field: string, label: string, operator: string, value: mixed, raw_value: mixed}>>
     */
    private function buildStageAutomationRequirements(): array
    {
        $automations = DealAutomation::query()
            ->where('active', true)
            ->with(['conditions', 'actions'])
            ->get();

        $fieldLabels = [
            'value' => 'Deal Value',
            'pipeline_stage_id' => 'Stage',
            'interested_in' => 'Interested In',
            'motivation' => 'Motivation',
            'purchase_timeline' => 'Purchase Timeline',
            'budget_range' => 'Budget Range',
            'message' => 'Message',
            'strategy_meeting_booked' => 'Strategy Meeting Booked',
            'downpayment_paid' => 'Downpayment Paid',
            'inspection_trip_date' => 'Inspection Trip Date',
            'deposit_confirmation' => 'Deposit Confirmation',
            'reservation_agreement' => 'Reservation Agreement',
            'sales_contract' => 'Sales Contract',
            'followup_count' => 'Follow-up Count',
            'last_followup_days_ago' => 'Days Since Last Follow-up',
            'last_followup_status' => 'Last Follow-up Status',
            'next_followup_date' => 'Next Follow-up Date',
        ];

        $booleanFields = [
            'strategy_meeting_booked',
            'downpayment_paid',
            'deposit_confirmation',
            'reservation_agreement',
            'sales_contract',
        ];

        $customFieldIds = $automations
            ->flatMap(fn (DealAutomation $automation) => $automation->conditions)
            ->pluck('field')
            ->filter(fn ($field) => is_string($field) && str_starts_with($field, 'custom_field_'))
            ->map(fn (string $field) => (int) str_replace('custom_field_', '', $field))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $customFields = $customFieldIds === []
            ? collect()
            : CustomField::query()->whereIn('id', $customFieldIds)->get()->keyBy('id');

        $stageIds = $automations
            ->flatMap(fn (DealAutomation $automation) => $automation->conditions)
            ->filter(fn ($condition) => ($condition->field ?? null) === 'pipeline_stage_id')
            ->pluck('value')
            ->filter(fn ($value) => is_numeric($value))
            ->map(fn ($value) => (int) $value)
            ->unique()
            ->values()
            ->all();

        $stageNames = $stageIds === []
            ? collect()
            : PipelineStage::query()->whereIn('id', $stageIds)->pluck('name', 'id');

        return $automations
            ->flatMap(function (DealAutomation $automation) use ($fieldLabels, $booleanFields, $customFields, $stageNames) {
                if ($automation->conditions->isEmpty()) {
                    return [];
                }

                $conditions = $automation->conditions
                    ->map(function ($condition) use ($fieldLabels, $booleanFields, $customFields, $stageNames) {
                        $field = (string) ($condition->field ?? '');

                        return [
                            'field' => $field,
                            'label' => $this->resolveAutomationConditionLabel($field, $fieldLabels, $customFields),
                            'operator' => $condition->operator,
                            // Display-only (Yes/No, option labels, stage names).
                            'value' => $this->formatAutomationConditionValue(
                                $field,
                                $condition->value,
                                $booleanFields,
                                $customFields,
                                $stageNames
                            ),
                            // Unformatted value for client-side "is this met?" checks.
                            'raw_value' => $condition->value,
                        ];
                    })
                    ->values()
                    ->all();

                return $automation->actions
                    ->filter(fn ($action) => ($action->action_type ?? 'stage_transition') === 'stage_transition' && $action->target_stage_id)
                    ->map(fn ($action) => [
                        'stage_id' => $action->target_stage_id,
                        'conditions' => $conditions,
                    ]);
            })
            ->groupBy('stage_id')
            ->map(fn ($group) => $group->pluck('conditions')->flatten(1)->values())
            ->toArray();
    }

    /**
     * @param  array<string, string>  $fieldLabels
     * @param  \Illuminate\Support\Collection<int, CustomField>  $customFields
     */
    private function resolveAutomationConditionLabel(string $field, array $fieldLabels, Collection $customFields): string
    {
        if (isset($fieldLabels[$field])) {
            return $fieldLabels[$field];
        }

        if (str_starts_with($field, 'custom_field_')) {
            $id = (int) str_replace('custom_field_', '', $field);
            $label = $customFields->get($id)?->label;

            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        $last = str_contains($field, '.') ? substr($field, strrpos($field, '.') + 1) : $field;

        return ucwords(str_replace(['_', '-'], ' ', $last));
    }

    /**
     * @param  list<string>  $booleanFields
     * @param  \Illuminate\Support\Collection<int, CustomField>  $customFields
     * @param  \Illuminate\Support\Collection<int, string>  $stageNames
     */
    private function formatAutomationConditionValue(
        string $field,
        mixed $value,
        array $booleanFields,
        Collection $customFields,
        Collection $stageNames
    ): mixed {
        if ($value === null || $value === '' || $value === '__ANY__') {
            return $value;
        }

        if (is_array($value)) {
            return array_map(
                fn ($item) => $this->formatAutomationConditionValue($field, $item, $booleanFields, $customFields, $stageNames),
                $value
            );
        }

        if (in_array($field, $booleanFields, true)) {
            return ((string) $value === '1' || $value === true) ? 'Yes' : 'No';
        }

        if ($field === 'pipeline_stage_id' && is_numeric($value)) {
            return $stageNames->get((int) $value) ?? $value;
        }

        if (str_starts_with($field, 'custom_field_')) {
            $id = (int) str_replace('custom_field_', '', $field);
            $customField = $customFields->get($id);

            if ($customField) {
                return $this->formatCustomFieldConditionValue($customField, $value);
            }
        }

        return $value;
    }

    private function formatCustomFieldConditionValue(CustomField $customField, mixed $value): mixed
    {
        if (in_array($customField->type, ['select', 'radio', 'checkbox'], true) && ! empty($customField->values)) {
            $options = $customField->values;

            if (is_string($options) && (str_starts_with($options, '[') || str_starts_with($options, '{'))) {
                $decoded = json_decode($options, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $options = $decoded;
                }
            }

            if (is_array($options)) {
                $isList = array_is_list($options);

                foreach ($options as $key => $option) {
                    if (is_array($option)) {
                        $optionValue = $option['value'] ?? null;
                        $optionLabel = $option['label'] ?? $optionValue;
                        if ((string) $optionValue === (string) $value && $optionLabel !== null && $optionLabel !== '') {
                            return $optionLabel;
                        }

                        continue;
                    }

                    // Associative map of value => label.
                    if (! $isList && (string) $key === (string) $value) {
                        return $option;
                    }

                    if ((string) $option === (string) $value) {
                        return $option;
                    }
                }
            }
        }

        return $value;
    }

    /**
     * JSON endpoint for the meetings/follow-ups tab — fetched independently by
     * the frontend instead of riding the page's deferred-prop bundle. Logic
     * relocated verbatim from the former `dealFollowUps` deferred prop.
     */
    public function dealMeetings(Request $request, $id)
    {
        $deal = Deal::findOrFail($id);
        $dealRules = [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->isVisibleToUser($user->id),
        ];
        $access = PermissionService::checkAccess(user(), 'view_deals', $deal, $dealRules);
        abort_403(! $access['canAccess']);

        $dealFollowUps = DealFollowUp::with([
            'addedBy:id,name,image',
            'host:id,name,image',
            'outcomeLoggedBy:id,name,image',
            'meetingType',
            'meetingSummary',
            'lead:id,client_name,salutation,company_name,client_email,mobile,cell,office',
            'deal:id,name,lead_id',
            'deal.contact:id,client_name,salutation,company_name,client_email,mobile,cell,office',
        ])
            ->where('deal_id', $id)
            ->orderBy('next_follow_up_date', 'desc')
            ->get();

        $this->hideContactOfHiddenLeads($dealFollowUps);

        $allParticipantIds = $dealFollowUps->flatMap(fn ($f) => $f->participants ?? [])->unique()->values();
        $participantUsersMap = $allParticipantIds->isEmpty()
            ? collect()
            : User::whereIn('id', $allParticipantIds)->get(['id', 'name', 'image'])->keyBy('id');

        $dealFollowUps->each(function ($f) use ($participantUsersMap) {
            $f->participant_users = collect($f->participants ?? [])
                ->map(fn ($pid) => $participantUsersMap->get($pid))
                ->filter()
                ->map(fn ($u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'image' => $u->image ? $u->image_url : null,
                ])
                ->values()
                ->toArray();
        });

        try {
            app(\App\Email\FollowUps\FollowUpLinker::class)->decorateSourceUuids($dealFollowUps);
        } catch (\Throwable) {
            // Email module unavailable — list still returns.
        }

        return response()->json(['status' => 'success', 'data' => $dealFollowUps]);
    }

    public function dealSallyInsights(Request $request, $id)
    {
        $deal = Deal::findOrFail($id);
        $dealRules = [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->isVisibleToUser($user->id),
        ];
        $access = PermissionService::checkAccess(user(), 'view_deals', $deal, $dealRules);
        abort_403(! $access['canAccess']);

        $service = app(\App\Services\SallyMeetingInsightService::class);

        return response()->json([
            'status' => 'success',
            'data' => $service->serializeMany($service->forDeal((int) $id)),
        ]);
    }

    /**
     * The Sally summary and bullet points are human-editable fields: the
     * bot's versions are starting points, and the team corrects them. The
     * transcript stays read-only — it is the source recording, not CRM copy.
     */
    public function updateDealSallyInsight(Request $request, $dealId, $insight)
    {
        $deal = Deal::findOrFail($dealId);

        $model = SallyMeetingInsight::query()
            ->where('deal_id', $deal->id)
            ->findOrFail($insight);

        // Write gate: deal-scoped insights need edit_deals on the deal; when the
        // insight also carries a lead_id, edit_lead on the lead is required too.
        // Reuses LeadContactController::canEditSallyInsight() so the deal and
        // lead routes enforce identical access (the deal routes cannot bypass
        // the lead edit gate).
        abort_403(! $this->canEditSallyInsight($model));

        $data = $request->validate([
            'summary' => ['nullable', 'string', 'max:50000'],
            'bullet_points' => ['nullable', 'array', 'max:50'],
            'bullet_points.*' => ['string', 'max:2000'],
        ]);

        if (! array_key_exists('summary', $data) && ! array_key_exists('bullet_points', $data)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'summary' => ['Provide a summary or bullet points.'],
            ]);
        }

        app(SallyMeetingInsightService::class)->applyAgentContentEdit(
            $model,
            // A key that is present but null means "clear it" (the card sends
            // summary:null, and ConvertEmptyStringsToNull turns "" into null);
            // the service treats null as "not provided", so map it to empty.
            array_key_exists('summary', $data) ? ($data['summary'] ?? '') : null,
            array_key_exists('bullet_points', $data) ? ($data['bullet_points'] ?? []) : null,
        );

        return response()->json([
            'status' => 'success',
            'message' => __('messages.sallyInsightUpdated'),
            'data' => app(SallyMeetingInsightService::class)->serialize($model->fresh(['meetingFollowUp', 'suggestionLogs'])),
        ]);
    }

    /**
     * Edit a suggested note's working text. Once the suggestion has been
     * logged as a note its text is fixed — the note carries it.
     */
    public function updateDealSallySuggestion(Request $request, $dealId, $insight, $suggestionId)
    {
        $deal = Deal::findOrFail($dealId);

        $model = SallyMeetingInsight::query()
            ->where('deal_id', $deal->id)
            ->findOrFail($insight);

        // Same write gate as updateDealSallyInsight — reuses shared
        // authorization so deal routes cannot bypass the lead edit gate.
        abort_403(! $this->canEditSallyInsight($model));

        $data = $request->validate([
            'text' => ['required', 'string', 'max:5000'],
        ]);

        $service = app(SallyMeetingInsightService::class);
        $service->updateSuggestionText($model, (string) $suggestionId, $data['text']);

        return response()->json([
            'status' => 'success',
            'message' => __('messages.sallyInsightUpdated'),
            'data' => $service->serialize($model->fresh(['meetingFollowUp', 'suggestionLogs'])),
        ]);
    }

    /**
     * Log a suggested note as a normal CRM note on the deal. Logging uses the
     * existing note permissions — no new permission is introduced for the
     * Sally card.
     */
    public function logDealSallySuggestion(Request $request, $dealId, $insight, $suggestionId)
    {
        $deal = Deal::findOrFail($dealId);
        $dealRules = [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->isVisibleToUser($user->id),
        ];
        $access = PermissionService::checkAccess(user(), 'view_deals', $deal, $dealRules);
        abort_403(! $access['canAccess']);

        $model = SallyMeetingInsight::query()
            ->where('deal_id', $deal->id)
            ->findOrFail($insight);

        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:5000'],
        ]);

        // The note this creates follows the insight's owner: a lead-linked
        // insight becomes a LeadNote even on the deal route, so the gate must
        // be the lead's note permission, not the deal's.
        if ($model->lead_id) {
            $lead = Lead::find($model->lead_id);
            $leadRules = ['added' => 'added_by', 'owned' => 'lead_owner'];
            abort_403(
                $lead === null
                || ! PermissionService::checkAccess(user(), 'view_lead', $lead, $leadRules)['canAccess']
            );
            abort_403(! in_array(user()->permission('add_lead_note'), ['all', 'added', 'both']));
        } else {
            abort_403(! in_array(user()->permission('add_deal_note'), ['all', 'added', 'both']));
            $this->abortForDealWatchers($deal);
        }

        app(SallySuggestionLogService::class)->log(
            $model,
            (string) $suggestionId,
            $data['text'] ?? null,
            user(),
        );

        return response()->json([
            'status' => 'success',
            'message' => __('messages.recordSaved'),
            'data' => app(SallyMeetingInsightService::class)->serialize($model->fresh(['meetingFollowUp', 'suggestionLogs'])),
        ]);
    }

    /**
     * Shared Sally insight write gate. Mirrors LeadContactController::canEditSallyInsight():
     * a deal-scoped insight needs edit_deals on the deal; when it also carries a
     * lead_id, edit_lead on the lead is required too. Used by both the deal-route
     * handlers (updateDealSallyInsight, updateDealSallySuggestion) and the lead
     * routes so neither path can bypass the other's gate.
     */
    private function canEditSallyInsight(SallyMeetingInsight $model): bool
    {
        $canEdit = true;

        if ($model->deal_id) {
            $deal = Deal::find($model->deal_id);

            if ($deal === null) {
                return false;
            }

            $dealRules = [
                'added' => 'added_by',
                'owned' => fn ($user, $deal) => $deal->hasTeamMemberAccess($user->id),
            ];
            $canEdit = PermissionService::checkAccess(user(), 'edit_deals', $deal, $dealRules)['canAccess'];
        }

        if ($model->lead_id) {
            $lead = Lead::find($model->lead_id);
            $leadRules = ['added' => 'added_by', 'owned' => 'lead_owner'];
            $leadCanEdit = $lead !== null
                && PermissionService::checkAccess(user(), 'edit_lead', $lead, $leadRules)['canAccess'];
            $canEdit = $model->deal_id ? ($canEdit && $leadCanEdit) : $leadCanEdit;
        }

        return $canEdit;
    }

    /**
     * Watchers can see everything but never write — the same rule the note
     * form applies (DealNoteController::store): watchers are blocked unless
     * they are admins or hold unrestricted edit_deals.
     */
    private function abortForDealWatchers(Deal $deal): void
    {
        $isUnrestrictedWriter = in_array('admin', user_roles())
            || user()->permission('edit_deals') === 'all';

        if (! $isUnrestrictedWriter
            && $deal->added_by != user()->id
            && ! $deal->hasTeamMemberAccess(user()->id)
            && $deal->dealWatchers()->where('user_id', user()->id)->exists()
        ) {
            abort_403(true);
        }
    }

    private function prepareNotesTab(int $dealId): void
    {
        $this->notes = DealNote::where('deal_id', $dealId)->orderBy('created_at', 'desc')->get();
        $viewNotesPermission = user()->permission('view_deal_note');
        abort_403(! ($viewNotesPermission == 'all' || $viewNotesPermission == 'added' || $viewNotesPermission == 'both' || $viewNotesPermission == 'owned'));

        if (user()->permission('view_deal_note') == 'added') {
            $this->notes = $this->notes->where('added_by', user()->id);
        } elseif (user()->permission('view_deal_note') == 'owned') {
            $this->notes = $this->notes->where('added_by', '!=', user()->id);
        }

        $this->tab = 'leads.ajax.notes';
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $this->addPermission = user()->permission('add_deals');
        abort_403(! in_array($this->addPermission, ['all', 'added']));

        $this->employees = User::allEmployees(null, true);

        $defaultStatus = LeadStatus::where('default', '1')->first();
        $this->columnId = ((request('column_id') != '') ? request('column_id') : $defaultStatus->id);
        $this->leadAgents = LeadAgent::with('user')->whereHas('user', function ($q) {
            $q->where('status', 'active');
        })->get();

        $this->stage = (request()->has('column_id') && ! is_null(request()->column_id)) ? PipelineStage::find(request()->column_id) : null;
        $this->contactID = (request()->has('contact_id') && ! is_null(request()->contact_id)) ? request()->contact_id : null;

        $this->leadAgentArray = $this->leadAgents->pluck('user_id')->toArray();

        if ((in_array(user()->id, $this->leadAgentArray))) {
            $this->myAgentId = $this->leadAgents->filter(function ($value, $key) {
                return $value->user_id == user()->id;
            })->first()->id;
        }

        $deal = new Deal;
        $getCustomFieldGroupsWithFields = $deal->getCustomFieldGroupsWithFields();

        if ($getCustomFieldGroupsWithFields) {
            $this->fields = $getCustomFieldGroupsWithFields->fields;
        }

        $this->leadContacts = Lead::allLeads();
        $this->products = Product::all();
        $this->sources = LeadSource::all();
        $this->stages = PipelineStage::all();
        $this->categories = LeadCategory::query();

        if ($this->viewLeadCategoryPermission == 'added') {
            $this->categories->where('added_by', user()->id);
        } elseif ($this->viewLeadCategoryPermission == 'both') {
            $this->categories->where(function ($query) {
                $query->where('added_by', user()->id);
            });
        }

        $this->categories = $this->categories->get();

        $this->leadPipelines = LeadPipeline::visibleInSystem()->orderBy('default', 'DESC')->get();
        $this->leadStages = PipelineStage::all();
        $this->countries = countries();

        $this->pageTitle = __('modules.deal.createTitle');
        $this->salutations = Salutation::cases();

        $this->customFieldCategories = $this->getDealCustomFieldCategories();

        $this->view = 'leads.ajax.create';

        if (request()->ajax()) {
            return $this->returnAjax($this->view);
        }

        // For Inertia requests, return structured data
        if (request()->header('X-Inertia')) {
            return Inertia::render('Deals/Create', $this->data);
        }

        return view('leads.create', $this->data);
    }

    /**
     * @return array|void
     *
     * @throws RelatedResourceNotFoundException
     */
    public function store(StoreRequest $request)
    {
        $this->addPermission = user()->permission('add_deals');
        abort_403(! in_array($this->addPermission, ['all', 'added']));

        $lead = $request->lead_contact ? Lead::find($request->lead_contact) : null;
        $explicitAgentId = $request->filled('agent_id') ? (int) $request->agent_id : null;
        $agentId = app(DealAgentAssignmentService::class)->resolveAgentId(
            $explicitAgentId,
            $lead?->lead_owner ? (int) $lead->lead_owner : null,
            user()?->id,
            $request->filled('category_id') ? (int) $request->category_id : null
        );

        $deal = new Deal;
        $deal->name = $request->name;
        $deal->lead_id = $request->lead_contact;
        $deal->next_follow_up = 'yes';
        $deal->category_id = $request->category_id;
        $deal->lead_pipeline_id = $request->pipeline;
        $deal->pipeline_stage_id = $request->stage_id;
        $deal->agent_id = $agentId;
        $deal->close_date = $request->filled('close_date')
            ? $this->safeCompanyToYmd($request->close_date)
            : null;
        $manualValue = $request->manual_value ?? $request->value ?? 0;
        $hasExplicitManualValue = $request->filled('manual_value') || $request->filled('value');
        $valueSource = $request->filled('value_source')
            ? app(DealValueResolver::class)->normalizeSource($request->value_source)
            : ($hasExplicitManualValue
                ? DealValueResolver::SOURCE_MANUAL
                : DealValueResolver::SOURCE_CALCULATED);
        $deal->manual_value = $manualValue;
        $deal->value_source = $valueSource;
        $deal->value = $valueSource === DealValueResolver::SOURCE_MANUAL ? $manualValue : 0;
        $deal->currency_id = $this->company->currency_id;
        // TODO: THis should be uncommented after testing, and Eisntein sync to resolve issues
        // $deal->strategy_accepted = $request->has('strategy_accepted') ? 1 : 0;
        // $deal->downpayment_confirmed = $request->has('downpayment_confirmed') ? 1 : 0;
        if ($request->exists('reminders')) {
            $deal->reminders = $request->input('reminders');
        }
        if ($request->exists('remind_at')) {
            $deal->remind_at = $request->filled('remind_at') ? $request->remind_at : null;
        }
        $deal->save();

        app(\App\Services\Reminders\DealReminderSync::class)->syncFromDeal($deal->fresh(['leadAgent']));

        // Handle packages
        $packageRouter = app(PackagePipelineRouterService::class);
        if ($request->has('package_id') && $request->package_id) {
            $packageIds = $packageRouter->normalizePackageIds($request->package_id);
            $packageRouter->syncDealPackages($deal, $packageIds);

            if (! empty($packageIds)) {
                app(\App\Services\DealActivityEventService::class)->recordPackagesUpdated(
                    $deal,
                    [],
                    $packageIds,
                    [],
                    Package::whereIn('id', $packageIds)->pluck('name', 'id')->toArray()
                );
            }
        }

        // Handle deal watchers
        if ($request->deal_watcher && is_array($request->deal_watcher)) {
            $watcherIds = $request->deal_watcher;
            $deal->dealWatchers()->sync($watcherIds);
            $deal->load('dealWatchers');
            app(\App\Services\DealActivityEventService::class)->recordWatchersUpdated(
                $deal,
                [],
                $watcherIds,
                [],
                $deal->dealWatchers->pluck('name', 'id')->toArray()
            );
            app(\App\Services\DealNotificationService::class)->notifyWatchersChanged($deal, [], $watcherIds);
        }

        // Handle deal participants
        if ($request->deal_participant && is_array($request->deal_participant)) {
            $participantIds = $request->deal_participant;
            $deal->dealParticipants()->sync($participantIds);
            $deal->load('dealParticipants');
            app(\App\Services\DealActivityEventService::class)->recordParticipantsUpdated(
                $deal,
                [],
                $participantIds,
                [],
                $deal->dealParticipants->pluck('name', 'id')->toArray()
            );
            app(\App\Services\DealNotificationService::class)->notifyParticipantsChanged($deal, [], $participantIds);
        }

        if (! is_null($request->product_id) && $request->product_id !== '') {

            $products = is_array($request->product_id)
                ? $request->product_id
                : [$request->product_id];

            foreach ($products as $product) {
                $leadProduct = new LeadProduct;
                $leadProduct->deal_id = $deal->id;
                $leadProduct->product_id = $product;
                $leadProduct->save();
            }

            // Record CRM events for product linking
            $dealActivityEventService = app(\App\Services\DealActivityEventService::class);
            $linkedProducts = Product::with('property')->whereIn('id', $products)->get();

            foreach ($linkedProducts as $productModel) {
                $dealActivityEventService->recordProductLinked($deal, $productModel, $productModel->property);

                if ($productModel->property) {
                    app(\App\Services\DealNotificationService::class)->notifyPropertyLinked(
                        $deal,
                        trim((string) ($productModel->property->title ?? $productModel->property->reference_code ?? $productModel->name ?? '')) ?: 'Property',
                        (int) $productModel->property->id,
                    );
                }
            }
        }

        // Auto-apply offers based on product properties
        app(DealOfferService::class)->applyOffersToDeal($deal);

        // To add custom fields data
        if ($request->custom_fields_data) {
            $deal->updateCustomFieldData($request->custom_fields_data);
        }

        $fieldCatalog = app(PackageRoutingFieldCatalog::class);
        $routingFieldKeys = $fieldCatalog->routingFieldKeysFromPayload(
            array_merge(
                $request->only(['category_id', 'product_id']),
                is_array($request->custom_fields_data) ? $request->custom_fields_data : [],
            ),
            $deal->company_id,
        );

        if ($routingFieldKeys !== []) {
            $packageRouter->attemptRoutingFromDealState(
                $deal->fresh(['products', 'packages', 'company']),
                $routingFieldKeys,
                $request->has('package_id') && $request->package_id,
            );
        }

        // Last, so what the agent typed in the form wins and the routed pipeline's rule applies.
        app(QualificationDealFieldWriter::class)->applyOnDealCreated($deal, (bool) $request->package_id);

        $deal = $deal->fresh(['products', 'packages', 'company', 'leadStage']);

        // TODO: THis should be uncommented after testing, and Eisntein sync to resolve issues
        // $this->triggerDealCreationAutomation($request);

        // Log search
        $this->logSearchEntry($deal->id, $deal->name, 'deals.show', 'deal');

        $redirectUrl = urldecode($request->redirect_url);

        if ($request->add_more === 'true') {
            Log::info('Deal saved with add_more=true, deal ID: '.$deal->id);
            // Return fresh form HTML for add more functionality
            $html = $this->create();

            // return Reply::successWithData(__('messages.recordSaved'), ['html' => $html, 'add_more' => true]);
            return back()->with([
                'status' => 'success',
                'message' => __('messages.dealSaved'),
            ]);
        }

        if ($redirectUrl == '') {
            $redirectUrl = route('deals.index');
        }

        return Reply::successWithData(__('messages.dealSaved'), ['redirectUrl' => $redirectUrl, 'deal' => $deal]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $this->deal = Deal::with([
            'currency',
            'leadAgent',
            'leadAgent.user',
            'products',
            'packages',
            'leadStage',
            'dealWatchers' => function ($query) {
                $query->withoutGlobalScope(ActiveScope::class)
                    ->select('users.id', 'users.name', 'users.image', 'users.email', 'users.status')
                    ->with('employeeDetail.designation:id,name')
                    ->orderBy('users.name');
            },
        ])->findOrFail($id)->withCustomFields();

        $this->productIds = $this->deal->products->pluck('id')->toArray();

        $this->employees = User::allEmployees(null, false);

        // edit_deals is a write gate: agent/participant only. Watchers stay view-only,
        // see Deal::hasTeamMemberAccess().
        $dealRules = [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->hasTeamMemberAccess($user->id),
        ];

        $access = PermissionService::checkAccess(user(), 'edit_deals', $this->deal, $dealRules);

        if (! $access['canAccess']) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $this->tab = (! is_null(request('tab'))) ? request('tab') : null;
        // Filter out active employees
        $activeEmployees = $this->employees->filter(function ($employee) {
            return $employee->status !== 'deactive';
        });

        // Get the selected employees who are deal watchers
        $selectedEmployees = $this->deal->dealWatchers->pluck('id')->toArray();

        // Include any deactivated employees who are watchers
        $deactivatedWatchers = $this->deal->dealWatchers->where('status', 'deactive');
        if ($deactivatedWatchers->isNotEmpty()) {
            $this->employees = $activeEmployees->merge($deactivatedWatchers);
        } else {
            $this->employees = $activeEmployees;
        }

        $this->leadAgents = LeadAgent::with('user')->whereHas('user', function ($q) {
            $q->where('status', 'active');
        })->get();

        $getCustomFieldGroupsWithFields = $this->deal->getCustomFieldGroupsWithFields();

        if ($getCustomFieldGroupsWithFields) {
            $this->fields = $getCustomFieldGroupsWithFields->fields;
        }

        $this->categories = LeadCategory::query();

        if ($this->viewLeadCategoryPermission == 'added') {
            $this->categories->where('added_by', user()->id);
        } elseif ($this->viewLeadCategoryPermission == 'both') {
            $this->categories->where(function ($query) {
                $query->where('added_by', user()->id);
            });
        }

        $this->categories = $this->categories->get();
        $this->leadContacts = Lead::all();
        $this->products = Product::all();
        $this->leadPipelines = LeadPipeline::visibleInSystem()->get();

        $this->stages = PipelineStage::all();

        $this->pageTitle = __('modules.deal.updateDeal');
        $this->salutations = Salutation::cases();

        $this->customFieldCategories = $this->getDealCustomFieldCategories();

        $this->view = 'leads.ajax.edit';

        if (request()->ajax()) {
            return $this->returnAjax($this->view);
        }

        return view('leads.create', $this->data);
    }

    /**
     * Replaces a deal's linked products and reports what actually changed.
     *
     * The read, the sync and the diff all happen inside one transaction, under
     * an exclusive lock on the deal row, so a concurrent writer can neither
     * interleave between the read and the sync nor leave the caller describing
     * a change that did not survive. The returned sets are the *committed*
     * before/after difference, which is what the activity events and property
     * link/unlink notifications are driven from — diffs computed earlier in the
     * request (the commission guard's) are a pre-flight check and can be stale
     * by the time the write lands.
     *
     * @param  array  $requestedProductIds  The full product list the deal should end up with.
     * @return array{0: array, 1: array} [$linkedProductIds, $unlinkedProductIds]
     */
    private function syncDealProducts(Deal $deal, array $requestedProductIds): array
    {
        return DB::transaction(function () use ($deal, $requestedProductIds) {
            // Serializes against any other writer taking this same row lock.
            Deal::whereKey($deal->id)->lockForUpdate()->first();

            $committedOldIds = $deal->products()->pluck('products.id')->toArray();
            $deal->products()->sync($requestedProductIds);

            return [
                array_values(array_diff($requestedProductIds, $committedOldIds)),
                array_values(array_diff($committedOldIds, $requestedProductIds)),
            ];
        });
    }

    /**
     * Point the deal at another lead (not saved here). The viewer must be able to see the
     * new lead; keeping the current one is always fine, even when they cannot see it.
     */
    private function linkDealToLead(Deal $deal, int $leadId): void
    {
        if ($leadId === (int) $deal->lead_id) {
            return;
        }

        $lead = Lead::find($leadId);
        $canView = $lead && PermissionService::checkAccess(user(), 'view_lead', $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ])['canAccess'];

        if (! $canView) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'lead_contact' => [__('messages.dealLeadNotAccessible')],
            ]);
        }

        $deal->lead_id = $lead->id;
    }

    /**
     * @param  int  $id
     * @return array|void
     *
     * @throws RelatedResourceNotFoundException
     */
    public function update(UpdateRequest $request, $id)
    {
        $deal = Deal::with('leadAgent', 'leadAgent.user')->findOrFail($id);

        if ($deal->isLocked()) {
            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.dealLocked'));
            }

            return Reply::error(__('messages.dealLocked'));
        }

        // edit_deals is a write gate: agent/participant only. Watchers stay view-only,
        // see Deal::hasTeamMemberAccess().
        $dealRules = [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->hasTeamMemberAccess($user->id),
        ];

        $access = PermissionService::checkAccess(user(), 'edit_deals', $deal, $dealRules);

        if (! $access['canAccess']) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        // Before anything is written: a refused lead must not leave an agent picked for it behind.
        if ($request->filled('lead_contact')) {
            $this->linkDealToLead($deal, (int) $request->lead_contact);
        }

        if (! is_null($request->agent_id)) {
            // $leadAgent = LeadAgent::where('user_id', $request->agent_id)->where('lead_category_id', $request->category_id)->first();
            // ensures that the check is done direclty on the LeadAgent model
            $leadAgent = LeadAgent::find($request->agent_id);
            $deal->agent_id = $leadAgent ? $leadAgent->id : null;
        } else {
            // ensures that the agent_id is set to null if no agent is provided
            $deal->agent_id = $request->agent_id;
        }

        $deal->name = $request->name;
        $deal->next_follow_up = $request->next_follow_up;
        $deal->lead_pipeline_id = $request->pipeline;
        $deal->pipeline_stage_id = $request->stage_id;
        $deal->close_date = $request->close_date ? $this->safeCompanyToYmd($request->close_date) : null;
        $manualValue = $request->manual_value ?? $request->value;
        if ($manualValue !== null && $manualValue !== '') {
            $deal->manual_value = (float) $manualValue;
            $deal->value = (float) $manualValue;
        }
        $deal->value_source = app(DealValueResolver::class)->normalizeSource($request->value_source ?? $deal->value_source);
        $deal->currency_id = $this->company->currency_id;
        $deal->category_id = $request->category_id;
        // TODO: Einstein sync issue - comment these two lines for now
        // $deal->strategy_accepted = $request->has('strategy_accepted') ? 1 : 0;
        // $deal->downpayment_confirmed = $request->has('downpayment_confirmed') ? 1 : 0;

        // Debug logging
        Log::info('Deal update - strategy_accepted: '.($deal->strategy_accepted ? 'true' : 'false'));
        Log::info('Deal update - downpayment_confirmed: '.($deal->downpayment_confirmed ? 'true' : 'false'));

        $customFieldsUpdated = false;
        // To add custom fields data
        if ($request->custom_fields_data) {
            $deal->updateCustomFieldData($request->custom_fields_data);
            $customFieldsUpdated = true;
        }

        if ($request->exists('reminders')) {
            $deal->reminders = $request->input('reminders');
        }
        if ($request->exists('remind_at')) {
            $deal->remind_at = $request->filled('remind_at') ? $request->remind_at : null;
        }

        // A commission was already calculated against this deal's value — a
        // narrower block than isLocked() above: everything else (stage,
        // agent, notes) stays editable, only an actual value change is
        // refused. Checked against isDirty()/id-set diffs, not raw request
        // presence: this is a full-form resubmit, so manual_value/package_id/
        // product_id are present on every save whether or not the user
        // actually touched them.
        //
        // Computed once, up front, before any of the three writes below
        // (scalar save, package sync, product sync) — this method runs
        // without a wrapping transaction, so checking each write's own guard
        // right before it risks leaving an earlier write committed while a
        // later one is refused. Package/product diffs are still reused
        // below, where they already were, rather than recomputed.
        $packageRouter = app(PackagePipelineRouterService::class);
        $currentPackageIds = $deal->packages()->pluck('packages.id')->toArray();
        $newPackageIds = $request->has('package_id')
            ? $packageRouter->normalizePackageIds($request->package_id)
            : $currentPackageIds;
        $addedPackageIds = array_diff($newPackageIds, $currentPackageIds);
        $removedPackageIds = array_diff($currentPackageIds, $newPackageIds);

        $oldProductIds = $deal->products()->pluck('products.id')->toArray();
        // Normalize product_id once, here, and reuse it for both diffs and for
        // the sync() further down. A single-select posts a scalar ("7" rather
        // than ["7"]), so wrap it — the same shape normalizePackageIds() gives
        // packages, and what the create path at the top of this controller
        // already does. Collapsing a scalar to [] instead would both reach
        // array_diff() as a scalar (a TypeError) and, once guarded, silently
        // read as "unlink every product" for a request that asked to link one.
        // Present-but-empty (null / "") still legitimately means "clear all";
        // absent still means "unchanged", so the commission guard and the
        // write below can't disagree.
        $rawProductIds = $request->product_id;
        $requestedProductIds = match (true) {
            is_array($rawProductIds) => $rawProductIds,
            $rawProductIds === null, $rawProductIds === '' => [],
            default => [$rawProductIds],
        };
        $comparableProductIds = $request->has('product_id') ? $requestedProductIds : $oldProductIds;
        $newProductIds = array_diff($comparableProductIds, $oldProductIds);
        $removedProductIds = array_diff($oldProductIds, $comparableProductIds);

        if ($deal->isCommissionLocked() && (
            $deal->isDirty(['manual_value', 'value', 'value_source', 'agent_id'])
            || ($request->has('package_id') && (! empty($addedPackageIds) || ! empty($removedPackageIds)))
            || ($request->has('product_id') && (! empty($newProductIds) || ! empty($removedProductIds)))
        )) {
            $lockMessage = $deal->isDirty('agent_id') && ! $deal->isDirty(['manual_value', 'value', 'value_source'])
                && ! ($request->has('package_id') && (! empty($addedPackageIds) || ! empty($removedPackageIds)))
                && ! ($request->has('product_id') && (! empty($newProductIds) || ! empty($removedProductIds)))
                ? __('messages.dealAgentLockedByCommission')
                : __('messages.dealValueLockedByCommission');

            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('error', $lockMessage);
            }

            return Reply::error($lockMessage);
        }

        // This legacy full-form path has no confirm step of its own, so an
        // unpaid payment request is only invalidated when the flag is posted;
        // otherwise the warning comes back as the error.
        $paymentBlock = app(DealPaymentValueGuard::class)->check(
            $deal,
            $deal->isDirty(['manual_value', 'value', 'value_source'])
                || ($request->has('package_id') && (! empty($addedPackageIds) || ! empty($removedPackageIds)))
                || ($request->has('product_id') && (! empty($newProductIds) || ! empty($removedProductIds))),
            $request->boolean(DealPaymentValueGuard::CONFIRM_FLAG),
            user()
        );
        if ($paymentBlock !== null) {
            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('error', $paymentBlock['message']);
            }

            return Reply::error($paymentBlock['message']);
        }

        $deal->save();

        app(\App\Services\Reminders\DealReminderSync::class)->syncFromDeal($deal->fresh(['leadAgent']));

        // Handle packages — only touch when the field is actually present in the
        // request, so partial updates (e.g. pipeline stage changes) don't wipe
        // packages the caller never intended to change.
        if ($request->has('package_id')) {
            $oldPackageNames = Package::whereIn('id', $currentPackageIds)->pluck('name', 'id')->toArray();

            $packageRouter->syncDealPackages($deal, $newPackageIds);

            $newPackageNames = Package::whereIn('id', $newPackageIds)->pluck('name', 'id')->toArray();
            $notificationService = app(\App\Services\DealNotificationService::class);

            if (! empty($addedPackageIds)) {
                $addedNames = array_values(array_filter(array_map(
                    fn ($id) => $newPackageNames[$id] ?? null,
                    $addedPackageIds,
                )));
                if (! empty($addedNames)) {
                    $notificationService->notifyPackageAssigned($deal, $addedNames);
                }
            }

            if (! empty($removedPackageIds)) {
                $removedNames = array_values(array_filter(array_map(
                    fn ($id) => $oldPackageNames[$id] ?? null,
                    $removedPackageIds,
                )));
                if (! empty($removedNames)) {
                    $notificationService->notifyPackageRemoved($deal, $removedNames);
                }
            }

            $sortedNew = $newPackageIds;
            $sortedCurrent = $currentPackageIds;
            sort($sortedNew);
            sort($sortedCurrent);

            if ($sortedNew !== $sortedCurrent) {
                app(\App\Services\DealActivityEventService::class)->recordPackagesUpdated(
                    $deal,
                    $currentPackageIds,
                    $newPackageIds,
                    $oldPackageNames,
                    $newPackageNames
                );
            }
        }

        // Handle deal watchers
        if ($request->deal_watcher && is_array($request->deal_watcher)) {
            $oldWatcherIds = $deal->dealWatchers()->pluck('users.id')->toArray();
            $deal->dealWatchers()->sync($request->deal_watcher);
            app(\App\Services\DealNotificationService::class)->notifyWatchersChanged($deal, $oldWatcherIds, $request->deal_watcher);
        }

        // Handle deal participants
        if ($request->deal_participant && is_array($request->deal_participant)) {
            $oldParticipantIds = $deal->dealParticipants()->pluck('users.id')->toArray();
            $deal->dealParticipants()->sync($request->deal_participant);
            app(\App\Services\DealNotificationService::class)->notifyParticipantsChanged($deal, $oldParticipantIds, $request->deal_participant);
        }

        // Commission-lock guard for product changes already ran above, before
        // any of this method's writes.

        // Same as packages above: only sync products when the field is present.
        // $requestedProductIds was normalized up front (see the commission
        // guard) so the guard and this write agree on the same value. A request
        // that omits product_id sends no sync at all, rather than reading as
        // "every existing product was removed" and firing notifyPropertyUnlinked
        // for all of them.
        //
        // The read-diff-sync cycle runs under an exclusive lock on the deal row,
        // inside one transaction. The up-front diffs above are a pre-flight
        // check computed before any write; by the time we get here another
        // request may have changed the deal's products, so they are not safe to
        // report as what actually happened. Re-reading inside the lock gives the
        // committed before/after sets — the events and notifications below are
        // driven by those, so two concurrent updates can't each announce having
        // linked a product when only one of them survived the race.
        $linkedProductIds = [];
        $unlinkedProductIds = [];

        if ($request->has('product_id')) {
            [$linkedProductIds, $unlinkedProductIds] = $this->syncDealProducts($deal, $requestedProductIds);
        }

        if (! empty($linkedProductIds) || ! empty($unlinkedProductIds)) {
            $dealActivityEventService = app(\App\Services\DealActivityEventService::class);
            $notificationService = app(\App\Services\DealNotificationService::class);
            $changedProducts = Product::with('property')
                ->whereIn('id', array_merge($linkedProductIds, $unlinkedProductIds))
                ->get()
                ->keyBy('id');

            foreach ($linkedProductIds as $productId) {
                $productModel = $changedProducts->get($productId);
                if (! $productModel) {
                    continue;
                }

                $dealActivityEventService->recordProductLinked($deal, $productModel, $productModel->property);

                if ($productModel->property) {
                    $notificationService->notifyPropertyLinked(
                        $deal,
                        trim((string) ($productModel->property->title ?? $productModel->property->reference_code ?? $productModel->name ?? '')) ?: 'Property',
                        (int) $productModel->property->id,
                    );
                }
            }

            foreach ($unlinkedProductIds as $productId) {
                $productModel = $changedProducts->get($productId);
                if ($productModel?->property) {
                    $notificationService->notifyPropertyUnlinked(
                        $deal,
                        trim((string) ($productModel->property->title ?? $productModel->property->reference_code ?? $productModel->name ?? '')) ?: 'Property',
                        (int) $productModel->property->id,
                    );
                }
            }
        }

        // Auto-apply offers based on product properties. Skip when commission
        // is already calculated — apply rebuilds applications from scratch.
        if (! $deal->isCommissionLocked()) {
            app(DealOfferService::class)->applyOffersToDeal($deal);
        }

        // Recompute the canonical value now that products/packages may have changed —
        // unlike patch(), update() previously only ever set $deal->value from an explicit
        // manual_value/value in the request, so calculated-source deals could sit stale
        // (e.g. at the 0 they're created with) after a plain PUT.
        app(DealValueResolver::class)->resolveAndPersist($deal->fresh());

        if (! $deal->wasChanged() && $customFieldsUpdated) {
            app(\App\Services\DealAutomationService::class)->process($deal, 'deal_updated');
        }

        $fieldCatalog = app(PackageRoutingFieldCatalog::class);
        $routingFieldKeys = $fieldCatalog->routingFieldKeysFromPayload(
            array_merge(
                $request->only(['category_id', 'product_id']),
                is_array($request->custom_fields_data) ? $request->custom_fields_data : [],
            ),
            $deal->company_id,
        );

        if ($routingFieldKeys !== []) {
            app(PackagePipelineRouterService::class)->attemptRoutingFromDealState(
                $deal->fresh(['products', 'packages', 'company']),
                $routingFieldKeys,
                $request->has('package_id') && $request->package_id,
            );
        }

        $redirectTo = (! is_null(request('tab')) && request('tab') == 'overview') ? route('deals.show', [$deal->id]) : route('deals.index');

        // TODO: THis should be uncommented after testing, and Eisntein sync to resolve issues
        // $this->triggerDealUpdateAutomation($request, $deal);

        return Reply::successWithData(__('messages.dealUpdateSuccess'), ['redirectUrl' => $redirectTo]);
    }

    /**
     * Refresh a single deal with the full relation set + value breakdown, for
     * client-side state patching after a legacy modal (e.g. property attach/detach)
     * mutates the deal via its own endpoint without echoing the deal back.
     */
    public function refresh($id)
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->loadFullDeal($id),
        ]);
    }

    /**
     * Manually set or clear a deal's outcome (won / lost).
     *
     * Admin-only, and deliberately does NOT refuse locked deals the way patch()
     * does — correcting a wrongly-won deal is the entire point, and winning is
     * what locks it in the first place.
     *
     * Marking won queues commission distribution; un-marking won reverses the
     * pending commissions and the agent metrics. See DealOutcomeService.
     */
    public function updateOutcome(\Illuminate\Http\Request $request, $id, DealOutcomeService $outcomes)
    {
        abort_403(! in_array('admin', user_roles()));

        $validated = $request->validate([
            'outcome_status' => ['present', 'nullable', Rule::in(OutcomeStatus::toArray())],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $deal = Deal::findOrFail($id);

        $result = $outcomes->apply(
            $deal,
            $validated['outcome_status'] ? OutcomeStatus::from($validated['outcome_status']) : null,
            $validated['reason'] ?: 'Outcome changed manually by '.user()->name,
        );

        return response()->json([
            'success' => true,
            'message' => __('messages.dealUpdateSuccess'),
            'outcome' => $result,
            'data' => $this->loadFullDeal($deal->id),
        ]);
    }

    /**
     * Read-only preview of what leaving 'won' would actually do to this deal's
     * commissions — shown in the outcome-change confirmation dialog so "reverts
     * pending commissions" isn't just boilerplate copy. Only meaningful when the
     * deal is currently won; querying MlmCommission directly (not calling
     * DealOutcomeService::apply()) keeps this side-effect-free.
     */
    public function previewOutcomeChange($id)
    {
        abort_403(! in_array('admin', user_roles()));

        $deal = Deal::findOrFail($id);

        if ($deal->outcome_status !== OutcomeStatus::Won) {
            return response()->json([
                'success' => true,
                'data' => [
                    'currently_won' => false,
                ],
            ]);
        }

        $pendingLegs = MlmCommission::where('deal_id', $deal->id)
            ->where('status', MlmCommissionStatus::Pending->value)
            ->with('agent.user:id,name')
            ->get(['id', 'agent_id', 'type', 'amount']);

        $paidLegs = MlmCommission::where('deal_id', $deal->id)
            ->where('status', MlmCommissionStatus::Paid->value)
            ->get(['id', 'amount']);

        return response()->json([
            'success' => true,
            'data' => [
                'currently_won' => true,
                'commission_locked' => (bool) $deal->commission_locked,
                'pending_commissions' => [
                    'count' => $pendingLegs->count(),
                    'total_amount' => (float) $pendingLegs->sum('amount'),
                    'legs' => $pendingLegs->map(fn (MlmCommission $leg) => [
                        'agent_name' => $leg->agent?->user?->name ?? 'Unknown agent',
                        'type' => $leg->type->value,
                        'amount' => (float) $leg->amount,
                    ])->values(),
                ],
                'paid_commissions' => [
                    'count' => $paidLegs->count(),
                    'total_amount' => (float) $paidLegs->sum('amount'),
                ],
            ],
        ]);
    }

    private function loadFullDeal($id): Deal
    {
        $deal = Deal::with([
            'currency',
            'contact',
            'hibarrFields',
            'leadAgent.user',
            'addedBy',
            'leadSource',
            'category',
            'leadStage',
            'pipeline.stages',
            'packages',
            'products.property',
            'dealWatchers',
            'dealParticipants',
            // Required for redesign workspace: setDeal(response.data) replaces
            // local deal state; omitting this relation clears the itinerary tab.
            'leadFlightItineraries',
        ])->findOrFail($id);
        $deal->withCustomFields();
        $deal->setAttribute('value_breakdown', app(\App\Services\MlmCommissionService::class)->attachCommissionSummary(
            app(DealValueResolver::class)->getBreakdown($deal),
            $deal,
            user()
        ));

        return $deal;
    }

    /**
     * Set this deal's own referral terms: a percentage of the deal value, an
     * agreed amount, or "not paid". With no type the override is cleared and the
     * referrer's package or partner terms apply.
     *
     * Frozen once commission has been calculated, and never more than the
     * commission the deal can carry.
     */
    public function updateReferralCommission(Request $request, $id)
    {
        abort_if(! FeatureFlags::enabled('crm.partner-referral-commission'), 404);

        $deal = Deal::findOrFail($id);

        if ($deal->isLocked()) {
            return response()->json([
                'success' => false,
                'message' => __('messages.dealLocked'),
            ], 403);
        }

        $hasTeamAccess = $deal->hasTeamMemberAccess(user()->id);
        $editPermission = user()->permission('edit_deals');

        abort_403(! (
            $editPermission == 'all'
            || ($editPermission == 'added' && $deal->added_by == user()->id)
            || ($editPermission == 'owned' && $hasTeamAccess)
            || ($editPermission == 'both' && ($deal->added_by == user()->id || $hasTeamAccess))
        ));

        $type = $request->input('referral_commission_type');
        $valueRules = in_array($type, ['percentage', 'fixed'], true)
            ? ['required', 'numeric', 'min:0', 'decimal:0,2', $type === 'percentage' ? 'max:100' : 'max:9999999999999.99']
            : ['nullable'];

        $validated = $request->validate([
            'referral_commission_type' => ['nullable', \Illuminate\Validation\Rule::enum(\App\Enums\PackageCommissionType::class)],
            'referral_commission_value' => $valueRules,
        ]);

        // Null type clears the override and the deal goes back to the referrer's
        // package or partner terms. "None" has no value to keep.
        $terms = CommissionTerms::make(
            $validated['referral_commission_type'] ?? null,
            $validated['referral_commission_value'] ?? null,
        );

        $result = app(UpdateDealReferralTerms::class)->handle($deal->id, $terms);

        if ($result['outcome'] === UpdateDealReferralTerms::EXCEEDS) {
            return response()->json([
                'success' => false,
                'message' => __('messages.dealReferralAmountTooHigh', [
                    'max' => number_format((float) $result['max'], 2),
                ]),
            ], 422);
        }

        if ($result['outcome'] === UpdateDealReferralTerms::DEAL_LOCKED) {
            return response()->json([
                'success' => false,
                'message' => __('messages.dealLocked'),
            ], 403);
        }

        if ($result['outcome'] === UpdateDealReferralTerms::COMMISSION_LOCKED) {
            return response()->json([
                'success' => false,
                'message' => __('messages.dealReferralLockedByCommission'),
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->loadFullDeal($deal->id),
        ]);
    }

    /**
     * Patch (partial update) a deal record.
     * Allows updating any subset of deal fields.
     */
    public function patch(PatchRequest $request, $id)
    {
        $deal = Deal::with('contact')->findOrFail($id);

        if ($deal->isLocked()) {
            return response()->json([
                'success' => false,
                'message' => __('messages.dealLocked'),
            ], 403);
        }

        // Check permissions. 'owned' includes deal participants (full write access,
        // same as the agent) but never watchers — see Deal::hasTeamMemberAccess().
        $hasTeamAccess = $deal->hasTeamMemberAccess(user()->id);
        $editPermission = user()->permission('edit_deals');

        abort_403(! (
            $editPermission == 'all'
            || ($editPermission == 'added' && $deal->added_by == user()->id)
            || ($editPermission == 'owned' && $hasTeamAccess)
            || ($editPermission == 'both' && ($deal->added_by == user()->id || $hasTeamAccess))
        ));

        // Get validated data
        $validatedData = $request->validated();

        // A commission was already calculated against this deal's value — a
        // narrower block than isLocked() above: stage and notes stay editable,
        // but value-feeding fields and the agent (payout already ran against
        // them) are refused.
        if ($deal->isCommissionLocked() && Deal::touchesValueFields($validatedData)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.dealValueLockedByCommission'),
            ], 403);
        }

        if (
            Deal::touchesAgentField($validatedData)
            && $deal->agentWouldChange($validatedData['agent_id'] ?? null)
            && ! \App\Services\Visibility\ReassignmentGuard::dealAgentChangeAllowed($deal, $validatedData['agent_id'] ?? null)
        ) {
            return response()->json([
                'success' => false,
                'message' => __('messages.unAuthorisedUser'),
            ], 403);
        }

        if (
            $deal->isCommissionLocked()
            && Deal::touchesAgentField($validatedData)
            && $deal->agentWouldChange($validatedData['agent_id'] ?? null)
        ) {
            return response()->json([
                'success' => false,
                'message' => __('messages.dealAgentLockedByCommission'),
            ], 403);
        }

        // A payment request the client hasn't paid yet is invalidated (after
        // an explicit confirm); one already being paid freezes the value.
        $paymentBlock = app(DealPaymentValueGuard::class)->check(
            $deal,
            Deal::touchesValueFields($validatedData),
            $request->boolean(DealPaymentValueGuard::CONFIRM_FLAG),
            user()
        );
        if ($paymentBlock !== null) {
            return response()->json([
                'success' => false,
                'code' => $paymentBlock['code'],
                'message' => $paymentBlock['message'],
            ], $paymentBlock['status']);
        }

        // Start database transaction
        DB::beginTransaction();

        try {
            $customFieldsUpdated = false;
            // 4. Handle Custom Fields
            if (array_key_exists('custom_fields', $validatedData) || $request->hasFile('custom_fields')) {
                // Get regular custom field values
                $customFieldsData = $validatedData['custom_fields'] ?? [];

                // Merge file uploads into custom fields data
                // Files uploaded as custom_fields[field_X] or custom_fields[field_X][0], [1], etc. for multiple
                if ($request->hasFile('custom_fields')) {
                    $customFieldFiles = $request->file('custom_fields');
                    if (is_array($customFieldFiles)) {
                        foreach ($customFieldFiles as $fieldKey => $fileOrFiles) {
                            if ($fileOrFiles instanceof \Illuminate\Http\UploadedFile) {
                                // Single file
                                $customFieldsData[$fieldKey] = $fileOrFiles;
                            } elseif (is_array($fileOrFiles)) {
                                // Multiple files - array of UploadedFile objects
                                $uploadedFiles = [];
                                foreach ($fileOrFiles as $file) {
                                    if ($file instanceof \Illuminate\Http\UploadedFile) {
                                        $uploadedFiles[] = $file;
                                    }
                                }
                                if (! empty($uploadedFiles)) {
                                    $customFieldsData[$fieldKey] = $uploadedFiles;
                                }
                            }
                        }
                    }
                }

                if (! empty($customFieldsData)) {
                    $deal->updateCustomFieldData($customFieldsData);
                    $customFieldsUpdated = true;
                }
            }

            // 1. Update Deal Fields
            $dealFields = [
                'deal_name' => 'name',
                'value' => 'manual_value',
                'manual_value' => 'manual_value',
                'value_source' => 'value_source',
                'currency_id' => 'currency_id',
                'exchange_rate' => 'exchange_rate',
                'discount_type' => 'discount_type',
                'discount_value' => 'discount_value',
                'deduction_amount' => 'deduction_amount',
                'deduction_note' => 'deduction_note',
                'pipeline_stage_id' => 'pipeline_stage_id',
                'lead_pipeline_id' => 'lead_pipeline_id',
                'close_date' => 'close_date',
                'remind_at' => 'remind_at',
                'reminders' => 'reminders',
                'probability' => 'probability',
                'note' => 'note',
                'agent_id' => 'agent_id', // can be null
                'lead_id' => 'lead_id',
                'category_id' => 'category_id',
                'source_id' => 'source_id',
                'status' => 'status',
                'priority' => 'priority',
            ];

            $dealUpdates = [];
            foreach ($dealFields as $requestKey => $dbColumn) {
                if (array_key_exists($requestKey, $validatedData)) {
                    $dealUpdates[$dbColumn] = $validatedData[$requestKey];
                }
            }

            if (array_key_exists('value_source', $dealUpdates)) {
                $dealUpdates['value_source'] = app(DealValueResolver::class)->normalizeSource($dealUpdates['value_source']);
            }

            // Handle dates
            if (isset($dealUpdates['close_date'])) {
                $dealUpdates['close_date'] = Carbon::parse($dealUpdates['close_date'])->format('Y-m-d');
            }

            // Handle next_follow_up
            if ($request->has('next_follow_up_date') || $request->has('next_follow_up_time')) {
                $date = $request->next_follow_up_date ?? ($deal->next_follow_up ? Carbon::parse($deal->next_follow_up)->format('Y-m-d') : now()->format('Y-m-d'));
                $time = $request->next_follow_up_time ?? ($deal->next_follow_up ? Carbon::parse($deal->next_follow_up)->format('H:i') : '00:00');
                $dealUpdates['next_follow_up'] = Carbon::parse("$date $time")->format('Y-m-d H:i:s');
            }

            if (! empty($dealUpdates)) {
                $deal->update($dealUpdates);
                if (! $deal->wasChanged() && $customFieldsUpdated) {
                    app(\App\Services\DealAutomationService::class)->process($deal, 'deal_updated');
                }
                if (array_key_exists('remind_at', $dealUpdates) || array_key_exists('reminders', $dealUpdates)) {
                    app(\App\Services\Reminders\DealReminderSync::class)->syncFromDeal($deal->fresh(['leadAgent']));
                }
            } elseif ($customFieldsUpdated) {
                app(\App\Services\DealAutomationService::class)->process($deal, 'deal_updated');
            }

            // 2. Update Lead (Contact) Fields
            if ($deal->lead_id) {
                $lead = $deal->contact;
                if ($lead) {
                    $leadFields = [
                        'client_name' => 'client_name',
                        'client_email' => 'client_email',
                        'mobile' => 'mobile',
                        'company_name' => 'company_name',
                        'website' => 'website',
                        'address' => 'address',
                        'city' => 'city',
                        'state' => 'state',
                        'postal_code' => 'postal_code',
                    ];

                    $leadUpdates = [];
                    foreach ($leadFields as $requestKey => $dbColumn) {
                        if (array_key_exists($requestKey, $validatedData)) {
                            $leadUpdates[$dbColumn] = $validatedData[$requestKey];
                        }
                    }

                    // Handle Country ID -> Name conversion
                    if (array_key_exists('country_id', $validatedData)) {
                        $country = DB::table('countries')->where('id', $validatedData['country_id'])->first();
                        if ($country) {
                            $leadUpdates['country'] = $country->name;
                        }
                    }

                    if (! empty($leadUpdates)) {
                        $lead->update($leadUpdates);
                    }
                }
            }

            // 3. Handle Products
            $productsUpdated = false;
            if (array_key_exists('products', $validatedData) && is_array($validatedData['products'])) {
                $deal->products()->sync($validatedData['products']);
                $productsUpdated = true;
                if (! $deal->isCommissionLocked()) {
                    app(DealOfferService::class)->applyOffersToDeal($deal);
                }
            }

            // Any value-affecting key means calculated_value (and therefore
            // deals.value) has to be recomputed — discounts and deductions
            // feed it exactly as directly as the raw amount does.
            if (! $productsUpdated && Deal::touchesValueFields($validatedData)) {
                app(DealValueResolver::class)->resolveAndPersist($deal->fresh());
            }

            // Handle tags if provided
            if (array_key_exists('tags', $validatedData)) {
                // This assumes you have a tags relationship and tagging system
                // You might need to implement this based on your tagging system
                // $deal->syncTags($validatedData['tags']);
            }

            // Log the update in deal history
            $this->logDealHistory($deal, 'Deal updated via quick fix', $dealUpdates);

            DB::commit();

            // Return JSON response for AJAX requests (like QuickFixModal)
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => __('messages.dealUpdateSuccess'),
                    'data' => $this->loadFullDeal($deal->id),
                ]);
            }

            return back()->with([
                'status' => 'success',
                'message' => __('messages.dealUpdateSuccess'),
            ]);

        } catch (\Exception $e) {
            DB::rollback();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'An error occurred while updating the deal.',
                    'error' => $e->getMessage(),
                ], 500);
            }

            return back()->with([
                'status' => 'error',
                'message' => __('messages.errorOccurred'),
            ]);
        }
    }

    /**
     * Log deal history for tracking changes
     */
    private function logDealHistory($deal, $action, $changes = [])
    {
        try {
            DealHistory::create([
                'deal_id' => $deal->id,
                'user_id' => user()->id,
                'action' => $action,
                'details' => json_encode([
                    'changed_fields' => array_keys($changes),
                    'timestamp' => now(),
                    'user_name' => user()->name,
                ]),
            ]);
        } catch (\Exception $e) {
            // Log the error but don't fail the main operation
            Log::warning('Failed to log deal history: '.$e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $deal = Deal::with('leadAgent', 'leadAgent.user')->findOrFail($id);
        // delete_deals is a write gate: agent/participant only. Watchers stay view-only,
        // see Deal::hasTeamMemberAccess().
        $dealRules = [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->hasTeamMemberAccess($user->id),
        ];

        $access = PermissionService::checkAccess(user(), 'delete_deals', $deal, $dealRules);

        if (! $access['canAccess']) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        if ($deal->isLocked()) {
            if (request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.dealLocked'));
            }

            return Reply::error(__('messages.dealLocked'));
        }

        $model = new ReflectionClass('App\Models\Deal');

        DB::table('custom_fields_data')
            ->where('model', $model->getName())
            ->where('model_id', $id)
            ->delete();

        Deal::destroy($id);

        return Reply::success(__('messages.deleteSuccess'));
        // return to_route('deals.index')->with([
        //     'status' => 'success',
        //     'message' => __('messages.deleteSuccess')
        // ]);
    }

    /**
     * @return array
     */
    public function changeStatus(CommonRequest $request)
    {
        $deal = Deal::findOrFail($request->leadID);

        if ($deal->isLocked()) {
            return Reply::error(__('messages.dealLocked'));
        }

        $this->editPermission = user()->permission('edit_deals');
        $this->changeLeadStatusPermission = user()->permission('change_deal_stages');

        abort_403(! (($this->editPermission == 'all' || ($this->editPermission == 'added' && $deal->added_by == user()->id)) || $this->changeLeadStatusPermission == 'all'));

        $deal->status_id = $request->statusID;
        $deal->save();

        $this->triggerDealUpdateAutomation($request, $deal);

        return Reply::success(__('messages.recordSaved'));
    }

    /**
     * Change the assigned agent for a single deal
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function changeAgent(Request $request)
    {
        $request->validate([
            'deal_id' => 'required|exists:deals,id',
            'agent_id' => 'nullable|exists:lead_agents,id',
        ]);

        $deal = Deal::findOrFail($request->deal_id);

        if ($deal->isLocked()) {
            return Reply::error(__('messages.dealLocked'));
        }

        if ($deal->isCommissionLocked()) {
            return Reply::error(__('messages.dealAgentLockedByCommission'));
        }

        $this->editPermission = user()->permission('edit_deals');

        // Check permission - allow if user has 'all' permission or added the deal
        // abort_403(!(
        //     $this->editPermission == 'all' ||
        //     ($this->editPermission == 'added' && $deal->added_by == user()->id) ||
        //     ($this->editPermission == 'both' && ($deal->added_by == user()->id || $deal->agent_id == user()->id))
        // ));

        $oldAgentId = $deal->agent_id;

        if ($request->agent_id) {
            $agent = LeadAgent::find($request->agent_id);

            // If agent has a specific category, try to find matching agent for deal's category
            if ($agent && $deal->category_id) {
                $agentsWithSameUser = LeadAgent::where('user_id', $agent->user_id)->get();
                $matchingAgent = $agentsWithSameUser->firstWhere('lead_category_id', $deal->category_id);

                if ($matchingAgent) {
                    $deal->agent_id = $matchingAgent->id;
                } else {
                    $deal->agent_id = $agent->id;
                }
            } else {
                $deal->agent_id = $request->agent_id;
            }
        } else {
            $deal->agent_id = null;
        }

        $deal->save();

        // Log history if agent changed
        if ($oldAgentId !== $deal->agent_id) {
            $this->logDealHistory($deal, 'agent_changed', [
                'old_agent_id' => $oldAgentId,
                'new_agent_id' => $deal->agent_id,
            ]);
        }

        // Reload deal with lead agent relationship
        $deal->load('leadAgent.user');

        return Reply::successWithData(__('messages.updateSuccess'), [
            'deal' => $deal,
        ]);
    }

    public function applyQuickAction(Request $request)
    {
        // Suppress per-deal notifications/emails during bulk operations
        app()->instance('suppress_bulk_notifications', true);

        try {
            // A batched run that stopped early: send its email for what was done.
            if ($request->action_type === 'finish_bulk_run') {
                abort_403(user()->permission('edit_deals') != 'all' && user()->permission('delete_deals') != 'all');

                $this->finishBulkRunNotification($request);

                return Reply::success('');
            }

            $rowIds = $this->resolveBulkDealIds($request);
            $records = [];

            switch ($request->action_type) {
                // First step of a batched run: fix the ids once, because the batches can
                // change which deals match the filters. Same permission as the action
                // itself (deleteRecords / applyDealBulkUpdateFields).
                case 'resolve_ids':
                    $permission = $request->input('for_action') === 'delete' ? 'delete_deals' : 'edit_deals';
                    abort_403(user()->permission($permission) != 'all');

                    if ($rowIds === []) {
                        return Reply::error(__('messages.noDealsMatchSelection'));
                    }

                    return Reply::successWithData('', ['ids' => $rowIds, 'skipped_count' => 0]);

                case 'delete':
                    $deals = Deal::whereIn('id', $rowIds)
                        ->where('is_locked', false)
                        ->get(['id', 'name']);
                    $deletableIds = $deals->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
                    $records = $deals->map(function (Deal $deal) {
                        return [
                            'label' => 'Deleted: '.($deal->name ?? ('#'.$deal->id)),
                            'url' => '',
                        ];
                    })->values()->all();

                    $this->deleteRecords($request, $deletableIds);

                    $this->notifyBulkAction($request, 'deal', 'delete', $records);

                    if ($request->expectsJson()) {
                        return Reply::successWithData(__('messages.deleteSuccess'), [
                            'summary' => [
                                'deleted' => count($deletableIds),
                                'skipped' => [
                                    [
                                        'count' => count($rowIds) - count($deletableIds),
                                        'reason' => 'locked and left unchanged',
                                    ],
                                ],
                            ],
                        ]);
                    }

                    return back()->with([
                        'status' => 'success',
                        'message' => __('messages.deleteSuccess'),
                    ]);

                case 'bulk_update':
                    // Multi-field workbench (stage / agent / watchers). Answers
                    // JSON because it is posted with axios, not an Inertia visit.
                    $fields = (array) $request->input('fields', []);

                    if ($fields === []) {
                        return Reply::error('Select at least one field to update.');
                    }

                    $updated = $this->applyDealBulkUpdateFields($request, $rowIds, $fields);

                    return Reply::successWithData(
                        $updated === 0
                            ? 'No deals were updated — locked deals are skipped.'
                            : __('messages.updateSuccess'),
                        [
                            'summary' => [
                                'updated' => $updated,
                                'skipped' => [
                                    [
                                        'count' => max(0, count($rowIds) - $updated),
                                        'reason' => 'locked and left unchanged',
                                    ],
                                ],
                            ],
                        ]
                    );

                case 'change-status':
                    $stage = PipelineStage::find($request->status);
                    if ($stage === null) {
                        return back()->with([
                            'status' => 'error',
                            'message' => __('messages.updateFail'),
                        ]);
                    }

                    $stageLabel = $stage->name;
                    $editableIds = Deal::whereIn('id', $rowIds)
                        ->where('is_locked', false)
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->values()
                        ->all();
                    $deals = Deal::whereIn('id', $editableIds)->get(['id', 'name']);
                    $records = $deals->map(function (Deal $deal) use ($stageLabel) {
                        return [
                            'label' => ($deal->name ?? ('#'.$deal->id)).' ('.$stageLabel.')',
                            'url' => getDomainSpecificUrl(route('deals.show', $deal->id), company()),
                        ];
                    })->values()->all();

                    $this->changeBulkStatus($request, $editableIds);

                    $this->notifyBulkAction($request, 'deal', 'change-status', $records);

                    return back()->with([
                        'status' => 'success',
                        'message' => __('messages.updateSuccess'),
                    ]);

                case 'change-deal-agents':
                    $leadAgent = LeadAgent::with('user')->find($request->agent);
                    $agentLabel = $leadAgent?->user?->name ?? ('ID '.$request->agent);
                    $eligibleDeals = $this->eligibleDealsForAgentChange($rowIds);
                    $records = $eligibleDeals->map(function (Deal $deal) use ($agentLabel) {
                        return [
                            'label' => ($deal->name ?? ('#'.$deal->id)).' ('.$agentLabel.')',
                            'url' => getDomainSpecificUrl(route('deals.show', $deal->id), company()),
                        ];
                    })->values()->all();

                    $this->changeAgentStatus($request, $eligibleDeals);

                    $this->notifyBulkAction($request, 'deal', 'change-deal-agents', $records);

                    return back()->with([
                        'status' => 'success',
                        'message' => __('messages.updateSuccess'),
                    ]);

                default:
                    return back()->with([
                        'status' => 'error',
                        'message' => __('messages.selectAction'),
                    ]);
            }
        } finally {
            app()->forgetInstance('suppress_bulk_notifications');
        }
    }

    /**
     * Deals a bulk action should act on: either the explicitly checked rows, or
     * every deal matching the current filters when the toolbar's "Select all"
     * was used. The all-matching path reuses getDealsQuery(), so the same
     * filters and the same view_deals permission scope apply — a user can never
     * bulk-touch a deal they cannot see.
     *
     * @return list<int>
     */
    protected function resolveBulkDealIds(Request $request): array
    {
        if ($request->boolean('select_all_matching')) {
            return $this->getDealsQuery($request)
                ->pluck('deals.id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        return array_values(array_filter(array_map(
            'intval',
            $request->filled('row_ids') ? explode(',', (string) $request->row_ids) : []
        )));
    }

    protected function deleteRecords($request, ?array $deletableIds = null)
    {
        abort_403(user()->permission('delete_deals') != 'all');

        if (is_null($deletableIds)) {
            $rowIds = explode(',', $request->row_ids);
            $deletableIds = Deal::whereIn('id', $rowIds)
                ->where('is_locked', false)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        if (empty($deletableIds)) {
            return;
        }

        // Mass delete bypasses DealObserver, so capture the affected deals up front
        // and notify their agents/watchers explicitly (in-app only — mail stays
        // suppressed by the bulk-action container flag set in bulkAction()).
        $deals = Deal::query()
            ->with(['leadAgent.user', 'dealWatchers'])
            ->whereIn('id', $deletableIds)
            ->get();

        $model = new ReflectionClass('App\Models\Deal');

        DB::table('custom_fields_data')
            ->where('model', $model->getName())
            ->whereIn('model_id', $deletableIds)
            ->delete();

        Deal::whereIn('id', $deletableIds)->delete();

        $notificationService = app(\App\Services\DealNotificationService::class);
        foreach ($deals as $deal) {
            $notificationService->notifyDealDeleted($deal, user());
        }
    }

    protected function changeBulkStatus($request, ?array $editableIds = null)
    {
        $canEditDeals = user()->permission('edit_deals') == 'all';
        $canChangeStages = user()->permission('change_deal_stages') == 'all';

        abort_403(! ($canEditDeals || $canChangeStages));

        $newStatus = $request->status;

        $stage = PipelineStage::find($newStatus);

        // Unknown stage id: do nothing rather than point deals at a stage
        // that does not exist.
        if (! $stage) {
            return;
        }

        if (is_null($editableIds)) {
            $rowIds = explode(',', $request->row_ids);
            $editableIds = Deal::whereIn('id', $rowIds)
                ->where('is_locked', false)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        if (empty($editableIds)) {
            return;
        }

        if ($stage === null) {
            throw new \InvalidArgumentException('Invalid pipeline stage.');
        }

        if ($stage->slug === 'win' || $stage->slug === 'lost') {
            Deal::whereIn('id', $editableIds)->whereNull('close_date')->update(['close_date' => now()->format('Y-m-d')]);
        }

        // Iterated rather than a mass update: whereIn()->update() bypasses
        // DealObserver, which stamps stage_entered_at, records deal_stage_changed,
        // and notifies agents/watchers (mail suppressed by the bulk-action flag).
        Deal::whereIn('id', $editableIds)
            ->get()
            ->each(fn (Deal $deal) => $deal->update(['pipeline_stage_id' => $newStatus]));
    }

    protected function changeAgentStatus($request, ?Collection $eligibleDeals = null)
    {
        abort_403(user()->permission('edit_deals') != 'all');
        $agent = LeadAgent::findOrFail($request->agent);
        $agentsWithSameUser = LeadAgent::where('user_id', $agent->user_id)->get();
        $deals = $eligibleDeals;

        if (is_null($deals)) {
            $rowIds = explode(',', $request->row_ids);
            $deals = $this->eligibleDealsForAgentChange(array_values(array_filter(array_map('intval', $rowIds))));
        }

        foreach ($deals as $deal) {
            if ((bool) $deal->is_locked || $deal->isCommissionLocked()) {
                continue;
            }

            // Prefer the agent record for this deal's category; fall back to the
            // selected agent (same behaviour as changeAgent()).
            $matchingAgent = $agentsWithSameUser->firstWhere('lead_category_id', $deal->category_id);
            $deal->agent_id = $matchingAgent?->id ?? $agent->id;
            $deal->save();
        }
    }

    /**
     * Apply the bulk-update workbench fields to the selected deals.
     *
     * Locked deals are skipped throughout (same rule as every other bulk
     * action). Watchers are add/remove rather than a replace so a bulk edit
     * can never silently drop watchers the operator never saw.
     *
     * @param  list<int>  $rowIds
     * @param  list<string>  $fields
     * @return int number of deals eligible for the update
     */
    protected function applyDealBulkUpdateFields(Request $request, array $rowIds, array $fields): int
    {
        abort_403(user()->permission('edit_deals') != 'all');

        $editableIds = Deal::whereIn('id', $rowIds)
            ->where('is_locked', false)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($editableIds === []) {
            return 0;
        }

        foreach (array_unique(array_map('strval', $fields)) as $field) {
            switch ($field) {
                // Values ride under the same keys the legacy single-field
                // actions use ('status', 'agent'), so both paths share these helpers.
                case 'pipeline_stage_id':
                    if ($request->filled('status')) {
                        $this->changeBulkStatus($request, $editableIds);
                    }
                    break;

                case 'agent_id':
                    if ($request->filled('agent')) {
                        $this->changeAgentStatus(
                            $request,
                            $this->eligibleDealsForAgentChange($editableIds)
                        );
                    }
                    break;

                case 'watchers_add':
                case 'watchers_remove':
                    $userIds = array_values(array_filter(array_map(
                        'intval',
                        (array) $request->input($field, [])
                    )));

                    if ($userIds === []) {
                        break;
                    }

                    // Only real users — a stale id would otherwise create a
                    // watcher row pointing at nothing.
                    $userIds = User::whereIn('id', $userIds)->pluck('id')->all();

                    foreach (Deal::whereIn('id', $editableIds)->get() as $deal) {
                        if ($field === 'watchers_add') {
                            $deal->dealWatchers()->syncWithoutDetaching($userIds);
                        } else {
                            $deal->dealWatchers()->detach($userIds);
                        }
                    }
                    break;
            }
        }

        return count($editableIds);
    }

    protected function eligibleDealsForAgentChange(array $rowIds): Collection
    {
        return Deal::whereIn('id', $rowIds)
            ->where('is_locked', false)
            ->get(['id', 'name', 'category_id', 'agent_id', 'is_locked', 'lead_pipeline_id']);
    }

    /**
     * @param  int  $leadID
     * @return void
     */
    public function followUpCreate($dealID)
    {
        $this->addPermission = user()->permission('add_lead_follow_up');

        abort_403(! in_array($this->addPermission, ['all', 'added']));

        $this->dealID = $dealID;
        $this->deal = Deal::findOrFail($dealID);

        return view('leads.followup.create', $this->data);
    }

    public function leadFollowup()
    {
        $tab = request('tab');
        $this->activeTab = $tab ?: 'overview';
        $this->view = 'leads.ajax.follow-up';
        $dataTable = new LeadFollowupDataTable;

        return $dataTable->render('leads.show', $this->data);
    }

    /**
     * @return array|void
     *
     * @throws RelatedResourceNotFoundException
     */
    public function followUpStore(FollowUpStoreRequest $request)
    {
        $this->addPermission = user()->permission('add_lead_follow_up');

        abort_403(! in_array($this->addPermission, ['all', 'added']));

        $deal = null;
        $lead = null;

        if ($request->filled('lead_id')) {
            $lead = Lead::findOrFail($request->lead_id);

            if (($lead->next_follow_up ?? 'yes') === 'no') {
                return Reply::error(__('messages.leadFollowUpRestricted'));
            }

            if ($request->filled('deal_id')) {
                $deal = Deal::where('id', $request->deal_id)
                    ->where('lead_id', $lead->id)
                    ->firstOrFail();

                if ($deal->next_follow_up != 'yes') {
                    return Reply::error(__('messages.leadFollowUpRestricted'));
                }
            }
        } else {
            $deal = Deal::findOrFail($request->deal_id);

            if ($deal->next_follow_up != 'yes') {
                return Reply::error(__('messages.leadFollowUpRestricted'));
            }

            if ($deal->lead_id) {
                $lead = Lead::find($deal->lead_id);
            }
        }

        // With the Meetings page improvements, a meeting is not created for a
        // person who cannot be reached the way it is set up to run: an online
        // meeting needs an email, a phone meeting a number, an in-person one
        // either. Checked here as well as in the dialog, which only explains it.
        if ($lead && FeatureFlags::enabled('crm.meetings-page-redesign') && FeatureFlags::enabled('crm.meetings-page-improvements')) {
            $lead->loadMissing('contactMethods:id,lead_id,type,identifier');
            $missing = MeetingContactability::shortfall($request->input('location'), MeetingContactability::forLead($lead));

            if ($missing !== null) {
                return Reply::error(__(match ($missing) {
                    MeetingContactability::NEEDS_EMAIL => 'messages.meetingContactNoEmail',
                    MeetingContactability::NEEDS_PHONE => 'messages.meetingContactNoPhone',
                    default => 'messages.meetingContactNoWay',
                }, ['name' => $lead->client_name]));
            }
        }

        // The form's timezone picker (creator's own by default, or the host's)
        // decides what the entered wall-clock time means.
        $timezone = UserTimezone::forWrite(user(), company(), $request->input('timezone'));

        $next_follow_up_date = UserTimezone::interpretWallClock(
            user(),
            company(),
            $request->next_follow_up_date.' '.$request->start_time,
            'd-m-Y H:i:s',
            $timezone
        );

        $defaultReminders = DealFollowUp::DEFAULT_REMINDERS;
        $customReminders = $request->reminders ?? [];
        $firstCustomReminder = count($customReminders) > 0 ? $customReminders[0] : $defaultReminders[0];

        $followUp = new DealFollowUp;
        $followUp->lead_id = $lead?->id;
        $followUp->deal_id = $deal?->id;
        $followUp->meeting_type_id = $request->meeting_type_id;
        $followUp->location = $request->location ?? 'office';
        $followUp->meeting_link = $request->meeting_link;
        $followUp->next_follow_up_date = $next_follow_up_date;
        $followUp->timezone = $timezone;
        $followUp->remark = $request->remark;
        $followUp->duration = $request->filled('duration') ? (int) $request->duration : null;
        $followUp->send_reminder = 'yes';
        $followUp->remind_time = $firstCustomReminder['time'];
        $followUp->remind_type = $firstCustomReminder['type'];
        $followUp->setCustomReminders($customReminders);

        $participants = $request->has('participants') && is_array($request->participants)
            ? $request->participants
            : [];
        $followUp->participants = MeetingVisibilityService::ensureCreatorIsParticipant(
            $participants,
            user()->id
        );

        if (FeatureFlags::enabled('crm.meeting-host')) {
            $followUp->host_id = $request->filled('host_id')
                ? (int) $request->host_id
                : $followUp->defaultHostUserId();

            $followUp->participants = MeetingVisibilityService::ensureHostOwnerIsParticipant(
                $followUp->participants,
                $followUp->host_id,
                $followUp->assignedAgentUserId()
            );

            $followUp->participants = MeetingVisibilityService::withoutHost(
                $followUp->participants,
                $followUp->host_id
            );
        }

        $followUp->status = 'scheduled';
        $followUp->save();

        if ($followUp->deal_id) {
            $followUp->load('deal');
        }

        try {
            $this->triggerFollowUpAutomation($followUp);
            Log::info('Follow-up automation triggered successfully', [
                'follow_up_id' => $followUp->id,
                'deal_id' => $followUp->deal_id,
                'lead_id' => $followUp->lead_id,
            ]);
        } catch (\Exception $e) {
            Log::error('Follow-up automation failed during creation - continuing without meeting link', [
                'follow_up_id' => $followUp->id,
                'deal_id' => $followUp->deal_id,
                'lead_id' => $followUp->lead_id,
                'error' => $e->getMessage(),
            ]);

            $this->notifyAgentOfMeetingLinkFailure($followUp, $e->getMessage());
        }

        app(CalendarSyncDispatcher::class)->scheduleSync($followUp->fresh());

        event(new AutoFollowUpReminderEvent($followUp->fresh(), true));

        app(MeetingReminderSync::class)->syncFromFollowUp($followUp);

        $this->attachSourceEmail(user(), $followUp, $request->input('source_email_message_id'));

        $payload = $this->loadFollowUpWithParticipants($followUp->id);
        $payload->setAttribute(
            'source_email_message_id',
            $this->sourceEmailMessageIdFor($followUp),
        );

        return Reply::successWithData(__('messages.recordSaved'), ['data' => $payload]);
    }

    /**
     * Load a follow-up with the same relations + manually-computed
     * `participant_users` shape the show() deferred prop produces, so create/
     * update/reschedule responses can patch client state without a reload.
     */
    /**
     * Someone who may see the deal but not a lead on it (the agent workspace's
     * deal-only view) keeps the meetings, without that lead's email address
     * or phone numbers. Each lead is checked on its own: a meeting can keep a
     * lead other than the deal's current one.
     *
     * @param  \Illuminate\Support\Collection<int, DealFollowUp>  $followUps
     */
    private function hideContactOfHiddenLeads($followUps): void
    {
        $leadIds = $followUps
            ->flatMap(fn ($f) => [$f->lead?->id, $f->deal?->contact?->id])
            ->filter()
            ->unique()
            ->values();
        $hiddenLeadIds = $leadIds->isEmpty()
            ? collect()
            : Lead::query()->whereIn('id', $leadIds)->get()
                ->reject(fn (Lead $lead) => LeadVisibility::canView(user(), $lead))
                ->pluck('id');
        if ($hiddenLeadIds->isEmpty()) {
            return;
        }

        $contactFields = ['client_email', 'mobile', 'cell', 'office'];
        $followUps->each(function ($f) use ($hiddenLeadIds, $contactFields) {
            if ($f->lead && $hiddenLeadIds->contains($f->lead->id)) {
                $f->lead->makeHidden($contactFields);
            }
            if ($f->deal?->contact && $hiddenLeadIds->contains($f->deal->contact->id)) {
                $f->deal->contact->makeHidden($contactFields);
            }
        });
    }

    private function loadFollowUpWithParticipants($followUpId): DealFollowUp
    {
        $followUp = DealFollowUp::with([
            'addedBy:id,name,image',
            'host:id,name,image',
            'outcomeLoggedBy:id,name,image',
            'meetingType',
            'meetingSummary',
            'lead:id,client_name,salutation,company_name,client_email,mobile,cell,office',
            'deal:id,name,lead_id',
            'deal.contact:id,client_name,salutation,company_name,client_email,mobile,cell,office',
        ])->findOrFail($followUpId);

        $this->hideContactOfHiddenLeads(collect([$followUp]));

        $participantIds = collect($followUp->participants ?? []);
        $participantUsersMap = $participantIds->isEmpty()
            ? collect()
            : User::whereIn('id', $participantIds)->get(['id', 'name', 'image'])->keyBy('id');

        $followUp->participant_users = $participantIds
            ->map(fn ($pid) => $participantUsersMap->get($pid))
            ->filter()
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'image' => $u->image ? $u->image_url : null])
            ->values()
            ->toArray();

        $host = $followUp->host;
        $followUp->host = $host
            ? ['id' => $host->id, 'name' => $host->name, 'image' => $host->image ? $host->image_url : null]
            : null;

        return $followUp;
    }

    public function editFollow($id)
    {
        $this->follow = DealFollowUp::findOrFail($id);
        $this->editPermission = user()->permission('edit_lead_follow_up');
        abort_403(! ($this->editPermission == 'all' || ($this->editPermission == 'added' && \App\Services\Visibility\FollowUpAccess::ownsOrManages($this->follow, user()))));

        return view('leads.followup.edit', $this->data);
    }

    /**
     * JSON single-follow-up fetch for the React detail modals (e.g. the Leads
     * index Next Action click-through), which need one record on demand
     * rather than the whole list a workspace page preloads.
     */
    public function followUpData($id)
    {
        $followUp = DealFollowUp::findOrFail($id);
        $viewPermission = user()->permission('view_lead_follow_up');
        abort_403($viewPermission === 'none' || ($viewPermission === 'added' && $followUp->added_by !== user()->id));

        return Reply::dataOnly(['followUp' => $this->loadFollowUpWithParticipants($id)]);
    }

    public function updateFollow(FollowUpStoreRequest $request)
    {
        $followUp = DealFollowUp::findOrFail($request->id);
        $this->editPermission = user()->permission('edit_lead_follow_up');

        abort_403(! ($this->editPermission == 'all' || ($this->editPermission == 'added' && \App\Services\Visibility\FollowUpAccess::ownsOrManages($followUp, user()))));

        // A meeting booked on a lead alone is edited through that lead, as it
        // was created (followUpStore). A meeting on a deal is edited through
        // the deal, and its restriction applies even if no deal_id is sent.
        [$route, $recordId] = MeetingUpdateRoute::resolve(
            $request->filled('deal_id') ? (int) $request->deal_id : null,
            $request->filled('lead_id') ? (int) $request->lead_id : null,
            $followUp->deal_id ? (int) $followUp->deal_id : null,
            $followUp->lead_id ? (int) $followUp->lead_id : null,
        );
        abort_if($route === MeetingUpdateRoute::MISMATCH, 404);

        $this->deal = $route === MeetingUpdateRoute::DEAL ? Deal::findOrFail($recordId) : null;

        if ($this->deal) {
            if ($this->deal->next_follow_up != 'yes') {
                return Reply::error(__('messages.leadFollowUpRestricted'));
            }
        } else {
            $lead = Lead::findOrFail($recordId);

            if (($lead->next_follow_up ?? 'yes') === 'no') {
                return Reply::error(__('messages.leadFollowUpRestricted'));
            }
        }

        // Prepare reminders data - combine defaults with custom reminders
        $defaultReminders = DealFollowUp::DEFAULT_REMINDERS;
        $customReminders = $request->reminders ?? [];

        // Update follow-up first, then try meeting generation
        if ($this->deal) {
            $followUp->deal_id = $this->deal->id;
        }
        $followUp->meeting_type_id = $request->meeting_type_id;
        $followUp->location = $request->location ?? 'office';
        $followUp->meeting_link = $request->meeting_link;

        // The zone the form sent, else the one the meeting was booked in, else
        // the actor's own — and the same zone is stored for the next edit.
        $timezone = UserTimezone::forWrite(
            user(),
            company(),
            $request->input('timezone') ?: $followUp->timezone
        );

        $next_follow_up_date = UserTimezone::interpretWallClock(
            user(),
            company(),
            $request->next_follow_up_date.' '.$request->start_time,
            'd-m-Y H:i:s',
            $timezone
        );
        // Assign Carbon instance directly - Laravel will handle the conversion
        $followUp->next_follow_up_date = $next_follow_up_date;
        $followUp->timezone = $timezone;

        $followUp->remark = $request->remark;
        $followUp->status = $request->status ?? 'scheduled';
        $followUp->duration = $request->filled('duration') ? (int) $request->duration : null;

        // Set traditional reminder fields for backward compatibility (use first custom reminder or defaults)
        $firstCustomReminder = count($customReminders) > 0 ? $customReminders[0] : $defaultReminders[0];
        $followUp->remind_time = $firstCustomReminder['time'];
        $followUp->remind_type = $firstCustomReminder['type'];

        // Set the new reminders JSON field with custom reminders only
        $followUp->setCustomReminders($customReminders);

        if ($request->has('participants') && is_array($request->participants)) {
            $followUp->participants = MeetingVisibilityService::ensureCreatorIsParticipant(
                $request->participants,
                $followUp->added_by ?? user()->id
            );

            // host_id is immutable after creation (deliberately never read/set
            // in this method) — but the deal's agent / lead's owner can still
            // change over time, so re-check against the CURRENT owner whenever
            // participants are edited.
            if (FeatureFlags::enabled('crm.meeting-host')) {
                $followUp->participants = MeetingVisibilityService::ensureHostOwnerIsParticipant(
                    $followUp->participants,
                    $followUp->host_id,
                    $followUp->assignedAgentUserId()
                );

                $followUp->participants = MeetingVisibilityService::withoutHost(
                    $followUp->participants,
                    $followUp->host_id
                );
            }
        }

        // Set duration if provided
        if ($request->has('duration')) {
            $followUp->duration = $request->duration;
        }

        $followUp->save();

        // Load the deal relationship for automation
        $followUp->load('deal');

        // Try to trigger follow-up automation for update - if this fails, continue anyway
        try {
            $this->triggerFollowUpAutomation($followUp);
            Log::info('Follow-up automation triggered successfully during update', [
                'follow_up_id' => $followUp->id,
                'deal_id' => $followUp->deal_id,
            ]);
        } catch (\Exception $e) {
            Log::error('Follow-up automation failed during update - continuing without meeting link', [
                'follow_up_id' => $followUp->id,
                'deal_id' => $followUp->deal_id,
                'error' => $e->getMessage(),
            ]);

            // Send notification to responsible agent
            $this->notifyAgentOfMeetingLinkFailure($followUp, $e->getMessage());

            // Continue without throwing exception - follow-up is already updated
        }

        app(CalendarSyncDispatcher::class)->scheduleSync($followUp->fresh());

        app(MeetingReminderSync::class)->syncFromFollowUp($followUp);

        return Reply::successWithData(__('messages.updateSuccess'), ['data' => $this->loadFollowUpWithParticipants($followUp->id)]);
    }

    public function deleteFollow($id)
    {
        $followUp = DealFollowUp::findOrFail($id);
        $this->deletePermission = user()->permission('delete_lead_follow_up');
        abort_403(! ($this->deletePermission == 'all' || ($this->deletePermission == 'added' && $followUp->added_by == user()->id)));

        app(MeetingReminderSync::class)->cancelForFollowUp($followUp);

        DealFollowUp::destroy($id);

        return Reply::success(__('messages.deleteSuccess'));
    }

    /**
     * Apply quick actions to multiple follow-ups
     *
     * @return array
     */
    public function applyFollowUpQuickAction(Request $request)
    {
        // The redesigned Meetings page posts here with axios and patches its
        // own list from the answer. Answering it with `back()` made Inertia
        // send the whole page's props again — every schedulable lead and
        // deal included — only for the caller to reload the list on top.
        $wantsJson = $request->expectsJson();

        $ids = array_values(array_filter(
            array_map('intval', explode(',', (string) $request->row_ids))
        ));

        switch ($request->action_type) {
            case 'delete':
                $this->deleteFollowUpRecords($request);
                $message = __('messages.deleteSuccess');
                break;

            case 'change-status':
                $this->changeBulkFollowUpStatus($request);
                $message = __('messages.updateSuccess');
                break;

            default:
                // An unknown action is a failed request, not a success the
                // caller should patch its list for.
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => __('messages.selectAction'),
                    ], 422);
                }

                return back()->with([
                    'status' => 'error',
                    'message' => __('messages.selectAction'),
                ]);
        }

        if ($wantsJson) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'action' => $request->action_type,
                'ids' => $ids,
                'status' => $request->action_type === 'change-status' ? $request->status : null,
            ]);
        }

        return back()->with([
            'status' => 'success',
            'message' => $message,
        ]);
    }

    /**
     * Delete multiple follow-up records
     *
     * @param  Request  $request
     * @return void
     */
    protected function deleteFollowUpRecords($request)
    {
        $this->deletePermission = user()->permission('delete_lead_follow_up');

        $followUpIds = explode(',', $request->row_ids);

        // Check permissions for each follow-up
        if ($this->deletePermission == 'added') {
            $followUps = DealFollowUp::whereIn('id', $followUpIds)
                ->get()
                ->filter(fn (DealFollowUp $f) => \App\Services\Visibility\FollowUpAccess::ownsOrManages($f, user()));

            if ($followUps->count() !== count($followUpIds)) {
                abort_403(__('messages.permissionDenied'));
            }
        } elseif ($this->deletePermission != 'all') {
            abort_403(__('messages.permissionDenied'));
        }

        $sync = app(MeetingReminderSync::class);
        $followUps = DealFollowUp::whereIn('id', $followUpIds)->get();

        foreach ($followUps as $followUp) {
            $sync->cancelForFollowUp($followUp);
            $followUp->delete();
        }
    }

    /**
     * Change status of multiple follow-ups
     *
     * @param  Request  $request
     * @return void
     */
    protected function changeBulkFollowUpStatus($request)
    {
        $this->editPermission = user()->permission('edit_lead_follow_up');

        $followUpIds = explode(',', $request->row_ids);
        $newStatus = $request->status;

        // Validate status. 'pending' is not in the lead_follow_up.status enum
        // (scheduled|completed|cancelled) — selecting it wrote an empty string
        // or threw, depending on the connection's strict mode.
        $validStatuses = ['scheduled', 'completed', 'cancelled'];
        if (! in_array($newStatus, $validStatuses)) {
            abort(422, __('Invalid status provided'));
        }

        // Check permissions for each follow-up
        if ($this->editPermission == 'added') {
            $followUps = DealFollowUp::whereIn('id', $followUpIds)
                ->get()
                ->filter(fn (DealFollowUp $f) => \App\Services\Visibility\FollowUpAccess::ownsOrManages($f, user()));

            if ($followUps->count() !== count($followUpIds)) {
                abort_403(__('messages.permissionDenied'));
            }
        } elseif ($this->editPermission != 'all') {
            abort_403(__('messages.permissionDenied'));
        }

        // Update the status per-record (not a mass update) so DealFollowUp
        // observers and calendar sync run for each one. There is deliberately
        // no completed_at write here: no migration ever created that column,
        // so the old "if completed" branch made every bulk completion fail.
        // updated_at is the stamp.
        $sync = app(MeetingReminderSync::class);
        DealFollowUp::whereIn('id', $followUpIds)->get()->each(function (DealFollowUp $followUp) use ($newStatus, $sync) {
            $followUp->status = $newStatus;
            $followUp->updated_at = now();
            $followUp->save();

            if (in_array($newStatus, ['completed', 'cancelled'])) {
                $sync->cancelForFollowUp($followUp);
            }
        });
    }

    public function proposals()
    {
        $viewPermission = user()->permission('view_lead_proposals');

        abort_403(! in_array($viewPermission, ['all', 'added']));

        $tab = request('tab');
        $this->activeTab = $tab ?: 'overview';
        $this->view = 'leads.ajax.proposal';
        $dataTable = new ProposalDataTable(true);

        return $dataTable->render('leads.show', $this->data);
    }

    public function gdpr()
    {
        $dataTable = new LeadGDPRDataTable;
        $tab = request('tab');
        $this->activeTab = $tab ?: 'gdpr';
        $this->view = 'leads.ajax.gdpr';

        return $dataTable->render('leads.show', $this->data);
    }

    public function consent(Request $request)
    {
        $leadId = $request->leadId;
        $this->consentId = $request->consentId;
        $this->leadId = $leadId;

        $this->consent = PurposeConsent::with(['lead' => function ($query) use ($leadId) {
            $query->where('lead_id', $leadId)->orderByDesc('created_at');
        }])
            ->where('id', $request->consentId)
            ->first();

        return view('leads.gdpr.consent-form', $this->data);
    }

    public function saveLeadConsent(Request $request, $id)
    {
        $deal = Deal::findOrFail($id);
        $consent = PurposeConsent::findOrFail($request->consent_id);

        if ($request->consent_description && $request->consent_description != '') {
            $consent->description = trim_editor($request->consent_description);
            $consent->save();
        }

        // Saving Consent Data
        $newConsentLead = new PurposeConsentLead;
        $newConsentLead->deal_id = $deal->id;
        $newConsentLead->purpose_consent_id = $consent->id;
        $newConsentLead->status = trim($request->status);
        $newConsentLead->ip = $request->ip();
        $newConsentLead->updated_by_id = $this->user->id;
        $newConsentLead->additional_description = $request->additional_description;
        $newConsentLead->save();

        return $request->status == 'agree' ? Reply::success(__('messages.consentOptIn')) : Reply::success(__('messages.consentOptOut'));
    }

    public function importLead()
    {
        $this->pageTitle = __('app.importExcel').' '.__('app.menu.deal');

        $this->addPermission = user()->permission('add_deals');
        abort_403(! in_array($this->addPermission, ['all', 'added']));

        // Get all pipelines for the dropdown
        $this->pipelines = \App\Models\LeadPipeline::where('company_id', company()->id)
            ->visibleInSystem()
            ->orderBy('id')
            ->get();

        $this->view = 'deals.ajax.import';

        if (request()->ajax()) {
            return $this->returnAjax($this->view);
        }

        return view('leads.create', $this->data);
    }

    public function importStore(ImportRequest $request)
    {
        $this->applyImportResourceLimits();
        $rvalue = $this->importFileProcess($request, DealImport::class);

        if ($rvalue == 'abort') {
            return Reply::error(__('messages.abortAction'));
        }
        $view = view('deals.ajax.import_progress', $this->data)->render();

        return Reply::successWithData(__('messages.importUploadSuccess'), ['view' => $view]);
    }

    public function importProcess(ImportProcessRequest $request)
    {
        $this->applyImportResourceLimits();
        $batch = $this->importJobProcess($request, DealImport::class, ImportDealJob::class);

        return Reply::successWithData(__('messages.importProcessStart'), ['batch' => $batch]);
    }

    /**
     * Admin-only bulk export of the checked deals, or of every deal matching
     * the current filters. Mirrors LeadContactController::export().
     */
    public function export(Request $request)
    {
        abort_403(! in_array('admin', user_roles() ?? [], true));

        if (user()->permission('view_deals') === 'none') {
            abort(403, __('messages.permissionDenied'));
        }

        $format = (string) $request->input('format', 'xlsx');
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            return response('Invalid export format. Use csv or xlsx.', 422);
        }

        $fields = \App\Support\DealExportFields::filterRequested((array) $request->input('fields', []));
        if ($fields === []) {
            return response('Select at least one valid field to export.', 422);
        }

        $hasIds = filled($request->input('row_ids'));
        $allMatching = $request->boolean('select_all_matching');
        if ($hasIds === $allMatching) {
            return response(
                $hasIds
                    ? 'Provide either row_ids or select_all_matching, not both.'
                    : 'Select at least one deal.',
                422
            );
        }

        // Same resolver the bulk actions use, so the export can never reach a
        // deal outside the caller's view_deals scope.
        $rowIds = $this->resolveBulkDealIds($request);

        if ($rowIds === []) {
            return response(__('messages.selectAtleastOne') ?: 'Select at least one deal.', 422);
        }

        if (count($rowIds) > \App\Support\DealExportFields::MAX_ROWS) {
            return response(
                'Export is limited to '.number_format(\App\Support\DealExportFields::MAX_ROWS).' deals. Narrow your filters or selection and try again.',
                422
            );
        }

        $filename = 'deals-export-'.now()->format('Y-m-d-H-i-s').'.'.$format;
        $writerType = $format === 'csv'
            ? \Maatwebsite\Excel\Excel::CSV
            : \Maatwebsite\Excel\Excel::XLSX;

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\DealExport($rowIds, $fields),
            $filename,
            $writerType
        );
    }

    /**
     * Download sample import template with custom fields
     */
    public function downloadSampleImport()
    {
        $this->applyImportResourceLimits();
        $this->addPermission = user()->permission('add_deals');
        abort_403(! in_array($this->addPermission, ['all', 'added']));

        $export = new \App\Exports\DealSampleExport(company()->id);
        $filename = 'deal-sample-import-'.now()->format('Y-m-d').'.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download($export, $filename);
    }

    public function destroySession()
    {

        if (session()->has('is_imported')) {
            session()->forget('is_imported');
        }

        if (session()->has('leads')) {
            session()->forget('leads');
        }

        if (session()->has('leads_count')) {
            session()->forget('leads_count');
        }

        if (session()->has('total_leads')) {
            session()->forget('total_leads');
        }

        if (session()->has('is_deal')) {
            session()->forget('is_deal');
        }
    }

    public function notes()
    {
        $dataTable = new DealNotesDataTable;
        $viewPermission = user()->permission('view_deal_note');

        abort_403(! ($viewPermission == 'all' || $viewPermission == 'added' || $viewPermission == 'both' || $viewPermission == 'owned'));

        $tab = request('tab');
        $this->activeTab = $tab ?: 'profile';

        $this->view = 'leads.ajax.notes';

        return $dataTable->render('leads.show', $this->data);
    }

    /**
     * Set a single follow-up's status — the "mark held" path.
     *
     * Previously this validated nothing, checked no permission, and called
     * triggerDealUpdateAutomation() on $leadFollowUp->deal unguarded. That last
     * one is typed Deal, not ?Deal, so every lead-only follow-up (95 of 96 rows
     * carry a lead_id) raised a TypeError.
     */
    public function changeFollowUpStatus(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'status' => 'required|in:scheduled,completed,cancelled',
        ]);

        $editPermission = user()->permission('edit_lead_follow_up');
        abort_403(! in_array($editPermission, ['all', 'added']));

        $leadFollowUp = DealFollowUp::findOrFail($request->id);

        abort_403($editPermission == 'added' && ! \App\Services\Visibility\FollowUpAccess::ownsOrManages($leadFollowUp, user()));

        $leadFollowUp->status = $request->status;
        $leadFollowUp->save();

        // A lead-only follow-up has no deal to run deal automation against.
        if ($leadFollowUp->deal) {
            $this->triggerDealUpdateAutomation($request, $leadFollowUp->deal);
        }

        return Reply::success(__('messages.leadStatusChangeSuccess'));
    }

    // Get Satges
    public function getStages($id)
    {
        $stages = PipelineStage::where('lead_pipeline_id', $id)->orderBy('priority')->get();

        return Reply::dataOnly(['status' => 'success', 'data' => $stages]);
    }

    // Get Deals
    public function getDeals($id)
    {
        $deals = Deal::allLeads($id);

        return Reply::dataOnly(['status' => 'success', 'data' => $deals]);
    }

    /**
     * @return array
     */
    public function changeStage(CommonRequest $request)
    {
        $deal = Deal::findOrFail($request->leadID);

        if ($deal->isLocked()) {
            return Reply::error(__('messages.dealLocked'));
        }

        $currentStageSlug = PipelineStage::findOrFail($request->statusID);

        // if the current stage is 'win' or 'lost', do not update
        if (in_array($currentStageSlug->slug, ['win', 'lost'])) {
            return Reply::dataOnly(['status' => 'success']);
        }

        $this->editPermission = user()->permission('edit_deals');
        $this->changeLeadStatusPermission = user()->permission('change_deal_stages');

        abort_403(! (($this->editPermission == 'all' || ($this->editPermission == 'added' && $deal->added_by == user()->id)) || $this->changeLeadStatusPermission == 'all'));

        $deal->pipeline_stage_id = $request->statusID;
        $deal->save();

        $this->triggerDealUpdateAutomation($request, $deal);

        return Reply::successWithData(__('messages.updateSuccess'), ['status' => 'success']);
    }

    public function getAgents($id)
    {
        $currentUser = user()->id;
        $leadCategory = LeadCategory::with(['enabledAgents' => function ($query) use ($currentUser) {

            if ($this->viewLeadAgentPermission == 'added') {
                $query->where('added_by', $currentUser);
            } elseif ($this->viewLeadAgentPermission == 'owned') {
                $query->where('user_id', $currentUser);
            } elseif ($this->viewLeadAgentPermission == 'both') {
                $query->where(function ($query) use ($currentUser) {
                    $query->where('added_by', $currentUser)
                        ->orWhere('user_id', $currentUser);
                });
            }
        }])->where('id', $id)->first();

        $deal = Deal::where('id', request()->dealId)->first();
        $groupData = [];
        $userData = [];

        if (isset($leadCategory) && count($leadCategory->enabledAgents) > 0) {

            $activeAgents = $leadCategory->enabledAgents->filter(function ($agent) {
                return $agent->user->status !== 'deactive';
            });

            $selectedAgent = null;
            $data = [];

            if (! is_null($deal)) {
                $selectedAgent = $leadCategory->enabledAgents->firstWhere('id', $deal->agent_id);

                if ($selectedAgent && $selectedAgent->user->status === 'deactive') {
                    $activeAgents->push($selectedAgent);
                }
            }

            foreach ($activeAgents as $agent) {
                $selected = ! is_null($deal) && $agent->id == $deal->agent_id;

                $data[] = view('components.user-option', [
                    'user' => $agent->user,
                    'agent' => false,
                    'pill' => false,
                    'selected' => $selected,
                ])->render();
            }

            $groupData = $userData;
        } else {
            $data = '<option value="">--</option>';
        }

        return Reply::dataOnly(['data' => $data, 'groupData' => $groupData]);
    }

    public function stageChange(Request $request)
    {
        $deal = Deal::findOrFail($request->leadID);
        $pipelineStageId = $request->statusID;

        $pipelineStage = PipelineStage::findOrFail($request->statusID);

        $pipelineStageName = $pipelineStage->name;

        return view('leads.stage-change', ['deal' => $deal, 'pipelineStageId' => $pipelineStageId, 'pipelineStageName' => $pipelineStageName]);
    }

    public function saveStageChange(StageChangeRequest $request)
    {
        $deal = Deal::findOrFail($request->dealId);

        if ($deal->isLocked()) {
            return Reply::error(__('messages.dealLocked'));
        }

        $deal->pipeline_stage_id = $request->pipelineStageId;
        $deal->close_date = $request->close_date ? $this->safeCompanyToYmd($request->close_date) : null;
        $deal->update();

        if (! empty($request->description)) {
            $dealNote = new DealNote;
            $dealNote->title = $request->title;
            $dealNote->deal_id = $request->dealId;
            $dealNote->details = $request->description;
            $dealNote->save();
        }

        $this->triggerDealUpdateAutomation($request, $deal);

        return Reply::success(__('messages.updateSuccess'));
    }

    /**
     * Get custom field categories for the lead module.
     *
     * @return \Illuminate\Support\Collection
     */
    private function getDealCustomFieldCategories()
    {
        $dealCustomFieldGroup = CustomFieldGroup::where('model', Deal::CUSTOM_FIELD_MODEL)->first();
        if ($dealCustomFieldGroup) {
            return CustomFieldCategory::where('custom_field_group_id', $dealCustomFieldGroup->id)
                ->where('company_id', company()->id)
                ->orderBy(DB::raw('`order`'), 'asc')
                ->orderBy('id', 'asc')
                ->get();
        }

        return collect();
    }

    /**
     * Safely convert company date format to Y-m-d format
     * Returns null if date is invalid or empty
     */
    private function safeCompanyToYmd($date)
    {
        try {
            if (empty($date)) {
                return null;
            }

            // Try multiple date formats to handle different input formats
            $possibleFormats = [
                company()->date_format, // Company's configured format
                'd-m-Y',               // Default format that might be sent from frontend
                'Y-m-d',               // ISO format
                'm-d-Y',               // US format
                'd/m/Y',               // Alternative format
                'm/d/Y',               // Alternative US format
            ];

            foreach ($possibleFormats as $format) {
                try {
                    $parsedDate = \Carbon\Carbon::createFromFormat($format, $date);
                    if ($parsedDate && $parsedDate->format($format) === $date) {
                        return $parsedDate->format('Y-m-d');
                    }
                } catch (\Exception $e) {
                    // Continue to next format
                    continue;
                }
            }

            // If none of the above formats work, log the error
            Log::error('Date conversion error: Unable to parse date in any expected format - Date: '.$date.' - Company format: '.company()->date_format);

            return null;

        } catch (\Exception $e) {
            Log::error('Date conversion error: '.$e->getMessage().' - Date: '.$date);

            return null;
        }
    }

    /**
     * Generate Meeting Link
     */
    public function generateMeetingLink(Request $request)
    {
        Log::info('Generate Meeting Link invoked', [
            'followup_id' => $request->followup_id,
            'user_id' => auth()->id(),
            'timestamp' => now(),
        ]);

        $followUpId = $request->followup_id;
        $followUp = DealFollowUp::find($followUpId);

        Log::info('Follow-up found', [
            'followup_id' => $followUpId,
            'followup_exists' => $followUp ? true : false,
            'followup_location' => $followUp ? $followUp->location : null,
        ]);

        if (! $followUp) {
            Log::error('Follow-up not found', ['followupId' => $followUpId]);

            return Reply::error('Follow-up not found');
        }

        $this->editPermission = user()->permission('edit_lead_follow_up');
        // The deal's own agent gets the "link failed" alert, so they may retry the link
        // on any meeting of their deal, even one someone else booked.
        abort_403(! ($this->editPermission == 'all'
            || ($this->editPermission == 'added' && \App\Services\Visibility\FollowUpAccess::ownsOrManages($followUp, user()))
            || $this->isResponsibleAgentForFollowUp($followUp, (int) user()->id)));

        try {
            Log::info('Calling triggerFollowUpAutomation', [
                'followup_id' => $followUp->id,
                'deal_id' => $followUp->deal_id,
                'location' => $followUp->location,
            ]);

            $meetingResponse = $this->triggerFollowUpAutomation($followUp);

            Log::info('triggerFollowUpAutomation response', [
                'response' => $meetingResponse,
            ]);

            $meetingLink = $meetingResponse['meeting_link'] ?? null;

            app(CalendarSyncDispatcher::class)->scheduleSync($followUp->fresh());

            return Reply::successWithData('Meeting link generated successfully', ['meeting_link' => $meetingLink]);
        } catch (\Exception $e) {
            Log::error('Error in generateMeetingLink', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Send notification to responsible agent
            $this->notifyAgentOfMeetingLinkFailure($followUp, $e->getMessage());

            return Reply::error($e->getMessage());
        }
    }

    /**
     * Who is alerted when a meeting link fails: the deal's agent, else the lead's
     * owner, else the deal watcher, else the follow-up's creator. That person may
     * also ask for the link again, so the alert always has a way to be resolved.
     */
    private function meetingLinkAlertRecipientId(DealFollowUp $followUp): ?int
    {
        $deal = $followUp->deal;
        $leadId = $followUp->lead_id ?: $deal?->lead_id;

        $candidates = [
            $deal?->agent_id ? \App\Models\LeadAgent::query()->whereKey($deal->agent_id)->value('user_id') : null,
            $leadId ? Lead::query()->whereKey($leadId)->value('lead_owner') : null,
            // Same first watcher the deal page shows (active, by name), so the
            // alerted watcher is the one who sees Generate link.
            $deal?->dealWatchers()
                ->withoutGlobalScope(ActiveScope::class)
                ->where('users.status', '!=', 'deactive')
                ->orderBy('users.name')
                ->orderBy('users.id')
                ->value('users.id'),
            $followUp->added_by,
        ];

        foreach ($candidates as $userId) {
            if ($userId && \App\Models\User::query()->whereKey($userId)->exists()) {
                return (int) $userId;
            }
        }

        return null;
    }

    private function isResponsibleAgentForFollowUp(DealFollowUp $followUp, int $userId): bool
    {
        return $this->meetingLinkAlertRecipientId($followUp) === $userId;
    }

    /**
     * Notify the alert recipient when meeting link generation fails
     */
    private function notifyAgentOfMeetingLinkFailure(DealFollowUp $followUp, string $errorMessage)
    {
        try {
            $recipientId = $this->meetingLinkAlertRecipientId($followUp);
            $agent = $recipientId ? \App\Models\User::find($recipientId) : null;

            if ($agent) {
                $agent->notify(new MeetingLinkGenerationFailed($followUp, $agent, $errorMessage));

                Log::info('Meeting link generation failure notification sent to agent', [
                    'follow_up_id' => $followUp->id,
                    'deal_id' => $followUp->deal_id,
                    'agent_id' => $agent->id,
                    'agent_email' => $agent->email,
                ]);
            } else {
                Log::warning('No agent found to notify about meeting link generation failure', [
                    'follow_up_id' => $followUp->id,
                    'deal_id' => $followUp->deal_id,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send meeting link generation failure notification', [
                'follow_up_id' => $followUp->id,
                'deal_id' => $followUp->deal_id,
                'error' => $e->getMessage(),
            ]);

        }
    }
}
