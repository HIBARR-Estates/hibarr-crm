<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Models\MeetingSavedView;
use App\Models\MeetingSummary;
use App\Models\MeetingType;
use App\Models\User;
use App\Services\CalendarSyncDispatcher;
use App\Services\CalendarSyncService;
use App\Services\MeetingContactability;
use App\Services\MeetingFilterFacetsService;
use App\Services\MeetingFilters;
use App\Services\MeetingVisibilityService;
use App\Services\Reminders\MeetingReminderSync;
use App\Support\FeatureFlags;
use App\Support\MeetingBuckets;
use App\Support\UserTimezone;
use Carbon\Carbon;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class MeetingsController extends AccountBaseController
{
    /** Redesigned Meetings index (tab-driven list + month calendar). */
    private const REDESIGN_FLAG = 'crm.meetings-page-redesign';

    /**
     * The page improvements, on top of the redesign. With it off every
     * behaviour they changed is as it was before them: the bucket rules, the
     * list-first default, the full lead/deal lists, the report that replaces
     * a summary, and none of the new summary or lead-search endpoints.
     */
    private const IMPROVEMENTS_FLAG = 'crm.meetings-page-improvements';

    private function improved(): bool
    {
        return FeatureFlags::enabled(self::REDESIGN_FLAG)
            && FeatureFlags::enabled(self::IMPROVEMENTS_FLAG);
    }

    /**
     * Filter tabs the redesigned list accepts.
     *
     * No 'live' tab: a live meeting is called out in the strip, so a
     * tab that normally reads zero would only be a worse second route to it.
     * Upcoming is strictly not-yet-started; live meetings belong in Past
     * (start has passed) and on the strip while they are running.
     */
    private const TABS = ['all', 'upcoming', 'past'];

    /** Hard ceiling on chips the calendar month query will return. */
    private const CALENDAR_EVENT_LIMIT = 500;

    /**
     * How many "next up" cards the strip above the list can hold. Three is
     * what fits one row at the widest layout; narrower screens show fewer by
     * dropping columns, not by asking for less.
     */
    private const UPCOMING_SOON_LIMIT = 3;

    public function __construct()
    {
        parent::__construct();
        $this->pageTitle = 'app.menu.meetings';

        $this->middleware(function ($request, $next) {
            abort_403(! in_array('leads', $this->user->modules));

            $this->viewFollowUpPermission = user()->permission('view_lead_follow_up');
            $this->addFollowUpPermission = user()->permission('add_lead_follow_up');
            $this->editFollowUpPermission = user()->permission('edit_lead_follow_up');
            $this->deleteFollowUpPermission = user()->permission('delete_lead_follow_up');

            return $next($request);
        });
    }

    /**
     * Display the meetings index page with overview stats, upcoming & past sections.
     */
    public function index(Request $request)
    {
        $userId = user()->id;
        $now = Carbon::now('UTC');

        // Mine / Team / All pills (crm.record-scope-pills): resolves the pill this page opens on
        // and merges it into the request, so the list, the tab tallies and the calendar agree.
        $recordScope = \App\Services\Visibility\RecordScope::forPage(
            $request,
            user(),
            \App\Services\Visibility\Entity::Meetings,
            MeetingVisibilityService::seesAllMeetings(user())
        );

        // The redesigned page replaces the two fixed Upcoming/Past sections
        // with one tab-driven list plus an optional month calendar, so it
        // needs a different prop set. Both shapes are built from the same
        // bucket scopes below — a meeting must land in exactly one of
        // Upcoming/Live/Past whichever page renders it.
        $redesign = FeatureFlags::enabled(self::REDESIGN_FLAG);
        $improved = $redesign && FeatureFlags::enabled(self::IMPROVEMENTS_FLAG);

        $eagerLoads = [
            'deal:id,name,agent_id,value,currency_id,pipeline_stage_id,lead_id',
            'deal.leadStage:id,name,slug,label_color',
            'deal.contact:id,client_name,mobile,cell,office',
            'deal.currency:id,currency_symbol',
            'lead:id,client_name,client_email,salutation,company_name,mobile,cell,office',
            'addedBy:id,name,image',
            // Never previously loaded — every "Meeting host" chip fell back
            // to "User #<id>" because `host_id` came through as a bare id
            // with no relation attached to resolve it from.
            'host:id,name,image',
            'outcomeLoggedBy:id,name,image',
            'meetingType',
            'meetingSummary.editor',
        ];

        $defaultDuration = DealFollowUp::DEFAULT_DURATION_MINUTES;

        // Which group a meeting is in — live, upcoming or past — is decided in
        // one place, MeetingBuckets, and everything below (the list, the tab
        // tallies, the "next up" cards) reads it. Restating the rules per
        // query is how a cancelled meeting dated next week came to be both
        // Upcoming and Past, and a meeting in progress came to be neither.
        $buckets = new MeetingBuckets($now, $defaultDuration, legacy: ! $improved);

        // The redesign's Upcoming tab: not over yet, so a meeting in progress
        // is still on it (it is the one you most want to find) and a
        // cancelled or completed meeting dated in the future is not.
        $scopeUpcomingTab = fn ($query) => $buckets->scopeUpcoming($query);

        // Legacy page only: its Upcoming section is "start is still ahead",
        // with in-progress meetings called out separately by the client.
        $scopeUpcoming = function ($query) use ($now) {
            $query->where('next_follow_up_date', '>', $now);
        };

        // No longer scheduled, or already ended — the exact complement of
        // the redesign's Upcoming tab.
        $scopePast = fn ($query) => $buckets->scopePast($query);

        // ── Shared list filters ────────────────────────────────────────
        // Same contract as the lead/deal/task lists: the filter modal writes
        // these query params, and a deep link (the dashboard's "N missed"
        // badge) writes the same ones, so a filter set either way behaves
        // identically. Everything is applied to the tab tallies as well —
        // a tab whose count disagreed with the list it opens is worse than
        // no count at all.
        $meetingFilters = app(MeetingFilters::class);

        // Scalar Y-m-d only — Carbon::parse() on an array or garbage string
        // throws, and a malformed link shouldn't 500 the page.
        $isValidDate = function ($value): bool {
            if (! is_string($value)) {
                return false;
            }

            $parsed = \DateTime::createFromFormat('Y-m-d', $value);

            return $parsed !== false && $parsed->format('Y-m-d') === $value;
        };

        $search = is_string($request->get('search')) ? trim($request->get('search')) : '';
        $attendanceValues = $meetingFilters->includedAttendance($request);
        $wantsUnrecordedAttendance = $meetingFilters->wantsUnrecordedAttendance($request);
        $recordType = in_array($request->get('record_type'), ['deal', 'lead'], true)
            ? $request->get('record_type')
            : null;
        $dateFrom = $isValidDate($request->get('date_from')) ? $request->get('date_from') : null;
        $dateTo = $isValidDate($request->get('date_to')) ? $request->get('date_to') : null;

        // Kept as its own closure because the legacy branch below narrows by
        // date alone; the redesign uses the full set.
        $applyDateWindow = function ($query) use ($dateFrom, $dateTo) {
            return $query
                ->when($dateFrom, fn ($q) => $q->where('next_follow_up_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->where('next_follow_up_date', '<=', Carbon::parse($dateTo)->endOfDay()));
        };

        // Split out from the date window so the calendar can apply every
        // other filter without the date range too — calendarPayload() has
        // its own window (the month itself) and must not additionally be
        // narrowed by whatever "Meeting date" range the filter modal has set,
        // or a month view could quietly come back missing meetings the list
        // beside it still shows.
        $applyNonDateFilters = function ($query) use (
            $request,
            $meetingFilters,
            $search,
            $recordType
        ) {
            // Type, status, platform, host and attendance, with their
            // "is not" / "not recorded yet" readings.
            $meetingFilters->apply($query, $request);

            $pill = \App\Services\Visibility\RecordScope::requested(
                $request,
                user(),
                \App\Services\Visibility\Entity::Meetings,
                MeetingVisibilityService::seesAllMeetings(user())
            );
            if ($pill !== null) {
                MeetingVisibilityService::applyRecordScope($query, user(), $pill);
            }

            return $query
                ->when($recordType === 'deal', fn ($q) => $q->whereNotNull('deal_id'))
                ->when($recordType === 'lead', fn ($q) => $q->whereNull('deal_id')->whereNotNull('lead_id'))
                ->when($search !== '', fn ($q) => $q->where(function ($inner) use ($search) {
                    $like = '%'.$search.'%';
                    $inner->where('remark', 'like', $like)
                        ->orWhereHas('deal', fn ($deal) => $deal->where('name', 'like', $like))
                        ->orWhereHas('lead', fn ($lead) => $lead->where('client_name', 'like', $like)
                            ->orWhere('company_name', 'like', $like))
                        ->orWhereHas('meetingType', fn ($type) => $type->where('name', 'like', $like));
                }));
        };

        $applyFilters = function ($query) use ($applyDateWindow, $applyNonDateFilters) {
            $applyDateWindow($query);

            return $applyNonDateFilters($query);
        };

        // Which view this request is for, decided before any list work so the
        // calendar does not pay for a list nobody is looking at.
        //
        // A link is about the list when it names a tab, an attendance outcome
        // or a date window: the calendar shows a whole month and deliberately
        // ignores a date range, so "meetings between X and Y" or "N missed"
        // would otherwise open on a grid that cannot show what the link
        // points at.
        //
        // Without the improvements flag the page is list-first, as before:
        // `?view=calendar` and nothing else picks the calendar.
        $view = $improved
            ? $this->resolveView(
                $request,
                $request->filled('tab')
                    || ($attendanceValues[0] ?? null) !== null
                    || $wantsUnrecordedAttendance
                    || $dateFrom !== null
                    || $dateTo !== null
            )
            : ($redesign && $request->get('view') === 'calendar' ? 'calendar' : 'list');

        // The list, its tab tallies, the cards and the "has any meetings"
        // probe are only for the list view. On the calendar they were four
        // queries (and a paginated one with eight relations) whose results
        // the page never drew — and every month change re-ran them. The page
        // asks for them with `view=list` when it switches over.
        $loadList = ! $improved || $view === 'list';

        // Ids the "next up" cards will claim, so the list below can leave
        // them out — a meeting belongs on the page once.
        //
        // The tab tallies deliberately do NOT exclude them: a badge reading
        // "Upcoming 4" answers how many upcoming meetings you have, not how
        // many rows the table happens to be drawing. Moving one into a card
        // must not make it look like the meeting went away.
        //
        // The strip can be hidden, and that is a browser-side preference the
        // list query depends on, so it rides along in a cookie the same way
        // the page size does. Hidden means no exclusions at all.
        $nextUpIds = $redesign && $loadList && $request->cookie('hibarr_meetings_next_up', '1') !== '0'
            ? $this->upcomingSoonIds($userId, $buckets, $now, $improved)
            : [];

        // ── Overview stats ─────────────────────────────────────────────
        $weekStart = Carbon::now('UTC')->startOfWeek();
        $weekEnd = Carbon::now('UTC')->endOfWeek();

        // One pass with conditional sums instead of four trips over the same
        // table. The live count used to pull every past-dated scheduled meeting
        // into memory to filter in PHP — unbounded, and growing with history.
        // The last two sums are the redesign's tab tallies; they come from the
        // same MeetingBuckets conditions as the list's scopes, so a tab counts
        // exactly the meetings that tab lists — including any the "next up"
        // cards have lifted out of the table, which are still yours and still
        // upcoming.
        [$liveSql, $liveBindings] = $buckets->live();
        [$upcomingSql, $upcomingBindings] = $buckets->upcoming();
        [$pastSql, $pastBindings] = $buckets->past();

        $counts = ! $loadList ? null : $applyFilters(
            MeetingVisibilityService::scopeAccessibleToUser(DealFollowUp::query(), user())
        )
            ->selectRaw(
                'COUNT(*) as total,'
                .' SUM(next_follow_up_date > ?) as upcoming,'
                .' SUM(next_follow_up_date BETWEEN ? AND ?) as this_week,'
                ." SUM($liveSql) as live,"
                ." SUM(status = 'completed') as completed,"
                ." SUM($upcomingSql) as upcoming_tab,"
                ." SUM($pastSql) as past_tab",
                [
                    $now, $weekStart, $weekEnd,
                    ...$liveBindings,
                    ...$upcomingBindings,
                    ...$pastBindings,
                ]
            )
            ->first();

        $overviewStats = [
            'upcoming' => (int) ($counts->upcoming ?? 0),
            'this_week' => (int) ($counts->this_week ?? 0),
            'live' => (int) ($counts->live ?? 0),
            'completed' => (int) ($counts->completed ?? 0),
        ];

        $tabCounts = [
            'all' => (int) ($counts->total ?? 0),
            'upcoming' => (int) ($counts->upcoming_tab ?? 0),
            'past' => (int) ($counts->past_tab ?? 0),
        ];

        // An attendance deep link is about meetings that already happened, so
        // it also picks the tab the page lands on.
        $attendanceFilter = $attendanceValues[0] ?? null;

        $upcomingMeetings = null;
        $pastMeetings = null;
        $meetings = null;
        $activeTab = null;

        if ($redesign) {
            // ── Single tab-driven list ─────────────────────────────────
            // An attendance deep link is about meetings that already
            // happened, so land on Past rather than the default Upcoming.
            $requestedTab = $request->get('tab');
            $activeTab = in_array($requestedTab, self::TABS, true)
                ? $requestedTab
                : ($attendanceFilter || $wantsUnrecordedAttendance ? 'past' : 'upcoming');
        }

        if ($redesign && $loadList) {
            // The page sizes itself to the browser window, and leaves the
            // size it settled on in a cookie. Reading it here means a cold
            // load already arrives at the right length instead of always
            // spending a second request to correct a guessed default.
            $hinted = (int) $request->cookie('hibarr_meetings_per_page_hint', 0);
            $default = $hinted > 0 ? $hinted : 9;

            $perPage = max(3, min(60, (int) $request->get('per_page', $default)));

            $listQuery = MeetingVisibilityService::scopeAccessibleToUser(
                DealFollowUp::with($eagerLoads),
                user()
            )->when($nextUpIds, fn ($q) => $q->whereNotIn('id', $nextUpIds));

            // Upcoming reads forwards (soonest first); Past and All read
            // backwards (most recent first).
            $ascending = $activeTab === 'upcoming';

            if ($activeTab === 'past') {
                $listQuery->where($scopePast);
            } elseif ($activeTab === 'upcoming') {
                $listQuery->where($scopeUpcomingTab);
            }
            // 'all' takes every bucket — no extra scope.

            $meetings = $applyFilters($listQuery)
                ->orderBy('next_follow_up_date', $ascending ? 'asc' : 'desc')
                ->paginate($perPage, ['*'], 'page')
                ->withQueryString();
        } elseif (! $redesign) {
            // ── Legacy paginated sections ──────────────────────────────
            $upcomingPerPage = (int) $request->get('upcoming_per_page', 6);
            $pastPerPage = (int) $request->get('past_per_page', 6);

            $upcomingMeetings = MeetingVisibilityService::scopeAccessibleToUser(
                DealFollowUp::with($eagerLoads),
                user()
            )->where($scopeUpcoming)
                ->orderBy('next_follow_up_date', 'asc')
                ->paginate($upcomingPerPage, ['*'], 'upcoming_page');

            $pastMeetings = $applyDateWindow(
                MeetingVisibilityService::scopeAccessibleToUser(
                    DealFollowUp::with($eagerLoads),
                    user()
                )->where($scopePast)
                    ->when($attendanceFilter, fn ($q) => $q->where('attendance_outcome', $attendanceFilter))
            )
                ->orderBy('next_follow_up_date', 'desc')
                ->paginate($pastPerPage, ['*'], 'past_page');
        }

        // Append effective_duration and resolve participant users for each record
        $paginators = array_filter([$meetings, $upcomingMeetings, $pastMeetings]);

        foreach ($paginators as $paginator) {
            DealFollowUp::attachParticipantUsers($paginator->getCollection());
        }

        // ── User's deals & leads for "Schedule Meeting" ────────────────
        //
        // The redesigned schedule dialog searches leads on the server as the
        // user types (`meetings.leads.search`) and asks for a lead's deals
        // once one is picked, so it needs neither list. Sending every
        // schedulable lead and deal with each page load — unbounded, and
        // growing with the database — was only ever for its dropdown. The
        // legacy drawer still reads them.
        $userDeals = $improved
            ? collect()
            : MeetingVisibilityService::schedulableDealsQuery()->get();
        $userLeads = $improved
            ? collect()
            : MeetingVisibilityService::schedulableLeadsQuery()
                ->get()
                ->map(fn (Lead $lead) => [
                    'id' => $lead->id,
                    'name' => $lead->company_name
                        ? "{$lead->client_name} ({$lead->company_name})"
                        : $lead->client_name,
                ]);

        // ── Meeting types ──────────────────────────────────────────────
        $meetingTypes = MeetingType::where('is_active', 1)->get();

        // ── Permissions ────────────────────────────────────────────────
        $permissions = [
            'view_lead_follow_up' => $this->viewFollowUpPermission,
            'add_lead_follow_up' => $this->addFollowUpPermission,
            'edit_lead_follow_up' => $this->editFollowUpPermission,
            'delete_lead_follow_up' => $this->deleteFollowUpPermission,
        ];

        $props = [
            'pageTitle' => __($this->pageTitle),
            'overviewStats' => $overviewStats,
            'userDeals' => $userDeals,
            'userLeads' => $userLeads,
            'meetingTypes' => $meetingTypes,
            'permissions' => $permissions,
            'recordScope' => $recordScope,
        ];

        if ($redesign) {
            // Null on the calendar (see `$loadList`): the page treats a null
            // list as "not loaded yet" and asks for it on switching over.
            $props['meetings'] = $meetings;
            $props['tabCounts'] = $loadList ? $tabCounts : null;
            $props['activeTab'] = $activeTab;

            // Separates "you have never booked a meeting" from "you have no
            // meetings *left*", which read very differently on an empty list.
            // Only costs a query when the list came back empty; a non-empty
            // page has already answered the question.
            $props['hasAnyMeetings'] = $loadList
                ? $meetings->total() > 0
                    || MeetingVisibilityService::scopeAccessibleToUser(
                        DealFollowUp::query(),
                        user()
                    )->exists()
                : null;

            // Filter-modal chrome. All three are deferred: the modal is closed
            // on first paint, the facet counts are several GROUP BY queries,
            // and none of it is needed to render the list.
            $props['filterPeople'] = Inertia::defer(fn () => $this->filterPeople($userId));
            $props['filterFacets'] = Inertia::defer(
                fn () => app(MeetingFilterFacetsService::class)->facets(user())
            );
            $props['savedViews'] = Inertia::defer(fn () => $this->savedViewsForUser($userId));

            // The "next up" cards above the list. Deliberately NOT filtered
            // and not tab-scoped: the strip answers "what is next for me",
            // which is a constant. Scoping it to the list's filters would
            // empty it the moment someone looked at Past meetings, which is
            // exactly when knowing what is next is most useful.
            //
            // Only registered for the list, which is the only place they are
            // drawn: a deferred prop is fetched in a follow-up request
            // whether or not anything renders it.
            if ($loadList) {
                $props['upcomingSoon'] = Inertia::defer(
                    fn () => $this->upcomingSoon($nextUpIds, $eagerLoads)
                );
            }

            // The month grid is a different query over a different window, and
            // only the calendar view can show it — register it as a deferred
            // prop just for that view so the card view never pays for it. The
            // client re-requests this key alone when the month changes.
            //
            // `calendarRequestedMonth` tells the page which month (if any) this
            // render registered, so it can wait for Inertia's own deferred
            // fetch instead of racing it with a duplicate request.
            $props['calendarRequestedMonth'] = null;

            // The server decides the opening view and tells the page, so the
            // two cannot disagree about it (the month grid is only prepared
            // for the calendar, the list only for the list).
            if ($improved) {
                $props['initialView'] = $view;
            }

            // Whether "Ask for it again" can do anything: the retry webhook
            // is only configured once the meeting automation exposes a
            // trigger for it. Without it the summary tab offers writing the
            // summary by hand and no Retry button that could only fail.
            if ($improved) {
                $props['summaryRetryAvailable'] = (bool) config('app.automations.followups.summary_retry_webhook_url');
            }

            if ($view === 'calendar') {
                $calendarMonth = $this->resolveCalendarMonth($request->get('cal_month'));
                $props['calendarRequestedMonth'] = $calendarMonth->format('Y-m');
                $props['calendarMeetings'] = Inertia::defer(
                    fn () => $this->calendarPayload($calendarMonth, $userId, $now, $defaultDuration, $applyNonDateFilters)
                );
            }
        } else {
            $props['upcomingMeetings'] = $upcomingMeetings;
            $props['pastMeetings'] = $pastMeetings;
        }

        return Inertia::render('Meetings/Index', $props);
    }

    /**
     * Which view the page opens on: the one the URL names, else the list when
     * the link is about the list (an attendance deep link, a tab, a date
     * window), else the
     * one this browser last used (a cookie the page writes), else the
     * calendar.
     *
     * The calendar is the default because "what is on this week" is what
     * people open Meetings to see. It matters that the server agrees with
     * the client about it: the month grid is a deferred prop registered only
     * for the calendar, so a server that assumed the list would make every
     * cold load of the default view wait on a second request for its data.
     */
    private function resolveView(Request $request, bool $linkedToList): string
    {
        $named = $request->get('view');
        if (in_array($named, ['list', 'calendar'], true)) {
            return $named;
        }

        // "N missed meetings" and `?tab=past` are about rows in the list;
        // landing those on a month grid would hide what the link points at.
        if ($linkedToList) {
            return 'list';
        }

        $remembered = $request->cookie('hibarr_meetings_view');

        return in_array($remembered, ['list', 'calendar'], true) ? $remembered : 'calendar';
    }

    /**
     * `YYYY-MM` from the request, or the current month when absent/malformed.
     */
    private function resolveCalendarMonth(mixed $value): Carbon
    {
        // The month group is bounded to 01-12 here rather than left to
        // Carbon/DateTime::createFromFormat, which silently rolls an
        // out-of-range month over (2026-13 becomes January 2027) instead of
        // failing — a malformed link would otherwise land on a real but
        // wrong month rather than falling back to the current one below.
        if (is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            $parsed = Carbon::createFromFormat('Y-m-d', $value.'-01', 'UTC');

            if ($parsed !== false) {
                return $parsed->startOfMonth();
            }
        }

        return Carbon::now('UTC')->startOfMonth();
    }

    /**
     * Month of meetings for the calendar view. The window is padded by a day
     * on each side because cells are placed by the *viewer's* local date,
     * which can pull a boundary meeting into the neighbouring month.
     */
    private function calendarPayload(
        Carbon $month,
        int $userId,
        Carbon $now,
        int $defaultDuration,
        ?callable $applyNonDateFilters = null
    ): array {
        $windowStart = $month->copy()->startOfMonth()->subDay();
        $windowEnd = $month->copy()->endOfMonth()->addDay();

        $query = MeetingVisibilityService::scopeAccessibleToUser(
            DealFollowUp::with([
                'deal:id,name',
                'lead:id,client_name,salutation,company_name',
                'meetingType:id,name',
            ]),
            user()
        );

        // The month grid shows the same filtered set as the list — switching
        // to the calendar with a filter on must not quietly widen it. The
        // date window is the one exception: the month itself is the window,
        // so the caller passes the non-date filters only.
        if ($applyNonDateFilters) {
            $applyNonDateFilters($query);
        }

        $records = $query
            ->whereBetween('next_follow_up_date', [$windowStart, $windowEnd])
            ->orderBy('next_follow_up_date', 'asc')
            // A month of meetings is a bounded set in practice; the cap only
            // stops a pathological account from rendering thousands of chips.
            ->limit(self::CALENDAR_EVENT_LIMIT)
            ->get();

        // Names for the hover card. One lookup for every person on the month's
        // meetings, rather than a relation load per row.
        $nameIds = $records->flatMap(fn (DealFollowUp $followUp) => array_filter(array_merge(
            $followUp->participants ?? [],
            [$followUp->host_id, $followUp->added_by]
        )))->unique()->values();

        $names = User::whereIn('id', $nameIds)->pluck('name', 'id');

        $events = $records->map(function (DealFollowUp $followUp) use ($now, $defaultDuration, $names) {
            $duration = $followUp->getEffectiveDuration() ?: $defaultDuration;
            $start = $followUp->next_follow_up_date;
            $end = $start ? $start->copy()->addMinutes($duration) : null;

            $live = $followUp->status === 'scheduled'
                && $start && $start->lessThanOrEqualTo($now)
                && $end && $end->greaterThanOrEqualTo($now);

            return [
                'id' => $followUp->id,
                'start' => $start?->toIso8601String(),
                'timezone' => $followUp->timezone,
                'duration' => $duration,
                'location' => $followUp->location,
                'status' => $followUp->status,
                'bucket' => $live ? 'live' : (($start && $start->lessThan($now)) ? 'past' : 'upcoming'),
                'title' => $followUp->meetingType?->name,
                'record_name' => $followUp->deal?->name
                    ?? $followUp->lead?->client_name_salutation
                    ?? $followUp->lead?->client_name,
                'participants' => array_values($followUp->participants ?? []),
                // Everything below is for the hover card, which is the only
                // place a chip's detail can be read without opening it.
                'record_type' => $followUp->deal_id ? 'deal' : ($followUp->lead_id ? 'lead' : null),
                'host_name' => $names[$followUp->host_id ?? $followUp->added_by] ?? null,
                'participant_names' => collect($followUp->participants ?? [])
                    ->map(fn ($id) => $names[$id] ?? null)
                    ->filter()
                    ->values()
                    ->all(),
                'has_link' => filled($followUp->meeting_link),
                'agenda' => $followUp->remark
                    ? Str::limit(strip_tags($followUp->remark), 160)
                    : null,
                'attendance' => $followUp->client_attended === null
                    ? null
                    : ($followUp->client_attended ? 'attended' : 'no_show'),
            ];
        })->values();

        return [
            'month' => $month->format('Y-m'),
            'events' => $events,
        ];
    }

    /**
     * File a follow-up report against a meeting that has taken place.
     *
     * The report is written as the meeting's `MeetingSummary` — the same
     * record the AI summariser writes to — so a meeting has exactly one
     * "what happened", whoever produced it, and the detail dialog's Summary
     * tab renders both without knowing the difference. Re-filing a report
     * overwrites the previous one rather than accumulating orphan rows.
     */
    public function report(Request $request, DealFollowUp $followUp)
    {
        $this->authorizeSummaryWrite($followUp);

        $validated = $request->validate([
            'discussed' => 'required|string|max:5000',
            'outcome' => 'nullable|string|max:5000',
            'next_steps' => 'nullable|string|max:5000',
            'client_attended' => 'present|nullable|boolean',
            'mark_completed' => 'boolean',
        ]);

        if ($followUp->next_follow_up_date && $followUp->next_follow_up_date->isFuture()) {
            return response()->json([
                'success' => false,
                'message' => 'A meeting can only be reported on once it has started.',
            ], 422);
        }

        // Only the answered prompts are stored: the Summary tab renders the
        // object key by key, so an empty "Next steps" would otherwise show as
        // a heading with nothing under it.
        $summaryObject = array_filter([
            'discussed' => trim($validated['discussed']),
            'outcome' => trim($validated['outcome'] ?? ''),
            'next_steps' => trim($validated['next_steps'] ?? ''),
        ], 'strlen');

        $improved = $this->improved();

        DB::transaction(function () use ($followUp, $summaryObject, $validated, $improved) {
            $summary = $followUp->meetingSummary;

            if ($summary && $improved) {
                // Merged into what is there, not put in its place: filing a
                // report used to replace an automatic summary wholesale. The
                // report's three prompts overwrite their own keys and every
                // other section survives. It is now a person's summary, so a
                // later automatic push is kept beside it, not over it.
                $summary->update([
                    'summary_object' => array_merge($summary->summary_object ?? [], $summaryObject),
                    'meeting_type_id' => $summary->meeting_type_id ?? $followUp->meeting_type_id,
                    'ai_summary_object' => $summary->source === MeetingSummary::SOURCE_MANUAL
                        ? $summary->ai_summary_object
                        : ($summary->summary_object ?: $summary->ai_summary_object),
                    'source' => MeetingSummary::SOURCE_MANUAL,
                    'edited_by' => user()->id,
                    'edited_at' => now(),
                ]);
            } elseif ($summary) {
                // Without the improvements: replaced wholesale, as before.
                $summary->update([
                    'summary_object' => $summaryObject,
                    'meeting_type_id' => $followUp->meeting_type_id,
                ]);
            } else {
                $summary = MeetingSummary::create([
                    'summary_object' => $summaryObject,
                    'meeting_type_id' => $followUp->meeting_type_id,
                    // Nullable: a meeting booked against a lead alone has no
                    // deal to hang the summary off, and still gets a report.
                    'deal_id' => $followUp->deal_id,
                ] + ($improved ? [
                    'source' => MeetingSummary::SOURCE_MANUAL,
                    'edited_by' => user()->id,
                    'edited_at' => now(),
                ] : []));
                $followUp->summary_id = $summary->id;
            }

            $attended = $validated['client_attended'];
            $followUp->client_attended = $attended === null ? null : (bool) $attended;

            if (($validated['mark_completed'] ?? false) && $followUp->status !== 'cancelled') {
                $followUp->status = 'completed';
            }

            $followUp->last_updated_by = user()->id;
            $followUp->save();
        });

        return response()->json([
            'success' => true,
            'message' => __('messages.updateSuccess'),
        ]);
    }

    /**
     * Same bar `report()` has always used for writing to a meeting: edit
     * permission, and the meeting visible to the viewer.
     */
    private function authorizeSummaryWrite(DealFollowUp $followUp): void
    {
        abort_403(! (
            $this->editFollowUpPermission == 'all'
            || ($this->editFollowUpPermission == 'added' && \App\Services\Visibility\FollowUpAccess::ownsOrManages($followUp, user()))
        ));

        // Visible on the list is the bar for writing to it, same as show().
        abort_403(! MeetingVisibilityService::scopeAccessibleToUser(
            DealFollowUp::query()->whereKey($followUp->getKey()),
            user()
        )->exists());
    }

    /**
     * A summary section the page can show and edit as text: a string, a
     * number, or a list of those. Anything else (a nested object) has no
     * plain-text form, so the editor leaves it exactly as it is.
     */
    private function isEditableSummaryValue(mixed $value): bool
    {
        if (is_string($value) || is_numeric($value)) {
            return true;
        }

        return is_array($value)
            && array_is_list($value)
            && collect($value)->every(fn ($item) => is_string($item) || is_numeric($item));
    }

    /**
     * The summary as the detail dialog reads it, with who last wrote it.
     *
     * @return array<string, mixed>|null
     */
    private function summaryPayload(DealFollowUp $followUp): ?array
    {
        $followUp->unsetRelation('meetingSummary');
        $summary = $followUp->meetingSummary()->with('editor')->first();

        return $summary?->toArray();
    }

    /**
     * Write or correct a meeting's summary by hand.
     *
     * For when the automatic one never came, keeps failing, or is simply
     * wrong. The page sends the sections it shows; sections the editor cannot
     * show (a nested object) are carried over untouched. The automatic
     * version it replaces is kept in `ai_summary_object`, so it can be
     * brought back, and a later automatic push will not overwrite this one.
     */
    public function saveSummary(Request $request, DealFollowUp $followUp)
    {
        abort_if(! $this->improved(), 404);
        $this->authorizeSummaryWrite($followUp);

        $validated = $request->validate([
            'sections' => 'required|array|min:1|max:20',
            'sections.*.key' => 'required|string|max:60',
            'sections.*.value' => 'nullable|string|max:20000',
        ]);

        if ($followUp->next_follow_up_date && $followUp->next_follow_up_date->isFuture()) {
            return response()->json([
                'success' => false,
                'message' => 'A meeting can only be summarised once it has started.',
            ], 422);
        }

        $edited = [];
        foreach ($validated['sections'] as $section) {
            $key = trim((string) preg_replace('/[^A-Za-z0-9 _-]/', '', $section['key']));
            $value = trim((string) ($section['value'] ?? ''));
            if ($key !== '' && $value !== '') {
                $edited[$key] = $value;
            }
        }

        if ($edited === []) {
            return response()->json([
                'success' => false,
                'message' => 'A summary needs at least one section with some text in it.',
            ], 422);
        }

        DB::transaction(function () use ($followUp, $edited) {
            $summary = $followUp->meetingSummary;
            $existing = $summary?->summary_object ?? [];

            // What the editor does not own stays: sections that cannot be
            // shown as text.
            $carried = array_filter(
                $existing,
                fn ($value) => ! $this->isEditableSummaryValue($value)
            );

            $attributes = [
                'summary_object' => array_merge($edited, $carried),
                'source' => MeetingSummary::SOURCE_MANUAL,
                'edited_by' => user()->id,
                'edited_at' => now(),
            ];

            if ($summary) {
                // First edit of an automatic summary: keep it so it can be
                // taken back. Later edits leave that copy alone.
                if ($summary->source !== MeetingSummary::SOURCE_MANUAL && $existing !== []) {
                    $attributes['ai_summary_object'] = $existing;
                }
                $summary->update($attributes);
            } else {
                $summary = MeetingSummary::create($attributes + [
                    'meeting_type_id' => $followUp->meeting_type_id,
                    // Nullable: a meeting booked against a lead alone has no deal.
                    'deal_id' => $followUp->deal_id,
                ]);
                $followUp->summary_id = $summary->id;
            }

            $followUp->last_updated_by = user()->id;
            $followUp->save();
        });

        return response()->json([
            'success' => true,
            'message' => __('messages.updateSuccess'),
            'meeting_summary' => $this->summaryPayload($followUp),
        ]);
    }

    /**
     * Take the automatic summary that arrived after a person had written
     * their own. Replaces their version, so the page asks first.
     */
    public function useAutomaticSummary(Request $request, DealFollowUp $followUp)
    {
        abort_if(! $this->improved(), 404);
        $this->authorizeSummaryWrite($followUp);

        $summary = $followUp->meetingSummary;

        if (! $summary || empty($summary->ai_summary_object)) {
            return response()->json([
                'success' => false,
                'message' => 'There is no automatic summary to switch to.',
            ], 422);
        }

        $summary->update([
            'summary_object' => $summary->ai_summary_object,
            'ai_summary_object' => null,
            'source' => MeetingSummary::SOURCE_AI,
            'edited_by' => null,
            'edited_at' => null,
        ]);

        return response()->json([
            'success' => true,
            'message' => __('messages.updateSuccess'),
            'meeting_summary' => $this->summaryPayload($followUp),
        ]);
    }

    /**
     * Ask the meeting automation to send a meeting's summary again.
     *
     * Only does what it says: it posts to the retry webhook when one is
     * configured, and answers honestly when none is — the page then offers
     * writing the summary instead. The wait restarts only when the automation
     * accepted the request, never on a request that went nowhere.
     */
    public function retrySummary(Request $request, DealFollowUp $followUp)
    {
        abort_if(! $this->improved(), 404);
        $this->authorizeSummaryWrite($followUp);

        $url = config('app.automations.followups.summary_retry_webhook_url');

        if (! $url) {
            return response()->json([
                'success' => false,
                'code' => 'not_configured',
                'message' => 'Asking for the summary again is not set up yet. You can write it yourself.',
            ], 503);
        }

        if ($followUp->meetingSummary) {
            return response()->json([
                'success' => false,
                'message' => 'This meeting already has a summary.',
            ], 422);
        }

        if ($followUp->next_follow_up_date && $followUp->next_follow_up_date->isFuture()) {
            return response()->json([
                'success' => false,
                'message' => 'A meeting can only be summarised once it has started.',
            ], 422);
        }

        // A button that can be pressed in a loop is a way to flood the
        // automation, and past a few tries another one will not help.
        if ($followUp->summary_retry_requested_at?->gt(now()->subMinutes(5))) {
            return response()->json([
                'success' => false,
                'message' => 'Already asked a moment ago. Give it a few minutes.',
            ], 429);
        }

        if ((int) $followUp->summary_retry_count >= 5) {
            return response()->json([
                'success' => false,
                'message' => 'Asked several times already. You can write the summary yourself.',
            ], 422);
        }

        try {
            $response = Http::timeout(15)->acceptJson()->post($url, [
                'type' => 'summary-retry',
                'followUpInformation' => [
                    'id' => $followUp->id,
                    'deal_id' => $followUp->deal_id,
                    'lead_id' => $followUp->lead_id,
                    'meeting_id' => $followUp->meeting_id,
                    'platform' => $followUp->location,
                    'meeting_link' => $followUp->meeting_link,
                    'meeting_type_id' => $followUp->meeting_type_id,
                    'next_follow_up_date' => $followUp->next_follow_up_date,
                    'duration' => $followUp->duration,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Meeting summary retry request failed', [
                'follow_up_id' => $followUp->id,
                'error' => $e->getMessage(),
            ]);
            $response = null;
        }

        if (! $response || ! $response->successful()) {
            return response()->json([
                'success' => false,
                'message' => 'The summary service did not accept the request. Try again later, or write it yourself.',
            ], 502);
        }

        $followUp->summary_retry_requested_at = now();
        $followUp->summary_retry_count = (int) $followUp->summary_retry_count + 1;
        $followUp->save();

        return response()->json([
            'success' => true,
            'message' => 'Asked for the summary again. It should arrive shortly.',
            'summary_retry_requested_at' => $followUp->summary_retry_requested_at,
            'summary_retry_count' => $followUp->summary_retry_count,
        ]);
    }

    /**
     * The signed-in user's own Zoho Calendar events for a month, shaped like
     * the rows `/account/my-calendar` returns.
     *
     * Matching that shape is the point: the meetings calendar already renders
     * an overlay of the viewer's other commitments, so Zoho events join it as
     * one more type rather than as a second parallel rendering path.
     *
     * A failure here answers with an empty list, not an error. The month grid
     * is useful without the overlay, and an unreachable third-party calendar
     * must not blank a page whose subject is the CRM's own meetings.
     */
    public function zohoEvents(Request $request, CalendarSyncService $syncService)
    {
        if (! FeatureFlags::enabled('integrations.zoho-calendar-sync')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $month = $this->resolveCalendarMonth($request->get('month'));

        // Padded a day either side for the same reason the meeting query is:
        // cells are placed by the viewer's local date, which can pull a
        // boundary event into the neighbouring month.
        $rows = $syncService->listUserEvents(
            (int) user()->id,
            $month->copy()->startOfMonth()->subDay(),
            $month->copy()->endOfMonth()->addDay(),
        );

        if ($rows === null) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $events = collect($rows)
            ->map(function (array $row) {
                // The contract carries times in two places: a flat
                // `start`/`end` pair and a `dateandtime` object. Prefer the
                // latter when present, since it is the one that names a zone.
                $start = $row['dateandtime']['start'] ?? $row['start'] ?? null;
                $end = $row['dateandtime']['end'] ?? $row['end'] ?? null;

                if (! $start) {
                    return null;
                }

                return [
                    'id' => $row['uid'] ?? null,
                    'title' => $row['title'] ?? null,
                    'start' => $start,
                    'end' => $end,
                    'event_type' => 'zoho',
                    'extendedProps' => [
                        'bg_color' => '#e04c3e',
                        'name' => $row['organizer'] ?? null,
                    ],
                ];
            })
            ->filter()
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $events]);
    }

    /**
     * The viewer's saved meeting filter views, plus anything shared with the
     * team. Shape matches the lead/task presenters, because one frontend
     * component renders all three.
     *
     * @return array<int, array<string, mixed>>
     */
    private function savedViewsForUser(int $userId): array
    {
        return MeetingSavedView::query()
            ->visibleTo($userId)
            ->with('owner:id,name')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (MeetingSavedView $view) => [
                'id' => $view->id,
                'name' => $view->name,
                'filters' => $view->filters,
                'visibility' => $view->visibility,
                'pinned' => $view->pinned,
                'is_owner' => (int) $view->user_id === $userId,
                'owner_name' => $view->owner?->name,
                'updated_at' => $view->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Ids of the viewer's next few meetings, soonest first — what the cards
     * above the list will show, and therefore what the list leaves out.
     *
     * Deliberately unfiltered and not tab-scoped: the strip answers "what is
     * next for me", which is a constant. Scoping it to the list's filters
     * would empty it the moment someone looked at Past meetings, which is
     * exactly when knowing what is next is most useful.
     *
     * Live meetings are included so the strip can call them out, but they
     * must not consume the "next up" slots: an in-progress meeting is
     * happening now, not next. The limit applies only to meetings that
     * have not started yet.
     *
     * @return array<int, int>
     */
    private function upcomingSoonIds(int $userId, MeetingBuckets $buckets, Carbon $now, bool $improved): array
    {
        $visible = function () use ($improved) {
            $query = MeetingVisibilityService::scopeAccessibleToUser(
                DealFollowUp::query(),
                user()
            );

            // Before the improvements the cards left out only cancelled
            // meetings; now they are exactly what the Upcoming tab lists
            // (still scheduled), which the bucket scope below already says.
            return $improved ? $query : $query->where('status', '!=', 'cancelled');
        };

        $liveIds = $visible()
            ->where(fn ($query) => $buckets->scopeLive($query))
            ->orderBy('next_follow_up_date', 'asc')
            ->pluck('id')
            ->all();

        // Still scheduled and not yet over, and not started: the same
        // Upcoming condition the list uses, so every card is a meeting the
        // Upcoming tab would have listed.
        $futureIds = $visible()
            ->where(fn ($query) => $buckets->scopeUpcoming($query))
            ->where('next_follow_up_date', '>', $now)
            ->orderBy('next_follow_up_date', 'asc')
            ->limit(self::UPCOMING_SOON_LIMIT)
            ->pluck('id')
            ->all();

        return array_values(array_unique([...$liveIds, ...$futureIds]));
    }

    /**
     * The cards themselves, for ids `upcomingSoonIds()` already settled on.
     *
     * Loading by id rather than re-running the window query is what keeps the
     * strip and the list in agreement: the list excluded exactly these rows,
     * so re-deriving them here could only introduce a disagreement.
     *
     * @param  array<int, int>  $ids
     * @param  array<int, string>  $eagerLoads
     * @return array<int, \App\Models\DealFollowUp>
     */
    private function upcomingSoon(array $ids, array $eagerLoads): array
    {
        if ($ids === []) {
            return [];
        }

        $records = DealFollowUp::with($eagerLoads)
            ->whereIn('id', $ids)
            ->orderBy('next_follow_up_date', 'asc')
            ->get();

        DealFollowUp::attachParticipantUsers($records);

        return $records->values()->all();
    }

    /**
     * People who appear on the viewer's visible meetings, as the named host
     * or as the person who booked it — the options for the host filter.
     *
     * Drawn from the meetings themselves rather than from the whole user
     * table, so the filter can't offer a name that would return nothing.
     */
    private function filterPeople(int $userId): array
    {
        $ids = MeetingVisibilityService::scopeAccessibleToUser(DealFollowUp::query(), user())
            ->selectRaw('COALESCE(host_id, added_by) as person_id')
            ->distinct()
            ->pluck('person_id')
            ->filter()
            ->values();

        return User::whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])
            ->values()
            ->toArray();
    }

    /**
     * One meeting, shaped exactly like a row of the index list.
     *
     * The calendar carries only enough per chip to draw it (time, location,
     * record name); opening one has to show the full meeting, and it may not
     * be on the list page currently loaded. Fetching it by id keeps that a
     * single small request instead of pulling the whole list back.
     */
    public function show(DealFollowUp $followUp)
    {
        abort_403($this->viewFollowUpPermission === 'none');

        // Visibility is the list's own rule, restated for one record — a
        // meeting you can't see on the index must not be readable by id.
        $visible = MeetingVisibilityService::scopeAccessibleToUser(
            DealFollowUp::query()->whereKey($followUp->getKey()),
            user()
        )->exists();

        abort_403(! $visible);

        $followUp->load([
            'deal:id,name,agent_id,value,currency_id,pipeline_stage_id,lead_id',
            'deal.leadStage:id,name,slug,label_color',
            'deal.contact:id,client_name,mobile,cell,office',
            'deal.currency:id,currency_symbol',
            'lead:id,client_name,client_email,salutation,company_name,mobile,cell,office',
            'addedBy:id,name,image',
            'host:id,name,image',
            'outcomeLoggedBy:id,name,image',
            'meetingType',
            'meetingSummary.editor',
        ]);

        DealFollowUp::attachParticipantUsers(collect([$followUp]));

        return response()->json([
            'success' => true,
            'data' => $followUp,
        ]);
    }

    /**
     * Return a deal's data sufficient for the SaveFollowup form (participants, watchers).
     * Called via AJAX when user selects a deal in the "Schedule Meeting" drawer.
     */
    public function getDealForScheduling(Deal $deal)
    {
        abort_403(
            $deal->next_follow_up !== 'yes'
            || ! MeetingVisibilityService::schedulableDealsQuery()
                ->where('id', $deal->id)
                ->exists()
        );

        $deal->load([
            'dealParticipants:id,name,image,email',
            'dealWatchers:id,name,image,email',
            'contact:id,client_name',
            'leadStage:id,name,slug,label_color',
            'currency:id,currency_symbol',
            // The agent is the deal's meeting owner — the redesigned schedule
            // dialog seeds the host from it and locks them into participants,
            // the same way the deal page's own dialog does.
            'leadAgent:id,user_id',
            'leadAgent.user:id,name',
        ]);

        $dealLead = $deal->lead_id
            ? Lead::with('contactMethods:id,lead_id,type,identifier')->find($deal->lead_id)
            : null;

        return response()->json([
            'success' => true,
            'data' => $deal,
            // Null when the deal has no lead: there is no one to check, and a
            // meeting on such a deal is not held back.
            'contact' => $dealLead ? MeetingContactability::forLead($dealLead) : null,
        ]);
    }

    /**
     * Leads to book a meeting against, searched on the server as the user
     * types in the schedule dialog.
     *
     * Matches name, company, email and phone, so two clients with the same
     * name can be told apart, and returns enough per row (company, phone,
     * owner) to do that on screen. Capped: the dialog is a picker, not a
     * list. With nothing typed it offers the most recently added.
     */
    public function searchLeads(Request $request)
    {
        abort_if(! $this->improved(), 404);
        abort_403(! in_array($this->addFollowUpPermission, ['all', 'added']));

        $term = trim((string) $request->query('q', ''));

        $query = MeetingVisibilityService::bookableLeadsQuery()
            ->with(['leadOwner:id,name', 'contactMethods:id,lead_id,type,identifier']);

        if ($term !== '') {
            // `%` and `_` typed by the user are text, not wildcards.
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('client_name', 'like', $like)
                    ->orWhere('company_name', 'like', $like)
                    ->orWhere('client_email', 'like', $like)
                    ->orWhere('mobile', 'like', $like)
                    ->orWhere('cell', 'like', $like);
            });
        } else {
            $query->reorder()->orderByDesc('id');
        }

        $leads = $query->limit(20)->get()->map(function (Lead $lead) {
            $contact = MeetingContactability::forLead($lead);

            return [
                'id' => $lead->id,
                'name' => $lead->client_name,
                'company' => $lead->company_name,
                // What to show on the row: the lead's own email and number,
                // else the first one found among their other contact methods.
                'email' => $lead->client_email ?: ($contact['emails'][0] ?? null),
                'phone' => $lead->mobile ?: ($lead->cell ?: ($contact['phones'][0] ?? null)),
                // Whether they can be reached at all, so the picker can say
                // so before a meeting is set up for someone nobody can call or email.
                'has_email' => $contact['emails'] !== [],
                'has_phone' => $contact['phones'] !== [],
                'owner' => $lead->leadOwner?->name,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $leads,
        ]);
    }

    /**
     * Return a lead's data sufficient for the SaveFollowup form (owner, related deals).
     * Called via AJAX when user selects a lead in the "Schedule Meeting" drawer.
     */
    public function getLeadForScheduling(Lead $lead)
    {
        $improved = $this->improved();

        // With the improvements: a lead is reachable through the viewer's lead
        // permission or through a deal they may schedule on.
        abort_403(
            ! ($improved
                ? MeetingVisibilityService::bookableLeadsQuery()
                : MeetingVisibilityService::schedulableLeadsQuery())
                ->where('id', $lead->id)
                ->exists()
        );

        $lead->load([
            'leadOwner:id,name,image,email',
            'contactMethods:id,lead_id,type,identifier',
        ]);

        // With the improvements: only deals the viewer may schedule on that
        // are still open (no outcome recorded yet — a won or lost deal is not
        // something a new meeting is about), with their stage, so two deals of
        // the same client can be told apart.
        // Before: every next-follow-up deal on the lead.
        $dealsForLead = $improved
            ? MeetingVisibilityService::schedulableDealsQuery()
                ->where('lead_id', $lead->id)
                ->whereNull('deals.outcome_status')
                ->addSelect('pipeline_stage_id')
                ->with('leadStage:id,name,label_color')
                ->get()
            : Deal::select('id', 'name')
                ->where('lead_id', $lead->id)
                ->where('next_follow_up', 'yes')
                ->orderBy('name')
                ->get();

        return response()->json([
            'success' => true,
            'data' => $lead,
            'deals_for_lead' => $dealsForLead,
            // How to reach them: the schedule dialog shows it with the lead
            // and holds the meeting back when the chosen method has no way
            // to reach them.
            'contact' => MeetingContactability::forLead($lead),
        ]);
    }

    /**
     * Reschedule an existing follow-up (date, time, and optionally duration).
     * Only the creator (added_by) or users with 'all' edit permission can reschedule.
     */
    public function reschedule(Request $request, DealFollowUp $followUp)
    {
        $this->editFollowUpPermission = user()->permission('edit_lead_follow_up');

        abort_403(! (
            $this->editFollowUpPermission == 'all'
            || ($this->editFollowUpPermission == 'added' && \App\Services\Visibility\FollowUpAccess::ownsOrManages($followUp, user()))
        ));

        $request->validate([
            'next_follow_up_date' => 'required|date_format:d-m-Y',
            'start_time' => 'required|date_format:H:i:s',
            'duration' => 'nullable|integer|min:5|max:480',
            'timezone' => [
                'nullable',
                'string',
                Rule::in(DateTimeZone::listIdentifiers()),
            ],
        ]);

        $newDateTime = UserTimezone::interpretWallClock(
            user(),
            company(),
            $request->next_follow_up_date.' '.$request->start_time,
            'd-m-Y H:i:s',
            $request->timezone
        );

        $followUp->next_follow_up_date = $newDateTime;
        $followUp->status = 'scheduled';

        if ($request->has('duration')) {
            $followUp->duration = $request->duration;
        }

        $followUp->save();

        app(CalendarSyncDispatcher::class)->scheduleSync($followUp->fresh());

        app(MeetingReminderSync::class)->syncFromFollowUp($followUp);

        return response()->json([
            'success' => true,
            'message' => 'Meeting rescheduled successfully.',
        ]);
    }

    /**
     * Manually record/confirm whether the client attended a meeting. Tri-state
     * (true/false/null) — this is never inferred automatically, only set by a
     * user after the fact. Same permission rule as reschedule(): the creator,
     * or a user with 'all' edit permission.
     */
    public function confirmAttendance(Request $request, DealFollowUp $followUp)
    {
        $this->editFollowUpPermission = user()->permission('edit_lead_follow_up');

        abort_403(! (
            $this->editFollowUpPermission == 'all'
            || ($this->editFollowUpPermission == 'added' && \App\Services\Visibility\FollowUpAccess::ownsOrManages($followUp, user()))
        ));

        $request->validate([
            'client_attended' => 'present|nullable|boolean',
        ]);

        if ($followUp->next_follow_up_date && $followUp->next_follow_up_date->isFuture()) {
            return response()->json([
                'success' => false,
                'message' => 'Attendance can only be recorded after the meeting time.',
            ], 422);
        }

        // $request->has() is true even for an explicit JSON null, so it can't
        // distinguish "clear it" from "set true/false" — read the raw value instead.
        $value = $request->input('client_attended');
        $followUp->client_attended = $value === null ? null : (bool) $value;
        $followUp->save();

        return response()->json([
            'success' => true,
            'client_attended' => $followUp->client_attended,
            'message' => 'Attendance updated.',
        ]);
    }
}
