<?php

namespace App\Http\Controllers;

use App\DataTables\DealsDataTable;
use App\DataTables\LeadContactDataTable;
use App\DataTables\LeadNotesDataTable;
use App\Email\EmailFeature;
use App\Enums\LeadTemperature;
use App\Enums\PreferredContactTime;
use App\Enums\Salutation;
use App\Exports\LeadExport;
use App\Helper\Files;
use App\Helper\Reply;
use App\Http\Requests\Admin\Employee\ImportProcessRequest;
use App\Http\Requests\Admin\Employee\ImportRequest;
use App\Http\Requests\Lead\PatchRequest;
use App\Http\Requests\Lead\StoreRequest;
use App\Http\Requests\Lead\UpdateRequest;
use App\Imports\LeadImport;
use App\Jobs\ImportLeadJob;
use App\Models\CrmEvent;
use App\Models\CustomField;
use App\Models\CustomFieldCategory;
use App\Models\CustomFieldGroup;
use App\Models\Deal;
use App\Models\DealExpose;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Models\LeadContactSla;
use App\Models\LeadAgent;
use App\Models\LeadCategory;
use App\Models\LeadCustomForm;
use App\Models\LeadLifecycleStatus;
use App\Models\LeadNote;
use App\Models\LeadOrigin;
use App\Models\LeadPipeline;
use App\Models\LeadProduct;
use App\Models\LeadSavedView;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\SallyMeetingInsight;
use App\Models\User;
use App\Services\AgentWorkspace\ContactDeals;
use App\Services\DealAgentAssignmentService;
use App\Services\LeadCoreFieldsService;
use App\Services\LeadFilterFacetsService;
use App\Services\LeadQualificationService;
use App\Services\LeadContactSlaService;
use App\Services\LeadService;
use App\Services\PermissionService;
use App\Services\SallyMeetingInsightService;
use App\Services\SallySuggestionLogService;
use App\Services\Visibility\FollowUpAccess;
use App\Support\FeatureFlags;
use App\Services\FinancialAssessment\LeadFinancialAccess;
use App\Services\FinancialAssessment\LeadFinancialFilters;
use App\Support\LeadExportFields;
use App\Support\TaskPresenter;
use App\Traits\ImportExcel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Inertia\Inertia;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;

class LeadContactController extends AccountBaseController
{
    use \App\Traits\DealFormDataTrait;
    use \App\Traits\LeadFormDataTrait;
    use ImportExcel;

    protected $leadService;

    protected LeadCoreFieldsService $coreFieldsService;

    public function __construct(LeadService $leadService, LeadCoreFieldsService $coreFieldsService)
    {
        parent::__construct();
        $this->leadService = $leadService;
        $this->coreFieldsService = $coreFieldsService;
        $this->pageTitle = 'modules.leadContact.leadContacts';
        $this->middleware(function ($request, $next) {
            if (! in_array('leads', user_modules())) {
                if ($request->ajax() || $request->header('X-Inertia')) {
                    return redirect()->back()->with('error', __('messages.permissionDenied'));
                }
                abort(403);
            }

            return $next($request);
        });
    }

    public function index(LeadContactDataTable $dataTable, Request $request)
    {
        $this->destroySession();
        $this->viewLeadPermission = $viewPermission = user()->permission('view_lead');

        if (! in_array($viewPermission, ['all', 'added', 'owned', 'both'])) {

            return redirect()->back()->with('error', __('messages.permissionDenied'));

        }

        // Mine / Team / All pills (crm.record-scope-pills): resolves the pill this page opens
        // on and merges it into the request, so the list and its counts filter by it.
        $recordScope = \App\Services\Visibility\RecordScope::forPage(
            $request, user(), \App\Services\Visibility\Entity::Leads
        );

        // Use LeadService for optimized data fetching
        $leads = $this->leadService->getPaginatedLeads($request, $dataTable);

        // S2: Index no longer ships leadContacts / stages / custom field definitions.
        // SaveLeadModal (M2) and ChangeToClient fetch defs via form-data API.
        // Keep leadLifecycleStatuses for the inline status cell.
        $props = [
            'pageTitle' => 'Lead Contacts',
            'filters' => LeadService::filtersFromRequest($request),
            // Shows the Available now column and the financial export columns.
            'canViewFinancials' => LeadFinancialFilters::enabled(),
            'recordScope' => $recordScope,
            'leads' => [
                'data' => $leads->items(),
                'current_page' => $leads->currentPage(),
                'last_page' => $leads->lastPage(),
                'per_page' => $leads->perPage(),
                'total' => $leads->total(),
                'from' => $leads->firstItem(),
                'to' => $leads->lastItem(),
            ],
            'leadLifecycleStatuses' => LeadLifecycleStatus::query()
                ->orderBy('sort_order')
                ->get(['id', 'key', 'label', 'label_color']),
            // The contact clock of each row, with what the button next to it does per method. The
            // clocks are deferred (they are not needed to paint the rows); the mapping is tiny.
            'contactSlas' => Inertia::defer(fn () => $this->contactSlasFor($leads->items()), 'contactSlas'),
            'contactCtaActions' => \App\Support\ContactCtaActions::forCompany(),
            'contactSlaEnabled' => LeadContactSlaService::enabled(),
            // Toolbar "Due this week" pill + the Schedule-next-step meeting
            // modal — neither blocks first paint, so both are deferred.
            'nextActionDueThisWeekCount' => Inertia::defer(
                fn () => $this->leadService->countNextActionBucket($request, 'week')
            ),
            // Header stats line — same filtered/permission-scoped counts as
            // the toolbar pill, just two more buckets.
            'nextActionOverdueCount' => Inertia::defer(
                fn () => $this->leadService->countNextActionBucket($request, 'overdue')
            ),
            'hotLeadsCount' => Inertia::defer(
                fn () => $this->leadService->countByTemperature($request, LeadTemperature::Hot->value)
            ),
            'meetingTypes' => Inertia::defer(
                fn () => \App\Models\MeetingType::where('company_id', company()->id)->get(['id', 'name'])
            ),
            // Next Action click-through: TaskDetailModal's status dropdown.
            'taskBoardColumns' => Inertia::defer(
                fn () => \App\Models\TaskboardColumn::orderBy('priority')->get()
            ),
            'taskCategories' => Inertia::defer(
                fn () => \App\Models\TaskCategory::all(),
                'taskMeta'
            ),
            'preferredContactTimes' => Inertia::defer(
                fn () => collect(PreferredContactTime::cases())->map(
                    fn (PreferredContactTime $time) => [
                        'value' => $time->value,
                        'label' => $time->label(),
                    ]
                )->values()->all()
            ),
        ];

        // Filter modal chrome — only the v2 filter UI consumes these, and the
        // facet counts are several GROUP BY queries, so skip them when it is off.
        // Line-type and certainty choices for the financial filters (the filter modal hides them without it).
        if (LeadFinancialFilters::enabled()) {
            $props['financialFilterOptions'] = Inertia::defer(
                fn () => app(LeadFinancialFilters::class)->options((int) company()->id),
                'filters'
            );
        }

        if (FeatureFlags::enabled('crm.leads-filter-v2')) {
            $props['filterFacets'] = Inertia::defer(
                fn () => app(LeadFilterFacetsService::class)->facets()
            );
            $props['savedViews'] = Inertia::defer(fn () => $this->savedViewsForUser());
        }

        // Last contacted per row (call / email / WhatsApp events), keyed by lead id, for the Last contacted
        // column's 14-day strip. Deferred: the rows paint without it. Absent while crm.lead-last-contacted is off.
        if (\App\Services\LeadLastContactService::enabled()) {
            $props['lastContacts'] = Inertia::defer(
                fn () => app(\App\Services\LeadLastContactService::class)
                    ->forLeads(collect($leads->items())->pluck('id')->map(fn ($id) => (int) $id)->all()),
                'lastContacts'
            );
        }

        return Inertia::render('Leads/Index', $props);
    }

    /**
     * People: the agent workspace's lead list. Runs on the Leads index's own
     * query (permission scope, filters, next-action buckets), opening sorted
     * by next action like the design. The page itself only needs the rows;
     * the counts, the per-row deals and last touch, and the filter modal's
     * support data arrive deferred so the list paints first.
     */
    public function agentIndex(Request $request, ContactDeals $contactDeals)
    {
        $viewPermission = user()->permission('view_lead');
        // A bookmarkable page: a denial is a 403, not a redirect back (which
        // has nowhere to go without a referrer).
        abort_unless(in_array($viewPermission, ['all', 'added', 'owned', 'both']), 403);

        $request->merge([
            'sort_by' => $request->input('sort_by', 'next_action'),
            'sort_direction' => $request->input('sort_direction', 'asc'),
            'per_page' => min(100, max(10, (int) $request->input('per_page', 25))),
        ]);

        $leads = $this->leadService->getPaginatedLeads($request);

        // Counts ignore the next-action chip itself, so picking one never
        // changes the numbers on the others.
        $countRequest = Request::create('/', 'GET', $request->except(['next_action', 'page']));

        $props = [
            'pageTitle' => __('pages.agent_workspace.people.title'),
            'userId' => (int) user()->id,
            // 'all' sees everyone, so the default view is "All leads"; anyone
            // narrower already only sees their own.
            'scope' => $viewPermission === 'all' ? 'all' : 'mine',
            'filters' => LeadService::filtersFromRequest($request),
            'leads' => [
                'data' => $leads->items(),
                'current_page' => $leads->currentPage(),
                'last_page' => $leads->lastPage(),
                'per_page' => $leads->perPage(),
                'total' => $leads->total(),
                'from' => $leads->firstItem(),
                'to' => $leads->lastItem(),
            ],
            'leadLifecycleStatuses' => LeadLifecycleStatus::query()
                ->orderBy('sort_order')
                ->get(['id', 'key', 'label', 'label_color']),
            'counts' => Inertia::defer(fn () => [
                'all' => $this->leadService->countMatching($countRequest),
                'overdue' => $this->leadService->countNextActionBucket($countRequest, 'overdue'),
                'today' => $this->leadService->countNextActionBucket($countRequest, 'today'),
                'week' => $this->leadService->countNextActionBucket($countRequest, 'week'),
                'none' => $this->leadService->countNextActionBucket($countRequest, 'none'),
            ], 'counts'),
            // Keyed by lead id: open deals, and the latest CRM event on the
            // person (the contact page's Last touches stream).
            'rowExtras' => Inertia::defer(function () use ($leads, $contactDeals) {
                $ids = collect($leads->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
                $deals = $contactDeals->openForLeads($ids, user());
                $touches = $ids === [] ? collect() : CrmEvent::query()
                    ->where('model_type', Lead::class)
                    ->whereIn('model_id', $ids)
                    ->selectRaw('model_id, MAX(occurred_at) as last_at')
                    ->groupBy('model_id')
                    ->pluck('last_at', 'model_id');

                return collect($ids)->mapWithKeys(fn (int $id) => [
                    $id => [
                        'deals' => $deals[$id] ?? [],
                        'last_touch_at' => isset($touches[$id])
                            ? \Carbon\Carbon::parse($touches[$id], config('app.timezone'))->toIso8601String()
                            : null,
                    ],
                ])->all();
            }, 'extras'),
            // Behind a row's next action: its task opens in the task modal, which needs these.
            'taskBoardColumns' => Inertia::defer(
                fn () => \App\Models\TaskboardColumn::orderBy('priority')->get(['id', 'slug', 'column_name', 'label_color', 'priority']),
                'actions'
            ),
            'taskCategories' => Inertia::defer(fn () => \App\Models\TaskCategory::allCategories(), 'actions'),
            'preferredContactTimes' => Inertia::defer(
                fn () => collect(PreferredContactTime::cases())->map(
                    fn (PreferredContactTime $time) => [
                        'value' => $time->value,
                        'label' => $time->label(),
                    ]
                )->values()->all(),
                'filters'
            ),
        ];

        if (LeadFinancialFilters::enabled()) {
            $props['financialFilterOptions'] = Inertia::defer(
                fn () => app(LeadFinancialFilters::class)->options((int) company()->id),
                'filters'
            );
        }

        if (FeatureFlags::enabled('crm.leads-filter-v2')) {
            $props['filterFacets'] = Inertia::defer(fn () => app(LeadFilterFacetsService::class)->facets(), 'filters');
            $props['savedViews'] = Inertia::defer(fn () => $this->savedViewsForUser(), 'filters');
        }

        return Inertia::render('AgentWorkspace/People', $props);
    }

    /**
     * The contact clock of each lead on the page, keyed by lead id (leads without one are left out).
     *
     * @param  iterable<mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function contactSlasFor(iterable $rows): array
    {
        $ids = collect($rows)->map(fn ($row) => (int) data_get($row, 'id'))->filter()->all();

        return app(LeadContactSlaService::class)->safely(
            fn () => app(LeadContactSlaService::class)->currentForMany($ids)
        ) ?? [];
    }

    /**
     * Saved filter views the current user may open: their own plus team-shared.
     *
     * @return array<int, array<string, mixed>>
     */
    private function savedViewsForUser(): array
    {
        $userId = (int) user()->id;
        $isAdmin = LeadSavedView::viewerIsAdmin();

        return LeadSavedView::query()
            ->visibleTo($userId)
            ->with('owner:id,name')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (LeadSavedView $view) => $view->presentFor($userId, $isAdmin))
            ->all();
    }

    public function show($id, Request $request)
    {
        $props = $this->showProps($id, $request);

        return is_array($props) ? Inertia::render('Leads/Show', $props) : $props;
    }

    /**
     * Deferred props the agent workspace's contact page never reads. Inertia
     * fetches every deferred group a response lists, so these are left out
     * rather than loaded and ignored (leadContacts alone is every lead).
     */
    public const AGENT_CONTACT_UNUSED_PROPS = [
        'lastContact',
        'utmTouches',
        'leadEntries',
        'contactSla',
        'callSummary',
        'dealFileFields',
        'taskLabels',
        'projects',
        'stages',
        'nonActiveLeadAgents',
        'leadContacts',
        'dealCustomFields',
        'dealCustomFieldCategories',
        'pipelineCustomFieldCategoryIdsByPipeline',
    ];

    /**
     * The agent workspace's contact page (/agent/people/{id}) in its lead
     * state. Same access check and the same props as show(), so both pages
     * run on one payload; only the deferred groups the agent page doesn't
     * use are dropped.
     */
    public function agentShow($id, Request $request, ContactDeals $contactDeals)
    {
        // Only qualified leads have deals, and once one exists the page is
        // about the deal: open on the first deal the viewer may see (open
        // deals first). The deal page runs its own access check.
        // "+ New deal" on a deal page comes here with ?new_deal=1 to open the
        // create-deal form on the person, so that one request stays.
        $deals = $contactDeals->forLead((int) $id, user());
        if ($deals !== [] && ! $request->boolean('new_deal')) {
            return redirect()->route('agent.people.deal', ['lead' => (int) $id, 'deal' => $deals[0]['id']]);
        }

        $props = $this->showProps($id, $request);
        if (! is_array($props)) {
            return $props;
        }

        return Inertia::render('AgentWorkspace/Contact', Arr::except($props, self::AGENT_CONTACT_UNUSED_PROPS));
    }

    /**
     * The lead page's props: the shell plus the deferred groups. Returns a
     * redirect instead when an Inertia request has no access to the lead
     * (a plain request without access gets a 403).
     *
     * @return array<string, mixed>|RedirectResponse
     */
    protected function showProps($id, Request $request): array|RedirectResponse
    {
        // Shell vs deferred prop matrix: docs/inertia-react-performance-checklist.md (Task C1).
        // Deferred keys use Inertia::defer (Task C2).

        $this->leadContact = Lead::with([
            'leadOwner',
            'addedBy',
            'leadSource:id,type',
            'category:id,category_name',
            'categories:id,category_name',
            'client:id,name,email',
            'currency:id,currency_name,currency_symbol,currency_code',
            'marketing',
            'lifecycleStatus:id,key,label,label_color,sort_order',
            'referredByAgent.user:id,name',
            'activeQualification.answers',
            'activeQualification.agent:id,name,image',
            'leadFlightItineraries',
            'contactMethods',
        ])->findOrFail($id)->withCustomFields();

        $this->coreFieldsService->mergeOntoLead($this->leadContact);

        // Ensure enum values are available for frontend
        $this->leadContact->salutation_value = $this->leadContact->salutation instanceof \App\Enums\Salutation ? $this->leadContact->salutation->value : $this->leadContact->salutation;
        $this->leadContact->gender_value = $this->leadContact->gender instanceof \App\Enums\Gender ? $this->leadContact->gender->value : $this->leadContact->gender;
        $this->leadContact->exposePreferredContactTimesForFrontend();

        $leadRules = [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ];

        $access = PermissionService::checkAccess(user(), 'view_lead', $this->leadContact, $leadRules);

        \Log::info('Checking Lead Contact Access for user ID: '.user()->id.' on Lead ID: '.$id);
        if (! $access['canAccess']) {
            \Log::info('Lead Contact Access Denied for user ID: '.user()->id);
            if ($request->ajax() || $request->header('X-Inertia')) {
                \Log::info('Lead Contact Access Denied for user ID: '.user()->id);

                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            \Log::info('Lead Contact Access Denied for user ID: '.user()->id);
            abort(403);
        }
        \Log::info('Lead Contact Access Granted for user ID: '.user()->id);
        $this->pageTitle = $this->leadContact->client_name_salutation;

        $this->leadFormFields = LeadCustomForm::with('customField')->where('status', 'active')->where('custom_fields_id', '!=', 'null')->get();
        $this->leadId = $id;

        // C1 shell form metadata only — deferred form keys load via Inertia::defer below.
        $formData = $this->getLeadShowShellFormData();

        $this->categories = $formData['categories'];
        $this->sources = $formData['sources'];
        $this->employees = $formData['employees'];
        $this->customFieldCategories = $formData['customFieldCategories'];
        $this->fields = $formData['customFields'];

        $this->editLeadPermission = user()->permission('edit_lead');
        $this->deleteLeadPermission = user()->permission('delete_lead');

        $tab = request('tab');

        // This route always renders the Inertia SPA page below — a plain
        // browser reload/re-entered URL is indistinguishable from a "genuine
        // legacy" request (neither sends the X-Inertia header), so a check
        // like `if (!$isInertiaRequest)` here would incorrectly divert every
        // reload of a deep-linked `?tab=notes`/`?tab=deal` URL to the old
        // Blade/DataTable partial instead of the SPA. Nothing in the current
        // frontend calls notes()/deals() directly (all links/visits go
        // through Inertia), so this never needs to branch away from the
        // Inertia response.
        switch ($tab) {
            case 'marketing':
                // Load marketing data for the lead contact
                $this->leadContact = $this->leadContact->load('marketing');
                $this->view = 'lead-contact.ajax.marketing';
                break;
            default:
                $this->view = 'lead-contact.ajax.profile';
                break;
        }

        $this->activeTab = $tab ?: 'profile';

        // Shell: deals for header/summary + schedule-meeting picker + itinerary tab
        $deals = Deal::where('lead_id', $id)
            ->with([
                'leadAgent.user',
                'leadStage:id,name,label_color',
                'pipeline:id,name',
                'category:id,category_name',
                'currency',
                'leadFlightItineraries',
                // Deal cards in the Deals tab lead on package + pipeline, so
                // the package names have to travel with the shell payload.
                'packages:id,name',
            ])
            ->withCount('products')
            ->get();

        // One query for every listed deal's custom field values instead of
        // one per deal (CustomFieldsTrait::loadCustomFieldsDataBatch()) —
        // primes each instance's cache before the map() below reads it.
        Deal::primeCustomFieldsDataBatch($deals->all());

        $deals = $deals->map(function ($deal) {
            $dealWithFields = $deal->withCustomFields();
            $customFieldsData = $dealWithFields->getCustomFieldsData();
            $dealArray = $deal->toArray();
            $dealArray['custom_fields_data'] = $customFieldsData;

            return $dealArray;
        });

        $dealPermissions = [
            'add_deals' => user()->permission('add_deals'),
            'view_deals' => user()->permission('view_deals'),
            'edit_deals' => user()->permission('edit_deals'),
            'delete_deals' => user()->permission('delete_deals'),
        ];

        $notePermissions = [
            'add_lead_note' => user()->permission('add_lead_note'),
            'view_lead_note' => user()->permission('view_lead_note'),
            'edit_lead_note' => user()->permission('edit_lead_note'),
            'delete_lead_note' => user()->permission('delete_lead_note'),
        ];

        $taskPermissions = [
            'add_tasks' => user()->permission('add_tasks'),
            'edit_tasks' => user()->permission('edit_tasks'),
            'delete_tasks' => user()->permission('delete_tasks'),
            'view_tasks' => user()->permission('view_tasks'),
            'change_status' => user()->permission('change_status'),
            'add_task_comments' => user()->permission('add_task_comments'),
            'delete_task_comments' => user()->permission('delete_task_comments'),
        ];

        $meetingTypes = \App\Models\MeetingType::where('company_id', company()->id)
            ->select('id', 'name', 'color')
            ->get();

        $followUpPermissions = [
            'view_lead_follow_up' => user()->permission('view_lead_follow_up'),
            'add_lead_follow_up' => user()->permission('add_lead_follow_up'),
            'edit_lead_follow_up' => user()->permission('edit_lead_follow_up'),
            'delete_lead_follow_up' => user()->permission('delete_lead_follow_up'),
        ];

        $qualificationPermissions = [
            'view_lead' => user()->permission('view_lead'),
            'edit_lead' => user()->permission('edit_lead'),
        ];

        // The lead's Exposes tab is a read-only rollup of exposes attached to
        // this lead's deals — an expose is created on a deal, never here. So
        // unlike the deal view (where the tab is always available, because it
        // is where the first expose gets added), the lead tab only earns its
        // place once at least one expose actually exists.
        $proposalViewPermission = user()->permission('view_lead_proposals');
        $hasLeadExposes = FeatureFlags::enabled(DealExposeController::FEATURE_FLAG)
            && in_array($proposalViewPermission, ['all', 'added'], true)
            && DealExpose::where('company_id', user()->company_id)
                ->where('lead_id', (int) $id)
                ->when($proposalViewPermission === 'added', fn ($query) => $query->where('added_by', user()->id))
                ->exists();

        $leadId = (int) $id;
        $leadContact = $this->leadContact;

        return array_merge($formData, [
            'lead' => $leadContact,
            'fields' => $formData['customFields'],
            'editLeadPermission' => $this->editLeadPermission,
            'deleteLeadPermission' => $this->deleteLeadPermission,
            'deals' => $deals,
            'dealPermissions' => $dealPermissions,
            'hasLeadExposes' => $hasLeadExposes,
            'notePermissions' => $notePermissions,
            'taskPermissions' => $taskPermissions,
            // Legacy TasksTab reads `permissions`
            'permissions' => $taskPermissions,
            // What the viewer may do with this lead's financial assessment (all false while the feature is off).
            'financialAccess' => LeadFinancialAccess::forLead(user(), $leadContact),
            'meetingTypes' => $meetingTypes,
            'followUpPermissions' => $followUpPermissions,
            'qualificationPermissions' => $qualificationPermissions,
            // Small lookup table; needed for the lifecycle banner's reactivate action.
            'leadLifecycleStatuses' => LeadLifecycleStatus::query()
                ->orderBy('sort_order')
                ->get(['id', 'key', 'label', 'label_color']),
            'leadAiSummary' => \App\Support\FeatureFlags::enabled('crm.lead-ai-summary')
                ? app(\App\Services\EntitySummary\LeadSummaryService::class)->getCached($leadContact)
                : null,
            // CRM Email Quick action (E-25): null when flag off or not allowlisted.
            'emailQuickAction' => EmailFeature::quickActionFor(user()),

            // Synchronous so the qualification workspace paints without an extra
            // round-trip — `activeQualification.answers` is already eager-loaded above.
            'leadQualification' => \App\Support\FeatureFlags::enabled('crm.lead-qualification-tab')
                ? app(LeadQualificationService::class)->resolveWorkspaceForLead($leadContact)
                : null,

            // ---- C1 deferred (queries run only when Inertia resolves these) ----
            // Each key carries a named group. Inertia resolves one group per request,
            // so a slow or throwing closure can no longer stall every other tab —
            // the same failure documented in DealController::show().
            // Full UTM history (newest first) for the Marketing tab; lead_marketing keeps only the first touch.
            'utmTouches' => Inertia::defer(
                fn () => $leadContact->utmTouches()->reorder('id', 'desc')->get(),
                'marketing'
            ),
            // Last contacted (30-day rhythm, last outreach, their last reply). Null while crm.lead-last-contacted is off.
            'lastContact' => \App\Services\LeadLastContactService::enabled()
                ? Inertia::defer(
                    fn () => app(\App\Services\LeadLastContactService::class)->forLead((int) $leadContact->id),
                    'lastContact'
                )
                : null,
            // Relationship managers (RMs) of this lead: same access as the owner. Empty when the feature is off.
            'relationshipManagers' => Inertia::defer(
                fn () => app(\App\Services\Visibility\RecordVisibility::class)->rmEnabled()
                    ? app(\App\Services\LeadRelationshipManagerService::class)->listFor($leadContact)
                        ->map(fn ($row) => app(\App\Services\LeadRelationshipManagerService::class)->present($row))
                        ->values()
                    : [],
                'people'
            ),
            // 'rm' | 'team' when this viewer reaches the lead only through a new grant; drives the header badge.
            'accessVia' => app(\App\Services\Visibility\AccessExplainer::class)->accessViaLead(user(), $leadContact),
            // What this viewer may do with the lead (edit / delete / move owner / via which grant), server-decided.
            // Null while crm.record-access-ui is off: the page then keeps its role-based gates.
            'access' => app(\App\Services\Visibility\RecordAccessPresenter::class)->forLead($leadContact, user()),
            'relationshipManagerPermissions' => [
                'enabled' => app(\App\Services\Visibility\RecordVisibility::class)->rmEnabled(),
                'can_manage' => in_array('admin', user_roles() ?? [], true)
                    || ((int) $leadContact->lead_owner === (int) user()->id)
                    || ! in_array(user()->permission('manage_lead_relationship_managers'), [false, null, 'none'], true),
            ],
            // The contact clock the lead page's timer starts from (the page then polls the JSON route).
            'contactSla' => Inertia::defer(
                fn () => app(\App\Services\LeadContactSlaService::class)->currentFor((int) $leadContact->id),
                'marketing'
            ),
            // Every way this lead came in (newest first), for the Marketing tab's entry history.
            'leadEntries' => Inertia::defer(
                fn () => \App\Models\LeadEntry::query()
                    ->where('lead_id', $leadContact->id)
                    ->orderByDesc('occurred_at')
                    ->orderByDesc('id')
                    ->limit(50)
                    ->with('contactSla')
                    ->get([
                        'id', 'channel_name', 'channel_type', 'channel_path', 'source_entity_type', 'source_label',
                        'is_new_lead', 'occurred_at', 'campaign_label', 'campaign_key', 'utm_source', 'utm_medium', 'form_key',
                    ]),
                'marketing'
            ),
            // Calls tab: count for the tab bar only; the tab loads its rows from
            // lead-contact.calls.index when opened. Null when calls are off.
            'callSummary' => Inertia::defer(function () use ($leadContact) {
                if (! \App\Support\FeatureFlags::enabled('crm.softphone')) {
                    return null;
                }
                $calls = app(\App\Services\CallLog\CallLogService::class);
                $scope = $calls->leadScope($leadContact, user());

                return $calls->summary((int) $leadContact->company_id, [
                    'lead_ids' => $scope['lead_ids'],
                    'deal_ids' => $scope['deal_ids'],
                ]);
            }, 'calls'),
            'notes' => Inertia::defer(function () use ($leadId) {
                $notes = LeadNote::where('lead_id', $leadId)
                    ->with('addedBy')
                    ->orderBy('created_at', 'desc')
                    ->get();

                try {
                    app(\App\Email\FollowUps\FollowUpLinker::class)->decorateSourceUuids($notes);
                } catch (\Throwable) {
                    // Email module unavailable — list still returns.
                }

                return $notes;
            }, 'workspace'),
            // A lead-owned FILE field's value is stored directly on the lead
            // (shared across every deal on that lead) — no per-deal lookup
            // needed, the lead's own custom_fields_data (sent with the shell
            // props above) already has it.
            //
            // The mirror direction (FieldModal's "Show in Lead" on a Deal
            // FILE field): definitions only — each deal's own value is
            // already on that deal's own custom_fields_data, sent with the
            // `deals` shell prop above, so no per-deal value lookup is
            // needed here either.
            'dealFileFields' => Inertia::defer(fn () => CustomField::whereHas('fieldGroup', function ($q) {
                $q->where('model', Deal::CUSTOM_FIELD_MODEL);
            })
                ->where('type', 'file')
                ->where('show_in_lead', true)
                ->get(['id', 'label', 'name', 'type', 'custom_field_category_id']), 'workspace'),
            // Behind crm.tasks-workspace-redesign, eager-load + serialize
            // through the same TaskPresenter the redesigned Tasks workspace
            // uses, so this tab's tasks can open in those modals (checklist/
            // attachments/activity need that shape) — off, the narrower
            // relation set and raw model serialization this tab always used.
            'tasks' => Inertia::defer(function () use ($leadContact) {
                if (FeatureFlags::enabled('crm.tasks-workspace-redesign')) {
                    return $leadContact->tasks()
                        ->with(TaskPresenter::RELATIONS)
                        ->withCount(TaskPresenter::COUNTS)
                        ->orderBy('id', 'desc')
                        ->get()
                        ->map(fn ($task) => TaskPresenter::present($task));
                }

                return $leadContact->tasks()
                    ->with(['users', 'category', 'boardColumn', 'labels', 'deals', 'leads', 'properties'])
                    ->orderBy('id', 'desc')
                    ->get()
                    ->map(fn ($task) => $task->toFrontendArray());
            }, 'workspace'),
            'leadFollowUps' => Inertia::defer(function () use ($leadId) {
                $leadFollowUpsQuery = DealFollowUp::with([
                    'addedBy:id,name,image',
                    'host:id,name,image',
                    'outcomeLoggedBy:id,name,image',
                    'meetingType',
                    'meetingSummary',
                    'deal:id,name,lead_id',
                    'deal.contact:id,client_name,salutation,company_name,client_email,mobile,cell,office',
                    'lead:id,client_name,salutation,company_name,client_email,mobile,cell,office',
                ])
                    ->where('lead_id', $leadId)
                    ->orderBy('next_follow_up_date', 'desc');

                if (user()->permission('view_lead_follow_up') === 'added') {
                    $leadFollowUpsQuery->whereIn('added_by', FollowUpAccess::addedByIds(user()));
                }

                $leadFollowUps = $leadFollowUpsQuery->get();

                // The viewer may see this lead, not necessarily the contact of a
                // deal on its meetings: while a deal is being re-linked its
                // contact can already be another lead. Show that contact
                // without its email address or phone numbers.
                $leadFollowUps->each(function ($f) use ($leadId) {
                    $contact = $f->deal?->contact;
                    if ($contact && (int) $contact->id !== (int) $leadId) {
                        $contact->makeHidden(['client_email', 'mobile', 'cell', 'office']);
                    }
                });

                $allParticipantIds = $leadFollowUps->flatMap(fn ($f) => $f->participants ?? [])->unique()->values();
                $participantUsersMap = $allParticipantIds->isEmpty()
                    ? collect()
                    : User::whereIn('id', $allParticipantIds)->get(['id', 'name', 'image'])->keyBy('id');

                $leadFollowUps->each(function ($f) use ($participantUsersMap) {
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
                    app(\App\Email\FollowUps\FollowUpLinker::class)->decorateSourceUuids($leadFollowUps);
                } catch (\Throwable) {
                    // Email module unavailable — list still returns.
                }

                return $leadFollowUps;
            }, 'workspace'),
            'taskCategories' => Inertia::defer(fn () => \App\Models\TaskCategory::all(), 'taskMeta'),
            'taskLabels' => Inertia::defer(fn () => \App\Models\TaskLabelList::all(), 'taskMeta'),
            'taskBoardColumns' => Inertia::defer(fn () => \App\Models\TaskboardColumn::orderBy('priority')->get(), 'taskMeta'),
            'projects' => Inertia::defer(fn () => \App\Models\Project::all(), 'taskMeta'),
            'leadPipelines' => Inertia::defer(fn () => LeadPipeline::visibleInSystem()->orderBy('default', 'DESC')->get(), 'dealMeta'),
            'leadStages' => Inertia::defer(fn () => PipelineStage::all(), 'dealMeta'),
            'stages' => Inertia::defer(fn () => PipelineStage::all(), 'dealMeta'),
            'leadAgents' => Inertia::defer(fn () => LeadAgent::with('user')->whereHas('user', function ($q) {
                $q->where('status', 'active');
            })->get(), 'formMeta'),
            'nonActiveLeadAgents' => Inertia::defer(fn () => LeadAgent::with('user')->whereHas('user', function ($q) {
                $q->where('status', '!=', 'active');
            })->get(), 'formMeta'),
            'leadContacts' => Inertia::defer(fn () => Lead::allLeads(), 'formMeta'),
            'products' => Inertia::defer(fn () => Product::all(), 'dealMeta'),
            // packagePipeline lets Create Deal filter packages by selected pipeline.
            'packages' => Inertia::defer(
                fn () => \App\Models\Package::with('packagePipeline')->get(),
                'dealMeta',
            ),
            'dealCustomFields' => Inertia::defer(function () {
                $deal = new Deal;
                $groups = $deal->getCustomFieldGroupsWithFields();

                return $groups ? $groups->fields : [];
            }, 'dealMeta'),
            'dealCustomFieldCategories' => Inertia::defer(function () {
                $dealCustomFieldGroup = CustomFieldGroup::where('model', Deal::CUSTOM_FIELD_MODEL)->first();
                if (! $dealCustomFieldGroup) {
                    return collect();
                }

                return CustomFieldCategory::where('custom_field_group_id', $dealCustomFieldGroup->id)
                    ->where('company_id', company()->id)
                    ->orderBy(DB::raw('`order`'), 'asc')
                    ->orderBy('id', 'asc')
                    ->get();
            }, 'dealMeta'),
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
            }, 'dealMeta'),
        ]);
    }

    public function notes()
    {
        $dataTable = new LeadNotesDataTable;
        $viewPermission = user()->permission('view_deals');

        if (! ($viewPermission == 'all' || $viewPermission == 'added' || $viewPermission == 'both')) {
            if (request()->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $tab = request('tab');
        $this->activeTab = $tab ?: 'profile';

        $this->view = 'lead-contact.ajax.notes';

        return $dataTable->render('lead-contact.show', $this->data);
    }

    public function deals()
    {
        $viewPermission = user()->permission('view_deals');

        if (! in_array($viewPermission, ['all', 'added', 'both', 'owned'])) {
            if (request()->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $tab = request('tab');
        $this->pipelines = LeadPipeline::visibleInSystem()->get();

        $defaultPipeline = $this->pipelines->filter(function ($value, $key) {
            return $value->default == 1;
        })->first();

        $this->stages = PipelineStage::where('lead_pipeline_id', $defaultPipeline->id)->get();

        $this->activeTab = $tab ?: 'profile';
        $this->view = 'lead-contact.ajax.deal';
        $dataTable = new DealsDataTable;

        return $dataTable->render('lead-contact.show', $this->data);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(Request $request)
    {
        $this->pageTitle = __('modules.leadContact.createTitle');

        $this->addPermission = user()->permission('add_lead');

        if (! in_array($this->addPermission, ['all', 'added'])) {
            if ($request->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $formData = $this->getLeadFormData();
        $this->employees = $formData['employees'];
        $this->leadAgents = $formData['leadAgents'];
        $this->fields = $formData['customFields'];

        $defaultStatus = LeadStatus::where('default', '1')->first();
        $this->columnId = request('column_id') ?: $defaultStatus->id;

        $this->leadAgentArray = $this->leadAgents->pluck('user_id')->toArray();

        if ((in_array(user()->id, $this->leadAgentArray))) {
            $this->myAgentId = $this->leadAgents->filter(function ($value, $key) {
                return $value->user_id == user()->id;
            })->first()->id;
        }

        $this->sources = $formData['sources'];
        $this->categories = $formData['categories'];
        $this->countries = $formData['countries'];
        $this->customFieldCategories = $formData['customFieldCategories'];
        $this->leadPipelines = $formData['leadPipelines'];
        $this->leadStages = $formData['leadStages'];
        $this->products = $formData['products'];

        // Check if it's an Inertia request
        if ($request->inertia()) {
            return Inertia::render('Leads/Create', array_merge([
                'pageTitle' => $this->pageTitle,
                'fields' => $this->fields ?? [],
            ], $formData));
        }

        $this->view = 'lead-contact.ajax.create';

        if (request()->ajax()) {
            return $this->returnAjax($this->view);
        }

        return view('lead-contact.create', $this->data);
    }

    /**
     * @return array|void
     *
     * @throws \Froiden\RestAPI\Exceptions\RelatedResourceNotFoundException
     */
    public function store(StoreRequest $request)
    {
        Log::info('Create Lead Contact, begins ....');
        $this->addPermission = user()->permission('add_lead');

        if (! in_array($this->addPermission, ['all', 'added'])) {
            if ($request->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $existingUser = User::select('id')
            ->whereHas('roles', function ($q) {
                $q->where('name', 'client');
            })->where('company_id', company()->id)
            ->where('email', $request->client_email)
            ->whereNotNull('email')
            ->first();

        $leadContact = new Lead;
        $leadContact->company_id = company()->id;
        $leadContact->salutation = $request->salutation ?: null;
        $leadContact->gender = $request->gender;
        $leadContact->temperature = $request->temperature;
        if ($request->has('preferred_contact_times') || $request->has('preferred_contact_time')) {
            $leadContact->syncPreferredContactTimes(
                $request->has('preferred_contact_times')
                    ? $request->input('preferred_contact_times', [])
                    : $request->input('preferred_contact_time')
            );
        }
        $leadContact->client_name = $request->client_name;
        $leadContact->client_email = $request->client_email;
        $leadContact->note = trim_editor($request->note);
        $leadContact->source_id = $request->source_id;
        $leadContact->lead_lifecycle_status_id = $request->lead_lifecycle_status_id;
        $leadContact->client_id = $existingUser?->id;
        $leadContact->lead_owner = $request->lead_owner ?: user()?->id;
        $leadContact->company_name = $request->company_name;
        $leadContact->website = $request->website;
        $leadContact->address = $request->address;
        $leadContact->cell = $request->cell;
        $leadContact->office = $request->office;
        $leadContact->city = $request->city;
        $leadContact->state = $request->state;
        $leadContact->country = $request->country;
        $leadContact->postal_code = $request->postal_code;
        // Handle mobile field with country code
        if ($request->has('country_phonecode_mobile') && ! empty($request->country_phonecode_mobile) && ! empty($request->mobile)) {
            // Store phone with country code and country identifier for accurate reloading
            $countryIdentifier = $request->input('country_identifier_mobile');
            $phoneData = [
                'phone' => '+'.$request->country_phonecode_mobile.' '.$request->mobile,
                'country_code' => $request->country_phonecode_mobile,
                'country_identifier' => $countryIdentifier,
            ];
            $leadContact->mobile = json_encode($phoneData);
        } else {
            $leadContact->mobile = is_array($request->mobile) ? json_encode($request->mobile) : $request->mobile;
        }

        if ($request->boolean('create_deal')) {
            Session::put('create_deal_with_lead', true);
            Session::put('deal_name', $request->name);
        }
        Log::info('Create Lead Contact, b4 save');

        $this->coreFieldsService->write($leadContact, $request->only([
            'languages', 'date_of_birth', 'age', 'age_range', 'nationality', 'occupation',
        ]));
        if ($request->has('remind_at')) {
            $leadContact->remind_at = $request->filled('remind_at') ? $request->remind_at : null;
        }
        if ($request->has('reminders')) {
            $leadContact->reminders = $request->input('reminders');
        }
        $leadContact->save();

        // When create_deal is on, scalar category_id is the *deal* category field
        // (shared form name) and must not be written onto the lead.
        $categoryIds = $this->normalizeCategoryIdsFromRequest(
            $request,
            ignoreScalarCategoryId: $request->boolean('create_deal')
        );
        if ($categoryIds !== null) {
            $leadContact->syncCategories($categoryIds);
        }

        app(\App\Services\Reminders\LeadReminderSync::class)->syncFromLead($leadContact->fresh());

        if ($request->boolean('create_deal')) {
            $this->storeDeal($request, $leadContact);
        }

        // To add custom fields data
        if ($request->custom_fields_data) {
            $filtered = $this->coreFieldsService->filterCustomFieldsFromPayload(
                ['custom_fields_data' => $request->custom_fields_data],
                (int) company()->id
            );
            $leadContact->updateCustomFieldData($filtered['custom_fields_data'] ?? []);
            app(\App\Services\LeadAutomationService::class)->process($leadContact, 'custom_field_updated');
        }

        // Log search
        $this->logSearchEntry($leadContact->id, $leadContact->client_name, 'lead-contact.show', 'lead');

        if ($leadContact->client_email) {
            $this->logSearchEntry($leadContact->id, $leadContact->client_name, 'lead-contact.show', 'lead');
        }

        $redirectUrl = urldecode($request->redirect_url);

        if ($request->add_more == 'true') {
            $html = $this->create();

            return Reply::successWithData(__('messages.leadSaved'), ['html' => $html, 'add_more' => true]);
        }

        if ($redirectUrl == '') {
            $redirectUrl = route('lead-contact.index');
        }

        return Reply::successWithData(__('messages.leadSaved'), ['redirectUrl' => $redirectUrl]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id, Request $request)
    {
        $this->leadContact = Lead::with('leadSource', 'category', 'categories')->findOrFail($id)->withCustomFields();
        $this->deal = Deal::where('lead_id', $id)->first();

        $leadRules = [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ];

        $access = PermissionService::checkAccess(user(), 'edit_lead', $this->leadContact, $leadRules);

        if (! $access['canAccess']) {
            if ($request->ajax() || $request->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $formData = $this->getLeadFormData();
        $this->leadAgents = $formData['leadAgents'];
        $this->fields = $formData['customFields'];
        $this->sources = $formData['sources'];
        $this->categories = $formData['categories'];
        $this->countries = $formData['countries'];
        $this->customFieldCategories = $formData['customFieldCategories'];

        // Handle employees specifically for edit to include inactive owner
        $allEmployees = User::allEmployees();
        $activeEmployees = $allEmployees->filter(function ($employee) {
            return $employee->status !== 'deactive';
        });

        $selectedEmployee = $allEmployees->firstWhere('id', $this->leadContact->lead_owner);

        if ($selectedEmployee && $selectedEmployee->status === 'deactive') {
            $this->employees = $activeEmployees->push($selectedEmployee);
        } else {
            $this->employees = $activeEmployees;
        }

        // Update formData with the correct employees list
        $formData['employees'] = $this->employees;

        $this->pageTitle = __('modules.leadContact.updateTitle');

        // Check if it's an Inertia request
        if ($request->inertia()) {
            return Inertia::render('Leads/Create', array_merge([
                'pageTitle' => $this->pageTitle,
                'lead' => $this->leadContact,
                'isEditing' => true,
                'fields' => $this->fields ?? [],
            ], $formData));
        }

        if (request()->ajax()) {
            $html = view('lead-contact.ajax.edit', $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->view = 'lead-contact.ajax.edit';

        return view('lead-contact.create', $this->data);
    }

    /**
     * @return array|void
     *
     * @throws \Froiden\RestAPI\Exceptions\RelatedResourceNotFoundException
     */
    public function update(UpdateRequest $request, $id)
    {
        $leadContact = Lead::findOrFail($id);

        $leadRules = [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ];

        $access = PermissionService::checkAccess(user(), 'edit_lead', $leadContact, $leadRules);

        if (! $access['canAccess']) {
            if ($request->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        $leadContact->salutation = $request->salutation ?: null;
        if ($request->has('gender')) {
            $leadContact->gender = $request->gender;
        }
        if ($request->has('temperature')) {
            $leadContact->temperature = $request->temperature;
        }
        if ($request->has('preferred_contact_times') || $request->has('preferred_contact_time')) {
            $leadContact->syncPreferredContactTimes(
                $request->has('preferred_contact_times')
                    ? $request->input('preferred_contact_times', [])
                    : $request->input('preferred_contact_time')
            );
        }
        $leadContact->client_name = $request->client_name;
        $leadContact->client_email = $request->client_email;
        $leadContact->note = trim_editor($request->note);
        $leadContact->source_id = $request->source_id;
        if ((int) $request->lead_owner !== (int) $leadContact->lead_owner) {
            abort_403(! \App\Services\Visibility\LeadAccess::mayTransferOwnership($leadContact, user(), $request->lead_owner !== null && $request->lead_owner !== '' ? (int) $request->lead_owner : null));
        }
        $leadContact->lead_owner = $request->lead_owner;
        if ($request->has('lead_lifecycle_status_id')) {
            $leadContact->lead_lifecycle_status_id = $request->lead_lifecycle_status_id;
        }
        $leadContact->company_name = $request->company_name;
        $leadContact->website = $request->website;
        $leadContact->address = $request->address;
        $leadContact->cell = $request->cell;
        $leadContact->office = $request->office;
        $leadContact->city = $request->city;
        $leadContact->state = $request->state;
        $leadContact->country = $request->country;
        $leadContact->postal_code = $request->postal_code;
        // Handle mobile field with country code
        if ($request->has('country_phonecode_mobile') && ! empty($request->country_phonecode_mobile) && ! empty($request->mobile)) {
            // Store phone with country code and country identifier for accurate reloading
            $countryIdentifier = $request->input('country_identifier_mobile');
            $phoneData = [
                'phone' => '+'.$request->country_phonecode_mobile.' '.$request->mobile,
                'country_code' => $request->country_phonecode_mobile,
                'country_identifier' => $countryIdentifier,
            ];
            $leadContact->mobile = json_encode($phoneData);
        } else {
            $leadContact->mobile = is_array($request->mobile) ? json_encode($request->mobile) : $request->mobile;
        }
        $this->coreFieldsService->write($leadContact, $request->only([
            'languages', 'date_of_birth', 'age', 'age_range', 'nationality', 'occupation',
        ]));
        if ($request->has('remind_at')) {
            $leadContact->remind_at = $request->filled('remind_at') ? $request->remind_at : null;
        }
        if ($request->has('reminders')) {
            $leadContact->reminders = $request->input('reminders');
        }
        $leadContact->save();

        $categoryIds = $this->normalizeCategoryIdsFromRequest($request);
        if ($categoryIds !== null) {
            $leadContact->syncCategories($categoryIds);
        }

        app(\App\Services\Reminders\LeadReminderSync::class)->syncFromLead($leadContact->fresh());

        $clientCreated = $request->create_client == 'on' ? '1' : '0';
        Deal::where('lead_id', $leadContact->id)->update(['create_client' => $clientCreated]);

        // To add custom fields data
        if ($request->custom_fields_data) {
            $filtered = $this->coreFieldsService->filterCustomFieldsFromPayload(
                ['custom_fields_data' => $request->custom_fields_data],
                (int) company()->id
            );
            $leadContact->updateCustomFieldData($filtered['custom_fields_data'] ?? []);
            app(\App\Services\LeadAutomationService::class)->process($leadContact, 'custom_field_updated');
        }

        return Reply::successWithData(__('messages.leadUpdateSuccess'), ['redirectUrl' => route('lead-contact.index')]);
    }

    /**
     * Partially update the specified lead contact.
     * Allows for quick updates with optional fields.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse|array
     */
    public function patch(PatchRequest $request, $id)
    {
        /** @var Lead $leadContact */
        $leadContact = Lead::findOrFail($id);

        $leadRules = [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ];

        $access = PermissionService::checkAccess(user(), 'edit_lead', $leadContact, $leadRules);

        if (! $access['canAccess']) {

            if ($request->ajax() || $request->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }

            abort(403);
        }

        try {
            // Start database transaction
            \DB::beginTransaction();

            // Update only the fields that are present in the request
            $fieldsToUpdate = $request->validated();

            // Handle basic contact information
            if ($request->has('salutation')) {
                $leadContact->salutation = $request->salutation ?: null;
            }
            if ($request->has('gender')) {
                $leadContact->gender = $request->gender;
            }
            if ($request->has('temperature')) {
                $leadContact->temperature = $request->temperature;
            }
            if (Lead::applyPreferredContactTimesFromRequest($leadContact, $request)) {
                // synced on model; persisted below
            }
            if ($request->has('client_name')) {
                $leadContact->client_name = $request->client_name;
            }
            if ($request->has('client_email')) {
                $leadContact->client_email = $request->client_email;
            }
            if ($request->has('company_name')) {
                $leadContact->company_name = $request->company_name;
            }
            if ($request->has('website')) {
                $leadContact->website = $request->website;
            }

            // Handle address information
            if ($request->has('address')) {
                $leadContact->address = $request->address;
            }
            if ($request->has('city')) {
                $leadContact->city = $request->city;
            }
            if ($request->has('state')) {
                $leadContact->state = $request->state;
            }
            if ($request->has('country')) {
                $leadContact->country = $request->country;
            }
            if ($request->has('postal_code')) {
                $leadContact->postal_code = $request->postal_code;
            }

            // Handle phone numbers
            if ($request->has('cell')) {
                $leadContact->cell = $request->cell;
            }
            if ($request->has('office')) {
                $leadContact->office = $request->office;
            }
            if ($request->has('client_whatsapp')) {
                $leadContact->client_whatsapp = $request->client_whatsapp;
            }
            if ($request->has('client_telegram')) {
                $leadContact->client_telegram = $request->client_telegram;
            }
            if ($request->has('client_instagram')) {
                $leadContact->client_instagram = $request->client_instagram;
            }

            // Handle mobile with special formatting if needed
            if ($request->has('mobile')) {
                if ($request->has('country_phonecode_mobile') && ! empty($request->country_phonecode_mobile) && ! empty($request->mobile)) {
                    $countryIdentifier = $request->input('country_identifier_mobile');
                    $phoneData = [
                        'phone' => '+'.$request->country_phonecode_mobile.' '.$request->mobile,
                        'country_code' => $request->country_phonecode_mobile,
                        'country_identifier' => $countryIdentifier,
                    ];
                    $leadContact->mobile = json_encode($phoneData);
                } else {
                    $leadContact->mobile = is_array($request->mobile) ? json_encode($request->mobile) : $request->mobile;
                }
            }

            // Handle lead-specific information
            if ($request->has('note')) {
                $leadContact->note = trim_editor($request->note);
            }
            if ($request->has('value')) {
                $leadContact->value = $request->value;
            }
            if ($request->has('currency_id')) {
                $leadContact->currency_id = $request->currency_id;
            }
            if ($request->has('next_follow_up')) {
                $leadContact->next_follow_up = $request->next_follow_up;
            }

            // Handle assignment fields
            if ($request->has('agent_id')) {
                $leadContact->agent_id = $request->agent_id;
            }
            if ($request->has('lead_owner')) {
                if ((int) $request->lead_owner !== (int) $leadContact->lead_owner) {
                    abort_403(! \App\Services\Visibility\LeadAccess::mayTransferOwnership($leadContact, user(), $request->lead_owner !== null && $request->lead_owner !== '' ? (int) $request->lead_owner : null));
                }
                $leadContact->lead_owner = $request->lead_owner;
            }
            if ($request->has('added_by')) {
                $leadContact->added_by = $request->added_by;
            }
            // Write-once: LeadObserver::saving() throws if this would overwrite an existing referrer.
            if ($request->has('referred_by_agent_id')) {
                $leadContact->referred_by_agent_id = $request->referred_by_agent_id ?: null;
            }

            // Handle categorization (multi via category_ids; category_id still accepted)
            $categoryIds = $this->normalizeCategoryIdsFromRequest($request);
            if ($categoryIds !== null) {
                // Defer pivot sync until after save so the lead has an id and
                // the scalar category_id is written in the same sync call.
                $leadContact->category_id = $categoryIds[0] ?? null;
            }
            if ($request->has('source_id')) {
                $leadContact->source_id = $request->source_id;
            }
            if ($request->has('status_id')) {
                $leadContact->status_id = $request->status_id;
            }
            if ($request->has('lead_lifecycle_status_id')) {
                $leadContact->lead_lifecycle_status_id = $request->lead_lifecycle_status_id;
            }

            // Marketing engagement flags live on the related lead_marketing row, not on leads itself.
            if ($request->has('has_joined_the_whatsapp_group')) {
                $leadContact->marketing()->updateOrCreate(
                    ['lead_id' => $leadContact->id],
                    ['has_joined_the_whatsapp_group' => $request->boolean('has_joined_the_whatsapp_group')]
                );
            }

            // Handle other fields
            if ($request->has('column_priority')) {
                $leadContact->column_priority = $request->column_priority;
            }
            if ($request->has('total_value')) {
                $leadContact->total_value = $request->total_value;
            }
            if ($request->has('client_id')) {
                $leadContact->client_id = $request->client_id;
            }
            if ($request->has('hash')) {
                $leadContact->hash = $request->hash;
            }

            $this->coreFieldsService->write($leadContact, $request->only([
                'languages', 'date_of_birth', 'age', 'age_range', 'nationality', 'occupation',
            ]));

            // Save the lead contact
            $leadContact->save();

            if ($categoryIds !== null) {
                $leadContact->syncCategories($categoryIds);
            }

            // Handle products relationship
            if ($request->has('products')) {
                // Remove existing products
                LeadProduct::where('lead_id', $leadContact->id)->delete();

                // Add new products
                foreach ($request->products as $productId) {
                    LeadProduct::create([
                        'lead_id' => $leadContact->id,
                        'product_id' => $productId,
                    ]);
                }
            }

            // Handle custom fields
            if ($request->has('custom_fields') || $request->hasFile('custom_fields') || isset($request->allFiles()['custom_fields'])) {
                // Get custom field data - files may be in input or allFiles
                $allInput = $request->all();
                $allFiles = $request->allFiles();

                // Start with input data (for non-file fields)
                $customFieldsData = [];

                // Check if custom_fields contains files (UploadedFile objects)
                if (isset($allInput['custom_fields']) && is_array($allInput['custom_fields'])) {
                    foreach ($allInput['custom_fields'] as $fieldKey => $fieldValue) {
                        if (is_array($fieldValue)) {
                            // Check if it's an array of UploadedFile objects
                            $uploadedFiles = [];
                            foreach ($fieldValue as $item) {
                                if ($item instanceof \Illuminate\Http\UploadedFile) {
                                    $uploadedFiles[] = $item;
                                }
                            }
                            if (! empty($uploadedFiles)) {
                                $customFieldsData[$fieldKey] = $uploadedFiles;
                            } else {
                                // Regular array value
                                $customFieldsData[$fieldKey] = $fieldValue;
                            }
                        } elseif ($fieldValue instanceof \Illuminate\Http\UploadedFile) {
                            // Single file
                            $customFieldsData[$fieldKey] = $fieldValue;
                        } else {
                            // Regular value
                            $customFieldsData[$fieldKey] = $fieldValue;
                        }
                    }
                }

                // Also check allFiles for any files that might be there
                if (isset($allFiles['custom_fields']) && is_array($allFiles['custom_fields'])) {
                    foreach ($allFiles['custom_fields'] as $fieldKey => $fileOrFiles) {
                        if (! isset($customFieldsData[$fieldKey])) {
                            if (is_array($fileOrFiles)) {
                                $uploadedFiles = [];
                                foreach ($fileOrFiles as $file) {
                                    if ($file instanceof \Illuminate\Http\UploadedFile) {
                                        $uploadedFiles[] = $file;
                                    }
                                }
                                if (! empty($uploadedFiles)) {
                                    $customFieldsData[$fieldKey] = $uploadedFiles;
                                }
                            } elseif ($fileOrFiles instanceof \Illuminate\Http\UploadedFile) {
                                $customFieldsData[$fieldKey] = $fileOrFiles;
                            }
                        }
                    }
                }

                if (! empty($customFieldsData)) {
                    $filtered = $this->coreFieldsService->filterCustomFieldsFromPayload(
                        ['custom_fields' => $customFieldsData],
                        (int) company()->id
                    );
                    $leadContact->updateCustomFieldData($filtered['custom_fields'] ?? []);
                    app(\App\Services\LeadAutomationService::class)->process($leadContact, 'custom_field_updated');
                }
            }

            // Handle tags (if your system supports them)
            if ($request->has('tags')) {
                // Assuming you have a tags relationship
                // $leadContact->syncTags($request->tags);
            }

            // Commit transaction
            \DB::commit();

            $leadContact->refresh();
            $this->coreFieldsService->mergeOntoLead($leadContact);

            // Return success response for API calls or redirect for web
            if ($request->ajax() || $request->wantsJson() || $request->header('X-Inertia') || $request->header('X-Requested-With')) {
                // Return only the ID and updated fields to avoid any serialization issues
                // Frontend will merge these into existing state
                $responseData = [
                    'id' => $leadContact->id,
                ];

                // Add only the fields that were in the request
                $allowedFields = [
                    'client_name', 'client_email', 'mobile', 'office', 'cell',
                    'client_whatsapp', 'client_telegram', 'client_instagram',
                    'company_name', 'website', 'address', 'city', 'state', 'country',
                    'postal_code', 'gender', 'temperature', 'preferred_contact_time', 'preferred_contact_times', 'note', 'lead_owner', 'category_id',
                    'category_ids',
                    'source_id', 'agent_id', 'value', 'currency_id', 'salutation',
                    'languages', 'date_of_birth', 'age', 'age_range', 'nationality', 'occupation',
                    'lead_lifecycle_status_id',
                ];

                foreach ($allowedFields as $field) {
                    if ($field === 'category_ids') {
                        continue;
                    }
                    if ($field === 'preferred_contact_times') {
                        if ($request->has('preferred_contact_times') || $request->has('preferred_contact_time')) {
                            $responseData['preferred_contact_times'] = $leadContact->resolvedPreferredContactTimes();
                            $responseData['preferred_contact_time'] = $leadContact->preferred_contact_time?->value
                                ?? $leadContact->preferred_contact_time;
                        }

                        continue;
                    }
                    if ($request->has($field)) {
                        if (in_array($field, ['languages', 'date_of_birth', 'age', 'age_range', 'nationality', 'occupation'], true)) {
                            $responseData[$field] = $this->coreFieldsService->read($leadContact)[$field] ?? null;
                        } else {
                            $responseData[$field] = $leadContact->getAttribute($field);
                        }
                    }
                }

                // Load and include relationship data when relationship IDs are updated
                // This ensures the frontend can immediately display the updated relationship info
                if ($categoryIds !== null || $request->has('category_id') || $request->has('category_ids')) {
                    $leadContact->load(['category:id,category_name', 'categories:id,category_name']);
                    $responseData['category_id'] = $leadContact->category_id;
                    $responseData['category'] = $leadContact->category;
                    $responseData['categories'] = $leadContact->categories;
                    $responseData['category_ids'] = $leadContact->categories->pluck('id')->values()->all();
                }

                if ($request->has('source_id')) {
                    $leadContact->load('leadSource');
                    $responseData['leadSource'] = $leadContact->leadSource;
                    $responseData['lead_source'] = $leadContact->leadSource; // Include both naming conventions
                }

                if ($request->has('lead_owner')) {
                    $leadContact->load('leadOwner');
                    $responseData['lead_owner'] = $leadContact->leadOwner;
                }

                if ($request->has('referred_by_agent_id')) {
                    $leadContact->load('referredByAgent.user:id,name');
                    $responseData['referred_by_agent_id'] = $leadContact->referred_by_agent_id;
                    $responseData['referred_by_agent'] = $leadContact->referredByAgent;
                }

                if ($request->has('lead_lifecycle_status_id')) {
                    $leadContact->load('lifecycleStatus');
                    $responseData['lifecycleStatus'] = $leadContact->lifecycleStatus;
                    $responseData['lead_lifecycle_status'] = $leadContact->lifecycleStatus;
                }

                if ($request->has('has_joined_the_whatsapp_group')) {
                    $leadContact->load('marketing');
                    $responseData['marketing'] = $leadContact->marketing;
                }

                // If custom fields were updated (including file uploads), include the updated custom_fields_data
                if (
                    $request->has('custom_fields')
                    || $request->hasFile('custom_fields')
                    || isset($request->allFiles()['custom_fields'])
                ) {
                    $leadContact->withCustomFields();
                    $responseData['custom_fields_data'] = $leadContact->custom_fields_data;
                }

                // Always refresh the computed display name so the frontend doesn't revert to the
                // stale salutation+name combo it had before the edit.
                if ($request->has('client_name') || $request->has('salutation')) {
                    $responseData['client_name_salutation'] = $leadContact->client_name_salutation;
                    $responseData['salutation_value'] = $leadContact->salutation instanceof \App\Enums\Salutation
                        ? $leadContact->salutation->value
                        : $leadContact->salutation;
                    $responseData['salutation'] = $responseData['salutation_value'];
                }

                return response()->json([
                    'status' => 'success',
                    'data' => [
                        'lead' => $responseData,
                    ],
                ]);
            }

            return Reply::successWithData(__('messages.leadUpdateSuccess'), [
                'lead' => $leadContact->fresh(),
                'redirectUrl' => route('lead-contact.show', $leadContact->id),
            ]);

        } catch (\Exception $e) {
            // Rollback transaction on error
            \DB::rollback();

            // Log the error
            Log::error('Lead patch update failed', [
                'lead_id' => (int) $id,
                'user_id' => user()?->id,
                'fields' => array_keys($request->validated()),
                'exception' => $e::class,
            ]);

            return Reply::error(__('messages.somethingWentWrong'));

        }
    }

    /**
     * Upload / replace the lead contact avatar image.
     */
    public function uploadImage(Request $request, $id)
    {
        $leadContact = Lead::findOrFail($id);

        $access = PermissionService::checkAccess(user(), 'edit_lead', $leadContact, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);

        if (! $access['canAccess']) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => 'fail',
                    'message' => __('messages.permissionDenied'),
                ], 403);
            }

            abort(403);
        }

        $request->validate([
            'image' => 'required|image|mimes:jpg,jpeg,png,gif,webp|max:5120',
        ]);

        try {
            if (! empty($leadContact->image)) {
                Files::deleteFile($leadContact->image, 'lead-avatar');
            }

            $leadContact->image = Files::uploadLocalOrS3(
                $request->file('image'),
                'lead-avatar',
                300,
            );
            $leadContact->save();

            return response()->json([
                'status' => 'success',
                'message' => __('messages.updateSuccess') ?: 'Lead photo updated',
                'data' => [
                    'lead' => [
                        'id' => $leadContact->id,
                        'image' => $leadContact->image,
                        'image_url' => $leadContact->image_url,
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Lead image upload failed: '.$e->getMessage(), [
                'lead_id' => $id,
                'user_id' => user()->id,
            ]);

            return response()->json([
                'status' => 'fail',
                'message' => 'Failed to update lead photo',
            ], 500);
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
        $leadContact = Lead::findOrFail($id);

        $leadRules = [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ];

        $access = PermissionService::checkAccess(user(), 'delete_lead', $leadContact, $leadRules);

        if (! $access['canAccess']) {
            if (request()->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        try {
            DB::transaction(function () use ($leadContact) {
                $leadContact->forceDelete();
            });
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Failed to delete lead contact: '.$e->getMessage());

            return Reply::error(__('messages.deleteFailed') ?: 'Failed to delete contact. Please try again.');
        }

        return Reply::success(__('messages.deleteSuccess'));
    }

    /**
     * Admin-only bulk export of selected / filter-matching leads (CSV or XLSX).
     */
    public function export(Request $request)
    {
        abort_403(! in_array('admin', user_roles() ?? [], true));

        if (user()->permission('view_lead') === 'none') {
            abort(403, __('messages.permissionDenied'));
        }

        $format = (string) $request->input('format', 'xlsx');
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            return response('Invalid export format. Use csv or xlsx.', 422);
        }

        $fields = LeadExportFields::filterRequested((array) $request->input('fields', []));
        if ($fields === []) {
            return response('Select at least one valid field to export.', 422);
        }

        $hasIds = filled($request->input('row_ids'));
        $allMatching = $request->boolean('select_all_matching');
        if ($hasIds === $allMatching) {
            return response(
                $hasIds
                    ? 'Provide either row_ids or select_all_matching, not both.'
                    : 'Select at least one lead.',
                422
            );
        }

        [$rowIds] = $this->resolveBulkLeadIds($request, 'view_lead');

        if ($rowIds === []) {
            return response(__('messages.selectAtleastOne') ?: 'Select at least one lead.', 422);
        }

        if (count($rowIds) > LeadExportFields::MAX_ROWS) {
            return response(
                'Export is limited to '.number_format(LeadExportFields::MAX_ROWS).' leads. Narrow your filters or selection and try again.',
                422
            );
        }

        $filename = 'leads-export-'.now()->format('Y-m-d-H-i-s').'.'.$format;
        $writerType = $format === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX;

        return Excel::download(new LeadExport($rowIds, $fields), $filename, $writerType);
    }

    public function applyQuickAction(Request $request)
    {
        $actionType = $request->action_type ?? 'delete';
        // `resolve_ids` is the first step of a batched run: which leads it covers. Fixed
        // once, because the batches themselves can change which leads match the filters.
        // `for_action` names the action that follows, so the right permission is checked.
        $permissionAction = $actionType === 'resolve_ids' ? $request->input('for_action') : $actionType;
        $permissionName = $permissionAction === 'delete' ? 'delete_lead' : 'edit_lead';

        if (user()->permission($permissionName) === 'none') {
            return Reply::error(__('messages.permissionDenied'));
        }

        // A batched run that stopped early: send what was held back until now. A run that
        // completes sends it with its last batch (`bulk_run_final`).
        if ($actionType === 'finish_bulk_run') {
            if ($request->filled('bulk_run_id')) {
                app(\App\Services\LeadRelationshipManagerService::class)
                    ->finishBulkRun((string) $request->input('bulk_run_id'), user());
            }

            return Reply::success(__('messages.updateSuccess'));
        }

        [$rowIds, $skipped] = $this->resolveBulkLeadIds($request, $permissionName);

        if ($rowIds === []) {
            return Reply::error(
                $skipped > 0
                    ? (__('messages.permissionDenied'))
                    : (__('messages.selectAtleastOne') ?: 'Select at least one lead.')
            );
        }

        switch ($actionType) {
            case 'resolve_ids':
                return Reply::successWithData('', ['ids' => $rowIds, 'skipped_count' => $skipped]);

            case 'bulk_update':
                $fields = $request->input('fields', []);
                if (! is_array($fields) || $fields === []) {
                    return Reply::error(__('messages.updateFail') ?: 'Select at least one field to update.');
                }

                // Leads that already have a referrer keep it (write-once).
                // Counted before the update, and reported separately from the
                // permission skips so the summary can name each reason.
                $referrerKept = in_array('referred_by_agent_id', $fields, true)
                    ? Lead::whereIn('id', $rowIds)->whereNotNull('referred_by_agent_id')->count()
                    : 0;

                $error = $this->applyBulkUpdateFields($request, $rowIds, $fields);
                if ($error !== null) {
                    return Reply::error($error);
                }

                $rmSkipped = $this->bulkRelationshipManagerSkips;

                // These two fields can leave a lead as it was. With any other field in the
                // same update, every lead is written.
                $updated = match (array_values(array_unique($fields))) {
                    ['referred_by_agent_id'] => count($rowIds) - $referrerKept,
                    ['relationship_managers'] => $this->bulkRelationshipManagerChanged,
                    default => count($rowIds),
                };

                return Reply::successWithData(
                    $this->bulkUpdateSuccessMessage($skipped + $referrerKept + array_sum($rmSkipped)),
                    [
                        'summary' => [
                            'updated' => $updated,
                            'skipped' => array_merge([
                                ['count' => $skipped, 'reason' => 'skipped (no access or no longer exist)'],
                                ['count' => $referrerKept, 'reason' => 'kept their existing referrer'],
                            ], $this->bulkRelationshipManagerSkipRows($rmSkipped)),
                        ],
                    ]
                );

            case 'change_category':
            case 'change_source':
            case 'change_owner':
            case 'change_temperature':
            case 'change_lifecycle_status':
            case 'change_whatsapp_group':
                // Legacy single-field actions — still supported by clients that send one field.
                $fieldKey = match ($actionType) {
                    'change_category' => 'category_ids',
                    'change_source' => 'source_id',
                    'change_owner' => 'lead_owner',
                    'change_temperature' => 'temperature',
                    'change_lifecycle_status' => 'lead_lifecycle_status_id',
                    'change_whatsapp_group' => 'has_joined_the_whatsapp_group',
                };
                $error = $this->applyBulkUpdateFields($request, $rowIds, [$fieldKey]);
                if ($error !== null) {
                    return Reply::error($error);
                }

                return Reply::success($this->bulkUpdateSuccessMessage($skipped));

            case 'delete':
                try {
                    app(LeadService::class)->bulkForceDelete($rowIds);
                } catch (\Throwable $e) {
                    Log::error('Bulk lead delete failed', [
                        'lead_ids' => $rowIds,
                        'user_id' => user()?->id,
                        'exception' => $e::class,
                    ]);

                    return Reply::error(__('messages.somethingWentWrong'));
                }

                return Reply::successWithData(
                    $skipped > 0
                        ? ((__('messages.deleteSuccess') ?: 'Deleted successfully.')." ({$skipped} skipped)")
                        : (__('messages.deleteSuccess') ?: 'Deleted successfully.'),
                    [
                        'summary' => [
                            'deleted' => count($rowIds),
                            'skipped' => [
                                ['count' => $skipped, 'reason' => 'skipped (no access or no longer exist)'],
                            ],
                        ],
                    ]
                );

            default:
                return Reply::error(__('messages.updateFail') ?: 'Unknown bulk action.');
        }
    }

    /**
     * @return array{0: list<int>, 1: int} [accessibleIds, skippedCount]
     */
    private function resolveBulkLeadIds(Request $request, string $permissionName): array
    {
        $leadRules = [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ];

        if ($request->boolean('select_all_matching')) {
            $rowIds = $this->leadService->getMatchingLeadIds($request);
        } else {
            $rowIds = array_values(array_filter(array_map(
                'intval',
                explode(',', (string) $request->row_ids)
            )));
        }

        if ($rowIds === []) {
            return [[], 0];
        }

        $accessibleIds = [];
        Lead::query()
            ->whereIn('id', $rowIds)
            ->orderBy('id')
            ->chunkById(500, function ($leads) use ($permissionName, $leadRules, &$accessibleIds) {
                foreach ($leads as $lead) {
                    if (PermissionService::checkAccess(user(), $permissionName, $lead, $leadRules)['canAccess']) {
                        $accessibleIds[] = (int) $lead->id;
                    }
                }
            });

        $skipped = count($rowIds) - count($accessibleIds);

        return [$accessibleIds, $skipped];
    }

    /** Per-reason skip counts of the last bulk relationship-manager run (reported in the summary). */
    private array $bulkRelationshipManagerSkips = [];

    /** Leads whose relationship managers the last bulk update changed. */
    private int $bulkRelationshipManagerChanged = 0;

    /** @return list<int> */
    private function bulkRelationshipManagerIds(Request $request): array
    {
        return array_values(array_unique(array_map('intval', (array) $request->input('relationship_manager_ids', []))));
    }

    /** Null when the bulk RM change may run, else the reason. Refuses outright while its flags are off. */
    private function validateBulkRelationshipManagers(Request $request): ?string
    {
        if (! FeatureFlags::enabled('crm.lead-bulk-relationship-managers')
            || ! app(\App\Services\Visibility\RecordVisibility::class)->rmEnabled()) {
            return __('messages.permissionDenied');
        }

        $mode = (string) $request->input('relationship_manager_mode', 'add');
        $ids = $this->bulkRelationshipManagerIds($request);
        if (! in_array($mode, ['add', 'remove', 'replace'], true) || ($ids === [] && $mode !== 'replace')) {
            return __('pages.agent_teams.bulk_rm_pick');
        }

        $users = User::withoutGlobalScope(\App\Scopes\ActiveScope::class)->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $id) {
            $user = $users->get($id);
            if ($user === null || (int) $user->company_id !== (int) company()->id) {
                return __('pages.agent_teams.err_not_found', ['id' => $id]);
            }
            if ($user->status !== 'active') {
                return __('pages.agent_teams.err_inactive', ['name' => $user->name]);
            }
        }

        return null;
    }

    /** @param array<string,int> $skips */
    private function bulkRelationshipManagerSkipRows(array $skips): array
    {
        $labels = [
            'no_permission' => "you can't manage relationship managers on these",
            'owner' => 'already the lead owner',
            'already' => 'already a relationship manager',
            'not_manager' => "wasn't a relationship manager",
            'refused' => 'could not be added',
        ];

        return array_values(array_map(
            fn ($reason, $count) => ['count' => $count, 'reason' => $labels[$reason] ?? $reason],
            array_keys($skips),
            $skips,
        ));
    }

    /**
     * Apply one or more bulk field updates. Returns an error message or null on success.
     *
     * @param  list<string>  $fields
     * @param  list<int>  $rowIds
     */
    private function applyBulkUpdateFields(Request $request, array $rowIds, array $fields): ?string
    {
        $fields = array_values(array_unique(array_map('strval', $fields)));

        // Relationship managers are validated (flags, mode, people) before any write for the same reason.
        if (in_array('relationship_managers', $fields, true)
            && ($rmError = $this->validateBulkRelationshipManagers($request)) !== null) {
            return $rmError;
        }

        // Checked before any write so a missing origin can't leave the
        // other fields half-applied.
        if (in_array('lead_origin_id', $fields, true)) {
            $originId = $request->input('lead_origin_id');
            if ($originId !== null && $originId !== '' && $originId !== false
                && ! LeadOrigin::whereKey((int) $originId)->exists()) {
                return __('pages.lead_settings.origins.not_found');
            }
        }

        foreach ($fields as $field) {
            switch ($field) {
                case 'category_ids':
                    $categoryIds = $this->normalizeCategoryIdsFromRequest($request);
                    // Legacy bulk payloads send category_id (possibly null to clear).
                    // Empty array is allowed and clears all categories.
                    if ($categoryIds === null) {
                        return __('messages.categoryNotFound');
                    }

                    if ($categoryIds !== []) {
                        $found = LeadCategory::whereIn('id', $categoryIds)->count();
                        if ($found !== count($categoryIds)) {
                            return __('messages.categoryNotFound');
                        }
                    }

                    $leads = Lead::whereIn('id', $rowIds)->get();
                    foreach ($leads as $lead) {
                        $lead->syncCategories($categoryIds);
                    }
                    break;

                case 'source_id':
                    $sourceId = $request->input('source_id');
                    if ($sourceId === '' || $sourceId === false) {
                        $sourceId = null;
                    }
                    if ($sourceId !== null) {
                        $sourceId = (int) $sourceId;
                        if (! LeadSource::whereKey($sourceId)->exists()) {
                            return __('messages.sourceNotFound');
                        }
                    }

                    Lead::whereIn('id', $rowIds)->update(['source_id' => $sourceId]);
                    break;

                case 'lead_origin_id':
                    $originId = $request->input('lead_origin_id');
                    if ($originId === '' || $originId === false) {
                        $originId = null;
                    }
                    if ($originId !== null) {
                        $originId = (int) $originId;
                    }

                    Lead::whereIn('id', $rowIds)->update(['lead_origin_id' => $originId]);
                    break;

                case 'lead_owner':
                    $leadOwner = $request->input('lead_owner');
                    if ($leadOwner === '' || $leadOwner === false) {
                        $leadOwner = null;
                    }
                    if ($leadOwner !== null) {
                        $leadOwner = (int) $leadOwner;
                        if (! User::whereKey($leadOwner)->exists()) {
                            return __('messages.userNotFound');
                        }
                    }

                    $notTransferable = Lead::whereIn('id', $rowIds)->get()
                        ->reject(fn ($row) => \App\Services\Visibility\LeadAccess::mayTransferOwnership($row, user(), $leadOwner));
                    if ($notTransferable->isNotEmpty()) {
                        return __('messages.unAuthorisedUser');
                    }

                    Lead::whereIn('id', $rowIds)->update(['lead_owner' => $leadOwner]);
                    // Bulk update skips model events: keep the owner from also being an RM.
                    app(\App\Services\LeadRelationshipManagerService::class)->dedupeOwnerForLeads($rowIds, $leadOwner);
                    break;

                case 'relationship_managers':
                    $result = app(\App\Services\LeadRelationshipManagerService::class)->bulkApply(
                        $rowIds,
                        $this->bulkRelationshipManagerIds($request),
                        (string) $request->input('relationship_manager_mode', 'add'),
                        user(),
                        runId: $request->filled('bulk_run_id') ? (string) $request->input('bulk_run_id') : null,
                    );
                    $this->bulkRelationshipManagerSkips = $result['skipped'];
                    $this->bulkRelationshipManagerChanged = $result['changed'];
                    if ($request->filled('bulk_run_id') && $request->boolean('bulk_run_final')) {
                        app(\App\Services\LeadRelationshipManagerService::class)
                            ->finishBulkRun((string) $request->input('bulk_run_id'), user());
                    }
                    break;

                case 'temperature':
                    $temperature = $request->input('temperature');
                    if ($temperature === '' || $temperature === false) {
                        $temperature = null;
                    }
                    if ($temperature !== null) {
                        $temperature = (string) $temperature;
                        if (! in_array($temperature, LeadTemperature::values(), true)) {
                            return __('messages.updateFail') ?: 'Invalid temperature.';
                        }
                    }

                    Lead::whereIn('id', $rowIds)->update(['temperature' => $temperature]);
                    break;

                case 'lead_lifecycle_status_id':
                    $statusId = $request->input('lead_lifecycle_status_id');
                    if ($statusId === '' || $statusId === false) {
                        $statusId = null;
                    }
                    if ($statusId !== null) {
                        $statusId = (int) $statusId;
                        $status = LeadLifecycleStatus::whereKey($statusId)
                            ->where('company_id', company()->id)
                            ->first();
                        if (! $status) {
                            return __('messages.updateFail') ?: 'Status not found.';
                        }
                    }

                    Lead::whereIn('id', $rowIds)->update(['lead_lifecycle_status_id' => $statusId]);
                    break;

                case 'added_by':
                    // Admin-only: 'added by' drives the `added` permission
                    // scope, so reassigning it changes who can see the lead.
                    if (! $this->userIsAdmin()) {
                        return __('messages.permissionDenied');
                    }

                    $addedBy = (int) $request->input('added_by');
                    if (! User::whereKey($addedBy)->exists()) {
                        return __('messages.userNotFound');
                    }

                    Lead::whereIn('id', $rowIds)->update(['added_by' => $addedBy]);
                    break;

                case 'referred_by_agent_id':
                    // Admin-only, and write-once: the referrer drives partner
                    // commission attribution (see LeadObserver::saving). Only
                    // leads without one are filled — the whereNull enforces the
                    // same invariant the observer would, which a mass update
                    // bypasses.
                    if (! $this->userIsAdmin()) {
                        return __('messages.permissionDenied');
                    }

                    $referrerId = (int) $request->input('referred_by_agent_id');
                    if (! LeadAgent::whereKey($referrerId)->exists()) {
                        return __('messages.updateFail') ?: 'Selected referrer is invalid.';
                    }

                    Lead::whereIn('id', $rowIds)
                        ->whereNull('referred_by_agent_id')
                        ->update(['referred_by_agent_id' => $referrerId]);
                    break;

                case 'has_joined_the_whatsapp_group':
                    if (! $request->has('has_joined_the_whatsapp_group')) {
                        return __('messages.updateFail') ?: 'WhatsApp group value required.';
                    }

                    $joined = $request->boolean('has_joined_the_whatsapp_group');
                    $leads = Lead::whereIn('id', $rowIds)->get();
                    foreach ($leads as $lead) {
                        $lead->marketing()->updateOrCreate(
                            ['lead_id' => $lead->id],
                            ['has_joined_the_whatsapp_group' => $joined],
                        );
                    }
                    break;

                default:
                    return __('messages.updateFail') ?: 'Unknown bulk field.';
            }
        }

        return null;
    }

    private function userIsAdmin(): bool
    {
        return in_array('admin', user_roles() ?? [], true);
    }

    private function bulkUpdateSuccessMessage(int $skipped): string
    {
        $base = __('messages.updateSuccess') ?: 'Updated successfully.';

        return $skipped > 0 ? "{$base} ({$skipped} skipped)" : $base;
    }

    public function importLead()
    {
        $this->pageTitle = __('app.importExcel').' '.__('app.menu.lead');

        $this->addPermission = user()->permission('add_lead');

        if (! in_array($this->addPermission, ['all', 'added'])) {
            if (request()->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }

        if (request()->ajax()) {
            $html = view('leads.ajax.import', $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->view = 'leads.ajax.import';

        return view('leads.create', $this->data);
    }

    public function importStore(ImportRequest $request)
    {
        $rvalue = $this->importFileProcess($request, LeadImport::class);

        if ($rvalue == 'abort') {
            if ($request->inertia()) {
                return redirect()->back()->with('error', __('messages.abortAction'));
            }
            if ($request->wantsJson()) {
                return response()->json(['error' => __('messages.abortAction')], 422);
            }

            return Reply::error(__('messages.abortAction'));
        }

        if ($request->inertia()) {
            return $this->completeInertiaLeadImportAfterUpload();
        }

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => __('messages.importUploadSuccess'),
            ]);
        }

        // For traditional Ajax requests
        $view = view('leads.ajax.import_progress', $this->data)->render();

        return Reply::successWithData(__('messages.importUploadSuccess'), ['view' => $view]);
    }

    public function importProcess(ImportProcessRequest $request)
    {
        $batch = $this->importJobProcess($request, LeadImport::class, ImportLeadJob::class);

        if ($request->inertia()) {
            return redirect()->back()->with('success', __('messages.importProcessStart'));
        }

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => __('messages.importProcessStart'),
                'batch' => $batch,
            ]);
        }

        return Reply::successWithData(__('messages.importProcessStart'), ['batch' => $batch]);
    }

    /**
     * Traditional import shows a column-mapping step; Inertia posts only the file.
     * Auto-map columns (same rules as the Blade matcher) then queue ImportLeadJob rows.
     */
    private function completeInertiaLeadImportAfterUpload()
    {
        $columnsMapping = $this->buildAutoLeadImportColumnMap();
        $mappedValues = array_filter($columnsMapping, fn ($v) => $v !== null && $v !== '');

        if ($mappedValues === [] || ! in_array('name', $mappedValues, true)) {
            return redirect()->back()->with(
                'error',
                __('messages.requiredColumnsUnmatched', ['columns' => __('modules.lead.clientName')])
            );
        }

        $processRequest = Request::create('/', 'POST', [
            'file' => $this->file,
            'has_heading' => $this->hasHeading,
            'columns' => $columnsMapping,
        ]);

        try {
            $this->importJobProcess($processRequest, LeadImport::class, ImportLeadJob::class);
            $queueName = $this->importClassName ?? 'LeadImport';
            $this->runImportQueueUntilEmpty($queueName, $this->importBatches);

            $batchStatus = $this->assessImportBatches($this->importBatches);

            if ($batchStatus === 'failed') {
                return redirect()->back()->with('error', __('messages.importError'));
            }

            if ($batchStatus === 'pending') {
                return redirect()->back()->with('message', __('messages.importStarted'));
            }
        } catch (\Throwable $e) {
            Log::error('Lead Inertia import failed after upload', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()->back()->with('error', __('messages.somethingWentWrong'));
        }

        return redirect()->back()->with('success', __('messages.importProcessStart'));
    }

    /**
     * @return array<int, string|null> spreadsheet column index => LeadImport field id
     */
    private function buildAutoLeadImportColumnMap(): array
    {
        $fields = LeadImport::fields();
        $sampleRow = $this->importSample[0] ?? [];
        $columns = [];

        $fieldIndexByPosition = 0;

        foreach (array_keys($sampleRow) as $idx) {
            // With headings, never use position-based fall-through: extra data columns or
            // missing heading cells must stay unmapped (null) to avoid shifted field values.
            if ($this->hasHeading) {
                if (! empty($this->heading) && isset($this->heading[$idx])) {
                    $header = mb_strtolower(trim(strip_tags((string) $this->heading[$idx])));
                    $matchedId = null;
                    if ($header !== '') {
                        foreach ($fields as $field) {
                            $id = (string) $field['id'];
                            $label = is_string($field['name']) ? mb_strtolower(trim(strip_tags($field['name']))) : '';
                            if ($header === mb_strtolower($id) || ($label !== '' && $header === $label)) {
                                $matchedId = $field['id'];
                                break;
                            }
                        }
                    }
                    $columns[$idx] = $matchedId;
                } else {
                    $columns[$idx] = null;
                }

                continue;
            }

            if ($fieldIndexByPosition < count($fields)) {
                $columns[$idx] = $fields[$fieldIndexByPosition]['id'];
                $fieldIndexByPosition++;
            } else {
                $columns[$idx] = null;
            }
        }

        if ($this->hasHeading && ! empty($this->heading)) {
            // Second pass: punctuation/case-insensitive matches and aliases ("Referred By",
            // "Lead-Owner", "Added By (user ID)") for columns the exact pass left unmapped.
            // A fallback never takes a field that another column already maps exactly (or that an
            // earlier fallback took), so an explicit `lead_owner` column always beats an `Owner` alias.
            $used = array_filter($columns, fn ($v) => $v !== null && $v !== '');
            $used = array_flip(array_map('strval', $used));
            $aliases = LeadImport::headerAliases();

            foreach ($columns as $idx => $mapped) {
                if ($mapped !== null || ! isset($this->heading[$idx])) {
                    continue;
                }

                $normalized = LeadImport::normalizeHeader((string) $this->heading[$idx]);

                if ($normalized === '') {
                    continue;
                }

                foreach ($fields as $field) {
                    $id = (string) $field['id'];

                    if (isset($used[$id])) {
                        continue;
                    }

                    $label = is_string($field['name']) ? LeadImport::normalizeHeader($field['name']) : '';

                    if ($normalized === LeadImport::normalizeHeader($id)
                        || ($label !== '' && $normalized === $label)
                        || in_array($normalized, $aliases[$id] ?? [], true)) {
                        $columns[$idx] = $field['id'];
                        $used[$id] = true;
                        break;
                    }
                }
            }
        }

        return $columns;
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

        if (session()->has('create_deal_with_lead')) {
            session()->forget('create_deal_with_lead');
        }

        if (session()->has('deal_name')) {
            session()->forget('deal_name');
        }

        if (session()->has('duplicate_leads')) {
            session()->forget('duplicate_leads');
        }
    }

    public function storeDeal($request, $leadContact)
    {
        $this->addPermission = user()->permission('add_deals');

        if (! in_array($this->addPermission, ['all', 'added'])) {
            if (request()->ajax() || request()->header('X-Inertia')) {
                return redirect()->back()->with('error', __('messages.permissionDenied'));
            }
            abort(403);
        }
        $explicitAgentId = null;
        if ($request->filled('agent_id')) {
            // Prefer lead_agents.id; fall back to legacy user_id (+ category) lookup.
            $leadAgent = LeadAgent::find($request->agent_id);
            if (! $leadAgent) {
                $leadAgent = LeadAgent::where('user_id', $request->agent_id)
                    ->when($request->category_id, fn ($q) => $q->where('lead_category_id', $request->category_id))
                    ->first();
            }
            $explicitAgentId = $leadAgent?->id;
        }

        $agentId = app(DealAgentAssignmentService::class)->resolveAgentId(
            $explicitAgentId,
            $leadContact->lead_owner ? (int) $leadContact->lead_owner : null,
            user()?->id,
            $request->filled('category_id') ? (int) $request->category_id : null
        );

        $deal = new Deal;
        $deal->name = $request->name;
        $deal->lead_id = $leadContact->id;
        $deal->next_follow_up = 'yes';
        $deal->category_id = $request->category_id;
        $deal->lead_pipeline_id = $request->pipeline;
        $deal->pipeline_stage_id = $request->stage_id;
        $deal->create_client = $request->boolean('create_client') ? '1' : '0';
        $deal->agent_id = $agentId;
        $deal->close_date = null;
        if ($request->filled('close_date')) {
            try {
                $deal->close_date = companyToYmd($request->close_date);
            } catch (\Throwable $e) {
                // Accept ISO dates from the React form when company format differs.
                try {
                    $deal->close_date = \Carbon\Carbon::parse($request->close_date)->format('Y-m-d');
                } catch (\Throwable $ignored) {
                    $deal->close_date = null;
                }
            }
        }
        $deal->value = ($request->value) ?: 0;
        $deal->currency_id = $this->company->currency_id;
        $deal->save();

        // Handle deal watchers
        if ($request->deal_watcher && is_array($request->deal_watcher)) {
            $deal->dealWatchers()->sync($request->deal_watcher);
        }

        if (! is_null($request->product_id)) {

            $products = $request->product_id;

            foreach ($products as $product) {
                $leadProduct = new LeadProduct;
                $leadProduct->deal_id = $deal->id;
                $leadProduct->product_id = $product;
                $leadProduct->save();
            }
        }
    }

    /**
     * JSON: lead custom field values for edit-from-Index
     * (docs/leads-deals-index-performance-checklist.md Task M4).
     *
     * S3 must not land before this fetch path is verified.
     */
    public function getCustomFields($id)
    {
        $lead = Lead::findOrFail($id);

        return response()->json([
            'status' => 'success',
            'custom_fields_data' => $lead->getCustomFieldsData(),
        ]);
    }

    /**
     * Resolve category id list from a request.
     * Prefers `category_ids[]`; falls back to single `category_id` unless
     * $ignoreScalarCategoryId is true (create-deal forms reuse category_id
     * for the *deal* category and must not stamp it on the lead).
     * Returns null when neither applicable field is present.
     *
     * @return array<int>|null
     */
    private function normalizeCategoryIdsFromRequest(Request $request, bool $ignoreScalarCategoryId = false): ?array
    {
        if ($request->has('category_ids')) {
            $raw = $request->input('category_ids', []);
            if (! is_array($raw)) {
                $raw = $raw === null || $raw === '' ? [] : [$raw];
            }

            return array_values(array_unique(array_filter(
                array_map(static fn ($id) => $id === null || $id === '' ? null : (int) $id, $raw),
                static fn ($id) => $id !== null && $id > 0
            )));
        }

        if (! $ignoreScalarCategoryId && $request->has('category_id')) {
            $id = $request->input('category_id');

            return $id === null || $id === '' ? [] : [(int) $id];
        }

        return null;
    }

    /**
     * Get custom field categories for the lead module.
     *
     * @return \Illuminate\Support\Collection
     */
    private function getLeadCustomFieldCategories()
    {
        $leadCustomFieldGroup = CustomFieldGroup::where('model', Lead::CUSTOM_FIELD_MODEL)->first();
        if ($leadCustomFieldGroup) {
            return CustomFieldCategory::where('custom_field_group_id', $leadCustomFieldGroup->id)
                ->where('company_id', company()->id)
                ->orderBy(DB::raw('`order`'), 'asc')
                ->orderBy('id', 'asc')
                ->get();
        }

        return collect();
    }

    /**
     * Download sample import file for leads
     */
    public function downloadSampleImport()
    {
        $sampleFilePath = public_path('sample-import/lead-contact-sample.xlsx');

        if (! file_exists($sampleFilePath)) {
            return response()->json(['error' => 'Sample file not found'], 404);
        }

        return response()->download($sampleFilePath, 'lead-contact-sample.xlsx');
    }

    /**
     * What counted as contact on one day (the rhythm cell tooltip): channel, side, outcome and time, never
     * content. Anyone who can see the lead may ask. Behind crm.lead-last-contacted.
     */
    public function lastContactDay(Request $request, $leadId, string $date)
    {
        abort_if(! \App\Services\LeadLastContactService::enabled(), 404);
        $lead = Lead::findOrFail($leadId);
        $access = PermissionService::checkAccess(user(), 'view_lead', $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);
        abort_403(! $access['canAccess']);

        return response()->json([
            'status' => 'success',
            'data' => app(\App\Services\LeadLastContactService::class)->dayEvents((int) $lead->id, $date),
        ]);
    }

    /**
     * The first-contact clock to show on the lead (JSON): the one due first, else the latest ended.
     * Polled by the lead page's timer so it stays true as contact is made elsewhere.
     */
    public function contactSla(Request $request, $leadId)
    {
        $lead = Lead::findOrFail($leadId);
        $access = PermissionService::checkAccess(user(), 'view_lead', $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);
        abort_403(! $access['canAccess']);

        return response()->json([
            'status' => 'success',
            'data' => app(\App\Services\LeadContactSlaService::class)->currentFor((int) $lead->id),
        ]);
    }

    /**
     * Stops a running first-contact clock by hand (JSON). Needs pause_lead_contact_timer on top of being
     * able to see the lead. Answers with the clock as it now is, so the page can show it without a reload.
     */
    public function pauseContactSla(Request $request, $leadId, $slaId)
    {
        $request->validate(['reason' => 'nullable|string|max:500']);

        return $this->changeContactSla($leadId, $slaId, fn (LeadContactSlaService $service, LeadContactSla $row) => $service->pause(
            $row,
            (int) user()->id,
            $request->input('reason')
        ));
    }

    /** Resumes a clock stopped by hand (JSON). Same permission as pausing it. */
    public function resumeContactSla(Request $request, $leadId, $slaId)
    {
        return $this->changeContactSla($leadId, $slaId, fn (LeadContactSlaService $service, LeadContactSla $row) => $service->resume(
            $row,
            (int) user()->id
        ));
    }

    private function changeContactSla($leadId, $slaId, callable $change)
    {
        $lead = Lead::findOrFail($leadId);
        $access = PermissionService::checkAccess(user(), 'view_lead', $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);
        abort_403(! $access['canAccess'] || user()->permission('pause_lead_contact_timer') !== 'all');

        $service = app(LeadContactSlaService::class);
        if (! LeadContactSlaService::enabled()) {
            return response()->json(['status' => 'error', 'message' => __('messages.leadContactSla.disabled')], 409);
        }

        $row = LeadContactSla::withoutGlobalScopes()
            ->where('lead_id', $lead->id)
            ->where('company_id', $lead->company_id)
            ->whereKey($slaId)
            ->firstOrFail();

        $outcome = $change($service, $row);
        if ($outcome !== LeadContactSlaService::PAUSE_OK) {
            return response()->json([
                'status' => 'error',
                'code' => $outcome,
                'message' => __('messages.leadContactSla.'.$outcome),
                'data' => $service->present($row->fresh()),
            ], 409);
        }

        return response()->json(['status' => 'success', 'data' => $service->present($row->fresh())]);
    }

    /**
     * The contact clocks of a page of Leads list rows, for the list to refresh them in the
     * background after a partial reload. Only leads the viewer may list are answered; at most
     * one page (200) per call.
     */
    public function contactSlas(Request $request)
    {
        $scope = (string) user()->permission('view_lead');
        // A missing permission row reads as '' and must not fall through unscoped.
        abort_403(! in_array($scope, ['all', 'added', 'owned', 'both'], true));

        $ids = collect((array) $request->input('ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->take(200)
            ->values()
            ->all();

        if ($ids === [] || ! LeadContactSlaService::enabled()) {
            return response()->json(['status' => 'success', 'data' => (object) []]);
        }

        $query = Lead::query()->whereIn('leads.id', $ids);
        \App\Services\Visibility\LeadAccess::applyListScope($query, user(), $scope);

        return response()->json([
            'status' => 'success',
            'data' => (object) $this->contactSlasFor($query->pluck('leads.id')->map(fn ($id) => ['id' => (int) $id])),
        ]);
    }

    public function leadSallyInsights(Request $request, $id)
    {
        $lead = Lead::findOrFail($id);
        $leadRules = [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ];
        $access = PermissionService::checkAccess(user(), 'view_lead', $lead, $leadRules);
        abort_403(! $access['canAccess']);

        $service = app(\App\Services\SallyMeetingInsightService::class);
        $insights = $service->visibleDealsOnly($service->forLead((int) $id), user());

        return response()->json([
            'status' => 'success',
            'data' => $service->serializeMany($insights),
        ]);
    }

    /**
     * The Sally summary and bullet points are human-editable fields: the
     * bot's versions are starting points, and the team corrects them. The
     * transcript stays read-only — it is the source recording, not CRM copy.
     */
    public function updateSallyInsight(Request $request, $insight)
    {
        $model = SallyMeetingInsight::query()->findOrFail($insight);

        // leadSallyInsights hides an insight whose deal the user may not view,
        // so editing one must not be granted on the lead's permission alone:
        // a lead editor with no access to the deal could otherwise write a
        // summary they cannot even read. A deal-scoped insight needs both gates.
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
    public function updateSallySuggestion(Request $request, $insight, $suggestionId)
    {
        $model = SallyMeetingInsight::query()->findOrFail($insight);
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
     * Log a suggested note as a normal CRM note on the insight's lead (or its
     * deal, for insights without a lead). Logging uses the existing note
     * permissions — no new permission is introduced for the Sally card.
     */
    public function logSallySuggestion(Request $request, $insight, $suggestionId)
    {
        $model = SallyMeetingInsight::query()->findOrFail($insight);
        abort_403(! $this->canReadSallyInsight($model));

        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:5000'],
        ]);

        if ($model->lead_id) {
            abort_403(! in_array(user()->permission('add_lead_note'), ['all', 'added', 'both']));
        } else {
            abort_403(! in_array(user()->permission('add_deal_note'), ['all', 'added', 'both']));
            $this->abortForDealWatchers((int) $model->deal_id);
        }

        $log = app(SallySuggestionLogService::class)->log(
            $model,
            (string) $suggestionId,
            $data['text'] ?? null,
            user(),
        );

        return response()->json([
            'status' => 'success',
            'message' => __('messages.recordSaved'),
            'data' => app(SallyMeetingInsightService::class)->serialize($model->fresh(['meetingFollowUp', 'suggestionLogs'])),
            'logged' => ['note_id' => $log->note_id, 'mode' => $log->logged_mode],
        ]);
    }

    protected function canEditSallyInsight(SallyMeetingInsight $model): bool
    {
        $canEdit = true;

        if ($model->deal_id) {
            $deal = Deal::find($model->deal_id);

            if ($deal === null) {
                return false;
            }

            // Write gate: watchers may read a deal but never write to it, so
            // this uses hasTeamMemberAccess() rather than isVisibleToUser().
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
     * Read gate for actions that only need the insight to be visible —
     * logging a suggestion. Mirrors leadSallyInsights: the lead must be
     * viewable and, for a deal-scoped insight, the deal as well.
     */
    private function canReadSallyInsight(SallyMeetingInsight $model): bool
    {
        $canRead = true;

        if ($model->deal_id) {
            $deal = Deal::find($model->deal_id);

            if ($deal === null) {
                return false;
            }

            $dealRules = [
                'added' => 'added_by',
                'owned' => fn ($user, $deal) => $deal->isVisibleToUser($user->id),
            ];
            $canRead = PermissionService::checkAccess(user(), 'view_deals', $deal, $dealRules)['canAccess'];
        }

        if ($model->lead_id) {
            $lead = Lead::find($model->lead_id);
            $leadRules = ['added' => 'added_by', 'owned' => 'lead_owner'];
            $leadCanRead = $lead !== null
                && PermissionService::checkAccess(user(), 'view_lead', $lead, $leadRules)['canAccess'];
            $canRead = $canRead && $leadCanRead;
        }

        return $canRead;
    }

    /**
     * Watchers can see everything but never write — the same rule the note
     * form applies (DealNoteController::store): watchers are blocked unless
     * they are admins or hold unrestricted edit_deals.
     */
    private function abortForDealWatchers(int $dealId): void
    {
        $deal = Deal::findOrFail($dealId);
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
}
