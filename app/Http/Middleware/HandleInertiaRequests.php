<?php

namespace App\Http\Middleware;

use App\Email\EmailFeature;
use App\Models\UserNotificationAlertSetting;
use App\Models\SoftphoneCallPoolAgent;
use App\Models\UserProductTour;
use App\Services\EmployeeImpersonationService;
use App\Services\I18nTranslationService;
use App\Services\WhatsNew\WhatsNewService;
use App\Support\AgentWorkspaceAccess;
use App\Support\AppBuild;
use App\Support\FeatureFlags;
use App\Support\UserTimezone;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * RTL locales for right-to-left text direction
     */
    // None of the four supported languages (en, de, ru, tr) are RTL
    protected array $rtlLocales = [];

    /**
     * Mix layout unless APP_BUNDLER=vite (the Docker image sets that).
     */
    public function rootView(Request $request): string
    {
        return config('app.bundler') === 'vite'
            ? 'layouts.inertia_vite'
            : 'layouts.inertia_alt';
    }

    /**
     * Determines the current asset version.
     */
    public function version(Request $request): ?string
    {
        return AppBuild::id() ?? parent::version($request);
    }

    /**
     * Defines the props that are shared by default.
     */
    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            'auth' => fn () => [
                'user' => auth()->user() ? $this->getUserWithLeadAgentId() : null,
                'permissions' => function_exists('user') ? $this->getAllPermissions() : [],
                'modules' => function_exists('user_modules') ? user_modules() : [],
                'isPartnerOnly' => \App\Support\PartnerRole::isPartnerOnly(auth()->user()),
            ],
            'default_currency_symbol' => fn () => $this->getDefaultCurrencySymbol(),
            'default_currency_code' => fn () => $this->getDefaultCurrencyCode(),
            // countries / currencies: page props or GET /account/api/form-data/{type} (Task B3)
            'errors' => fn () => $request->session()->get('errors')
                ? $request->session()->get('errors')->getBag('default')->getMessages()
                : (object) [],
            'flash' => [
                'property' => fn () => $request->session()->get('property'),
                'message' => fn () => $request->session()->get('message'),
                'error' => fn () => $request->session()->get('error'),
                'success' => fn () => $request->session()->get('success'),
            ],
            'csrf_token' => csrf_token(),
            'app_url' => config('app.url'),
            'appEnv' => fn () => config('app.env'),
            'appBuildId' => fn () => AppBuild::clientId(),
            'company' => fn () => function_exists('companyOrGlobalSetting') ? companyOrGlobalSetting() : null,
            'appName' => fn () => function_exists('companyOrGlobalSetting')
                ? (companyOrGlobalSetting()->app_name ?? config('app.name'))
                : config('app.name'),
            // The company logo made for dark backgrounds (the agent workspace's navy band); null until one is uploaded.
            'companyLogoOnDark' => fn () => function_exists('companyOrGlobalSetting') && companyOrGlobalSetting()?->logo
                ? companyOrGlobalSetting()->dark_logo_url
                : null,
            'appTheme' => fn () => function_exists('companyOrGlobalSetting') ? companyOrGlobalSetting() : null,
            'notificationAlertSettings' => fn () => $request->user()
                ? Inertia::defer(fn () => UserNotificationAlertSetting::forUser((int) $request->user()->id))
                : null,
            // Permissions/modules live on auth.*; sidebar keeps only sidebar-specific extras.
            'sidebar' => [
                'unreadMessagesCount' => fn () => function_exists('user') && user() ? $this->getUnreadMessagesCount() : 0,
                'customLinks' => fn () => function_exists('user') ? $this->getCustomLinks() : [],
                'worksuitePlugins' => fn () => function_exists('user') ? $this->getWorksuitePlugins() : [],
            ],
            'currentRouteName' => $request->route() ? $request->route()->getName() : '',
            'pipelines' => fn () => $this->getPipelines(),

            // Internationalization props (dictionaries load via GET /account/api/i18n/{locale}.json)
            'locale' => fn () => $this->getCurrentLocale(),
            'isRtl' => fn () => $this->isRtlLocale(),
            'availableLocales' => fn () => app(I18nTranslationService::class)->getAvailableLocales(),
            'featureFlags' => fn () => FeatureFlags::forInertia(),
            // Whether the signed-in user is in an agent team (gates the "share with my team" option on saved views).
            'hasAgentTeam' => fn () => $request->user() !== null
                && app(\App\Services\Visibility\RecordVisibility::class)->teamOf((int) $request->user()->id) !== null,
            // The Calls menu for a non-manager whose team lets them see teammates' calls (crm.team-calls).
            'canViewTeamCalls' => fn () => $request->user() !== null
                && \App\Support\CallAccess::teamCallUserIds($request->user()) !== [],
            // Null unless the flag is on and this user is allowlisted. The flag
            // check is first so a disabled module never touches the allowlist.
            'emailMailbox' => fn () => EmailFeature::enabled() && EmailFeature::enabledFor($request->user())
                ? ['settingsUrl' => '/account/settings/mailbox']
                : null,
            // Admins manage the pilot list while the flag is on, even before they are listed.
            // Null while crm.agent-workspace is off. url is set for people with
            // access (the sidebar's Agent switch); manageUrl for admins (the
            // access list), who manage it whether or not they have access.
            'agentWorkspace' => fn () => $this->getAgentWorkspace($request),
            // Null unless the user is in a department picked for the marketing
            // lead flow (Lead settings); the leads list and sidebar offer it then.
            'marketingLeadIntake' => fn () => $this->canUseMarketingLeadIntake($request),
            // What's New sidebar entry: unread count and nav "New" badges. Null while
            // crm.whats-new is off or for guests. Cached per user in WhatsNewService.
            'whatsNew' => fn () => $this->getWhatsNew($request),
            'emailPilot' => fn () => EmailFeature::enabled() && $request->user()?->hasRole('admin')
                ? ['manageUrl' => '/account/settings/email-pilot']
                : null,
            'impersonation' => fn () => session()->has(EmployeeImpersonationService::SESSION_ID)
                ? ['active' => true]
                : null,
            'viewerTimezone' => fn () => UserTimezone::forViewer(
                $request->user(),
                function_exists('company') ? company() : null
            ),
            'integrationsHubUrl' => fn () => $this->getIntegrationsHubUrl(),
            'posthog' => fn () => $this->getPostHogConfig(),
            'pipelineCategoryScopeMap' => fn () => $this->getPipelineCategoryScopeMap($request),
            'pipelineFieldScopeMap' => fn () => $this->getPipelineFieldScopeMap($request),
            'stages' => fn () => $this->getPipelineStages($request),
        ]);
    }

    private function canUseMarketingLeadIntake(Request $request): bool
    {
        try {
            return \App\Support\MarketingLeadIntake::allows($request->user());
        } catch (\Illuminate\Database\QueryException) {
            // Before the lead origins migration has run.
            return false;
        }
    }

    /**
     * @return array{url: string|null, manageUrl: string|null}|null
     */
    private function getAgentWorkspace(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null || ! AgentWorkspaceAccess::enabled()) {
            return null;
        }

        $url = AgentWorkspaceAccess::allows($user) ? '/agent/today' : null;
        $manageUrl = AgentWorkspaceAccess::canManage() ? '/account/settings/agent-workspace-access' : null;

        return $url === null && $manageUrl === null ? null : ['url' => $url, 'manageUrl' => $manageUrl];
    }

    /**
     * Routes whose UI actually consumes pipeline scope data (deal show/edit/create
     * and the boards that embed the deal save modal). Kept narrow so the scope
     * resolver isn't queried on every Inertia response.
     */
    private function routeNeedsPipelineScopeData(Request $request): bool
    {
        $routeName = $request->route()?->getName();

        if (! $routeName) {
            return false;
        }

        return str_starts_with($routeName, 'deals.') || str_starts_with($routeName, 'leadboards.');
    }

    private function getPipelineCategoryScopeMap(Request $request): array
    {
        try {
            if (! $this->routeNeedsPipelineScopeData($request) || ! function_exists('company') || ! company()) {
                return [];
            }

            return app(\App\Services\PipelineScopeResolverService::class)
                ->buildCategoryScopeMapForCompany(company()->id);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to build pipeline category scope map for Inertia share', [
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }

    private function getPipelineFieldScopeMap(Request $request): array
    {
        try {
            if (! $this->routeNeedsPipelineScopeData($request) || ! function_exists('company') || ! company()) {
                return [];
            }

            return app(\App\Services\PipelineScopeResolverService::class)
                ->buildFieldScopeMapForCompany(company()->id);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to build pipeline field scope map for Inertia share', [
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }

    private function getPipelineStages(Request $request): array
    {
        try {
            if (! $this->routeNeedsPipelineScopeData($request) || ! function_exists('company') || ! company()) {
                return [];
            }

            return \App\Models\PipelineStage::query()
                ->select('id', 'name', 'priority', 'lead_pipeline_id', 'label_color')
                ->orderBy('priority')
                ->orderBy('id')
                ->get()
                ->toArray();
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to load pipeline stages for Inertia share', [
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Get default currency symbol safely
     */
    private function getDefaultCurrencySymbol(): ?string
    {
        try {
            $company = function_exists('company') ? company() : null;

            if (! $company || ! $company->currency) {
                return null;
            }

            return $company?->currency?->currency_symbol;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get default currency code safely
     */
    private function getDefaultCurrencyCode(): ?string
    {
        try {
            $company = function_exists('company') ? company() : null;

            if (! $company || ! $company->currency) {
                return null;
            }

            return $company?->currency?->currency_code;
        } catch (\Exception $e) {
            return null;
        }
    }

    private function getUnreadMessagesCount(): int
    {
        // Return unread messages count - implement based on your message system
        return 0; // Placeholder
    }

    /**
     * Client-side PostHog config, or null when no key is configured.
     *
     * Null rather than an empty key so the frontend has one thing to check —
     * an unconfigured environment does not load the library at all.
     *
     * Carries no user data itself — just the key and host. Identity is taken
     * from the `auth.user` prop that is already shared with every page, so
     * there is one definition of "who is logged in" rather than a second copy
     * that can drift out of step with it.
     *
     * What the frontend then sends about that user (currently name and email,
     * as staff PII to a third-party processor) is decided in
     * resources/js/lib/analytics.ts — see the note on personTraits().
     *
     * @return array{key: string, host: string}|null
     */
    private function getPostHogConfig(): ?array
    {
        $key = config('services.posthog.key');

        if (empty($key)) {
            return null;
        }

        return [
            'key' => $key,
            'host' => config('services.posthog.host'),
        ];
    }

    /**
     * Auth user payload for Inertia, with computed display-only fields.
     *
     * Clone before setAttribute so those keys never dirty the live
     * auth/session User (they are not users columns).
     */
    /**
     * @return array{url: string, unseenCount: int, navBadges: array<int, string>}|null
     */
    private function getWhatsNew(Request $request): ?array
    {
        $user = $request->user();

        if (! $user || ! FeatureFlags::enabled('crm.whats-new')) {
            return null;
        }

        try {
            return ['url' => '/account/whats-new'] + app(WhatsNewService::class)->summaryFor($user);
        } catch (\Throwable $e) {
            // Never break page chrome over a badge (e.g. the tables are not migrated yet).
            report($e);

            return ['url' => '/account/whats-new', 'unseenCount' => 0, 'navBadges' => []];
        }
    }

    private function getUserWithLeadAgentId()
    {
        $user = auth()->user()->load(['roles', 'employeeDetail.designation']);
        $shared = clone $user;

        // Append the first lead_agent id for this user (used by invitation feature)
        $leadAgent = \App\Models\LeadAgent::where('user_id', $user->id)->first();
        $shared->setAttribute('lead_agent_id', $leadAgent?->id);

        // Used by integrations feature UIs to decide whether to show an integration badge.
        $shared->setAttribute('has_zoho_profile', ! empty($user->employeeDetail?->zoho_id));

        // Drives ProductTour auto-launch (useProductTour). Per-tourId so list
        // tours do not share seen-state with deal/lead detail tours.
        $shared->setAttribute(
            'seen_product_tours',
            UserProductTour::seenTourIdsForUser((int) $user->id)
        );

        $isOnCallList = false;
        if (! empty($user->company_id)) {
            try {
                $isOnCallList = SoftphoneCallPoolAgent::isUserEligibleToReceiveCalls((int) $user->company_id, (int) $user->id);
            } catch (\Throwable) {
                $isOnCallList = false;
            }
        }
        $shared->setAttribute('is_on_call_list', $isOnCallList);

        return $shared;
    }

    /**
     * URL for the Hibarr Integrations Hub, environment-aware.
     */
    private function getIntegrationsHubUrl(): string
    {
        return app()->environment('production')
            ? 'https://integrations.hibarr.de'
            : 'https://integrations.staging.hibarr.de';
    }

    private function getCustomLinks(): array
    {
        // Return custom links based on your system
        return []; // Placeholder
    }

    private function getWorksuitePlugins(): array
    {
        // Return worksuite plugins
        return []; // Placeholder
    }

    /**
     * Get pipelines for sidebar navigation
     */
    private function getPipelines(): array
    {
        try {
            if (! function_exists('user') || ! user()) {
                return [];
            }

            $query = \App\Models\LeadPipeline::has('stages')
                ->visibleInSystem()
                ->select('id', 'name', 'default');

            if (FeatureFlags::enabled('crm.pipeline-nav-visibility')) {
                $query->visibleInNav();
            }

            return $query->get()->toArray();
        } catch (\Exception $e) {
            return [];
        }
    }

    private function getAllPermissions()
    {
        if (! function_exists('user') || ! user()) {
            return [];
        }

        // // Get all permissions for the user in a single query
        // // This joins user_permissions -> permissions -> permission_types
        // $userPermissions = \App\Models\UserPermission::join('permissions', 'user_permissions.permission_id', '=', 'permissions.id')
        //     ->join('permission_types', 'user_permissions.permission_type_id', '=', 'permission_types.id')
        //     ->where('user_permissions.user_id', user()->id)
        //     ->select('permissions.name as permission_name', 'permission_types.name as permission_type')
        //     ->pluck('permission_type', 'permission_name')
        //     ->toArray();

        // Byte-for-byte the query User::permissionMap() already runs and memoizes
        // for the request, so reuse it rather than paying for it twice on every
        // Inertia page. (permissionMap keeps the first row per permission where
        // this used to keep the last — user_permissions has no duplicate
        // (user_id, permission_id) pairs, so the two agree.)
        $userPermissions = user()->permissionMap();

        // Get all possible permissions to ensure we return a complete list
        // We cache this query as the list of all permissions rarely changes
        $allPermissions = cache()->remember('all_permissions_list', 60 * 60 * 24, function () {
            return \App\Models\Permission::pluck('name')->toArray();
        });

        $permissions = [];

        // Map permissions: use the user's specific permission type if it exists, otherwise default to 'none' (or 4/5 depending on your logic)
        // Assuming 'none' or a specific ID represents no permission.
        // Based on your previous code, it seems you want the permission type name (e.g., 'all', 'added', 'owned', 'both', 'none')
        foreach ($allPermissions as $permissionName) {
            $permissions[$permissionName] = $userPermissions[$permissionName] ?? 'none';
        }

        return $permissions;
    }

    /**
     * Get current locale from user preference or session
     */
    private function getCurrentLocale(): string
    {
        // Priority: User preference > Session > App default
        if (function_exists('user') && user() && user()->locale) {
            return user()->locale;
        }

        return session('locale', app()->getLocale());
    }

    /**
     * Check if current locale is RTL
     */
    private function isRtlLocale(): bool
    {
        return in_array($this->getCurrentLocale(), $this->rtlLocales);
    }
}
