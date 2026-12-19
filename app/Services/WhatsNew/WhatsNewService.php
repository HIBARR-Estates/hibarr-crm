<?php

namespace App\Services\WhatsNew;

use App\Models\Deal;
use App\Models\FeatureAnnouncement;
use App\Models\Lead;
use App\Models\User;
use App\Models\UserFeatureAnnouncement;
use App\Models\UserProductTour;
use App\Services\PermissionService;
use App\Support\FeatureFlags;
use App\Support\WhatsNew\TourRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What's New: which announcements a user may see, which are new for them,
 * the sidebar count and nav badges, and recording that they opened an entry
 * or started its tour.
 *
 * "New" for a user means all of:
 *  - published, and inside its new window (new_for_days, default 14);
 *  - published after the user's account was created (a new user is not shown
 *    the back catalogue as new);
 *  - not opened and its tour not started from What's New;
 *  - its tour not already completed or skipped (user_product_tours).
 * The sidebar count is the number of entries that are new; it drops as each
 * one is opened.
 */
class WhatsNewService
{
    private const VERSION_KEY = 'whats_new:version';

    public static function bumpVersion(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::uuid());
    }

    public static function forgetUserSummary(int $userId): void
    {
        Cache::forever(self::userVersionKey($userId), (string) Str::uuid());
    }

    private static function userVersionKey(int $userId): string
    {
        return "whats_new:user_version:{$userId}";
    }

    /**
     * Cached per user: entries and interactions change only through this class
     * (which bumps the versions), flags are part of the key, and the TTL covers
     * windows and badges that expire with time.
     *
     * @return array{unseenCount: int, navBadges: array<int, string>, banner: array{slug: string, kind: string, category: string, moreCount: int}|null}
     */
    public function summaryFor(User $user): array
    {
        $key = implode(':', [
            'whats_new:summary',
            $user->id,
            Cache::get(self::VERSION_KEY, '0'),
            Cache::get(self::userVersionKey((int) $user->id), '0'),
            md5((string) json_encode(FeatureFlags::forInertia())),
            // Entries are gated by permission and audience (role), so a change to
            // either shows up on the next request instead of after the TTL.
            md5((string) json_encode([$user->permissionMap(), $user->roles->pluck('name')->sort()->values()])),
        ]);

        return Cache::remember($key, (int) config('whats-new.cache_ttl', 300), function () use ($user) {
            $now = now();
            $visible = $this->visibleFor($user, $now);
            $interactions = $this->interactionsFor($user);
            $seenTours = UserProductTour::seenTourIdsForUser((int) $user->id);

            $new = $visible->filter(
                fn (FeatureAnnouncement $a) => $this->isNewFor($a, $user, $interactions->get($a->id), $seenTours, $now)
            )->values();

            return [
                'unseenCount' => $new->count(),
                'navBadges' => $this->navBadges($visible, $user, $now),
                'banner' => $this->banner($new, $interactions),
            ];
        });
    }

    /**
     * Published entries this user may see, newest first.
     *
     * @return Collection<int, FeatureAnnouncement>
     */
    public function visibleFor(User $user, ?Carbon $now = null): Collection
    {
        return FeatureAnnouncement::query()
            ->published($now ?? now())
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (FeatureAnnouncement $a) => $this->gatePasses($a, $user))
            ->values();
    }

    public function gatePasses(FeatureAnnouncement $announcement, User $user): bool
    {
        if ($announcement->feature_flag && ! FeatureFlags::enabled($announcement->feature_flag)) {
            return false;
        }

        if ($announcement->permission && ! TourRegistry::hasAccess($user, $announcement->permission)) {
            return false;
        }

        return TourRegistry::audienceMatches($announcement->audience, $user);
    }

    /**
     * @param  array<int, string>  $seenTours
     */
    public function isNewFor(
        FeatureAnnouncement $announcement,
        User $user,
        ?UserFeatureAnnouncement $interaction,
        array $seenTours,
        ?Carbon $now = null,
    ): bool {
        $now ??= now();

        if ($announcement->published_at->gt($now) || $now->gte($announcement->newUntil())) {
            return false;
        }

        if ($user->created_at && $announcement->published_at->lt($user->created_at)) {
            return false;
        }

        if ($interaction && ($interaction->opened_at || $interaction->tour_started_at)) {
            return false;
        }

        return ! ($announcement->tour_id && in_array($announcement->tour_id, $seenTours, true));
    }

    /**
     * The entry the top-of-page banner announces (crm.whats-new-banner): the
     * newest entry that is new for the user. Only that one, so there is never
     * a queue on screen: when the user closes it, older new entries do not take
     * its place, and a newer release replaces it. Closing the banner is not
     * reading the entry, so it stays new in the count and on the page.
     * Reading is different: once the newest entry is opened it is no longer new,
     * so the next-oldest entry the user has not read (and has not closed the
     * banner for) becomes the banner. That is intended: an unread feature is
     * still unannounced, and each one is announced once at most.
     *
     * @param  Collection<int, FeatureAnnouncement>  $new  entries that are new for the user, newest first
     * @param  Collection<int, UserFeatureAnnouncement>  $interactions  keyed by announcement id
     * @return array{slug: string, kind: string, category: string, moreCount: int}|null
     */
    public function banner(Collection $new, Collection $interactions): ?array
    {
        if (! FeatureFlags::enabled('crm.whats-new-banner')) {
            return null;
        }

        $newest = $new->first();

        if (! $newest || $interactions->get($newest->id)?->banner_dismissed_at) {
            return null;
        }

        return [
            'slug' => $newest->slug,
            'kind' => $newest->kind,
            'category' => $newest->category,
            'moreCount' => $new->count() - 1,
        ];
    }

    /**
     * Sidebar keys whose "New" badge is still live. A badge ends after the
     * nav_badge_until day in the company's timezone, for everyone at once;
     * clicking the item does not clear it.
     *
     * @param  Collection<int, FeatureAnnouncement>  $visible
     * @return array<int, string>
     */
    public function navBadges(Collection $visible, User $user, ?Carbon $now = null): array
    {
        $timezone = $user->company?->timezone ?: config('app.timezone');
        $today = ($now ?? now())->copy()->setTimezone($timezone)->toDateString();

        return $visible
            ->filter(fn (FeatureAnnouncement $a) => $a->nav_key
                && $a->nav_badge_until
                && $a->nav_badge_until->toDateString() >= $today)
            ->pluck('nav_key')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, UserFeatureAnnouncement> keyed by announcement id
     */
    public function interactionsFor(User $user): Collection
    {
        return UserFeatureAnnouncement::where('user_id', $user->id)
            ->get()
            ->keyBy('feature_announcement_id');
    }

    /**
     * The entries as sent to the What's New page.
     *
     * @return array<int, array<string, mixed>>
     */
    public function entriesFor(User $user): array
    {
        $now = now();
        $interactions = $this->interactionsFor($user);
        $seenTours = UserProductTour::seenTourIdsForUser((int) $user->id);

        return $this->visibleFor($user, $now)
            ->map(function (FeatureAnnouncement $a) use ($user, $interactions, $seenTours, $now) {
                $interaction = $interactions->get($a->id);
                $tourAvailable = $a->tour_id && TourRegistry::availableTo($a->tour_id, $user);

                return [
                    'id' => $a->id,
                    'slug' => $a->slug,
                    'category' => $a->category,
                    'kind' => $a->kind,
                    'tourId' => $tourAvailable ? $a->tour_id : null,
                    'targetUrl' => $a->target_url,
                    'navKey' => $a->nav_key,
                    'publishedAt' => $a->published_at->toIso8601String(),
                    'guideSteps' => $a->guide_steps,
                    'isHighlighted' => $a->is_highlighted,
                    'isNew' => $this->isNewFor($a, $user, $interaction, $seenTours, $now),
                    'opened' => (bool) $interaction?->opened_at,
                ];
            })
            ->values()
            ->all();
    }

    public function findVisible(User $user, string $slug): ?FeatureAnnouncement
    {
        $announcement = FeatureAnnouncement::query()->published()->where('slug', $slug)->first();

        return $announcement && $this->gatePasses($announcement, $user) ? $announcement : null;
    }

    public function markOpened(User $user, FeatureAnnouncement $announcement): UserFeatureAnnouncement
    {
        return $this->touch($user, $announcement, 'opened_at');
    }

    public function markTourStarted(User $user, FeatureAnnouncement $announcement): UserFeatureAnnouncement
    {
        return $this->touch($user, $announcement, 'tour_started_at');
    }

    /** The user closed (or followed) the banner. Does not count as opening the entry. */
    public function markBannerDismissed(User $user, FeatureAnnouncement $announcement): UserFeatureAnnouncement
    {
        return $this->touch($user, $announcement, 'banner_dismissed_at');
    }

    /**
     * First time only: later opens keep the original timestamp. Safe when two
     * requests race (two tabs, a double-click): the insert ignores the unique
     * (user_id, feature_announcement_id) row the other request made, and the
     * update only fills the column while it is still empty.
     */
    private function touch(User $user, FeatureAnnouncement $announcement, string $column): UserFeatureAnnouncement
    {
        $key = [
            'user_id' => $user->id,
            'feature_announcement_id' => $announcement->id,
        ];
        $now = now();

        UserFeatureAnnouncement::query()->insertOrIgnore($key + ['created_at' => $now, 'updated_at' => $now]);

        $filled = UserFeatureAnnouncement::query()
            ->where($key)
            ->whereNull($column)
            ->update([$column => $now, 'updated_at' => $now]);

        // Query-builder writes skip the model's saved() hook, so clear the cached summary here.
        if ($filled > 0) {
            self::forgetUserSummary((int) $user->id);
        }

        return UserFeatureAnnouncement::query()->where($key)->firstOrFail();
    }

    /**
     * Where to run a tour for this user: its page for a 'url' tour; for a
     * 'record' tour, the user's most recently updated deal or lead they may
     * view. Null when the tour isn't available to them or there is no record.
     */
    public function tourTargetUrl(User $user, string $tourId): ?string
    {
        if (! TourRegistry::availableTo($tourId, $user)) {
            return null;
        }

        $tour = TourRegistry::get($tourId);

        if (($tour['launch'] ?? null) === TourRegistry::LAUNCH_URL) {
            return $tour['url'] ?? null;
        }

        return match ($tour['record'] ?? null) {
            'deal' => $this->latestDealUrl($user),
            'lead' => $this->latestLeadUrl($user),
            default => null,
        };
    }

    private function latestDealUrl(User $user): ?string
    {
        $query = Deal::query()->select('deals.id')->orderByDesc('deals.updated_at')->orderByDesc('deals.id');

        // Same scope as the Deals index (DealController), so the deal opened is one the user can open.
        PermissionService::applyScope($query, $user, 'view_deals', [
            'added' => 'deals.added_by',
            'owned' => function ($q, $user) {
                $q->where(function ($query) use ($user) {
                    $query->whereHas('leadAgent', fn ($q) => $q->where('user_id', $user->id))
                        ->orWhereHas('dealParticipants', fn ($q) => $q->where('users.id', $user->id))
                        ->orWhereHas('dealWatchers', fn ($q) => $q->where('users.id', $user->id));
                });
            },
        ]);

        $id = $query->value('deals.id');

        return $id ? '/account/deals/'.$id : null;
    }

    private function latestLeadUrl(User $user): ?string
    {
        $query = Lead::query()->select('leads.id')->orderByDesc('leads.updated_at')->orderByDesc('leads.id');

        // Same rules as LeadContactController::show.
        PermissionService::applyScope($query, $user, 'view_lead', [
            'added' => 'leads.added_by',
            'owned' => 'leads.lead_owner',
        ]);

        $id = $query->value('leads.id');

        return $id ? '/account/lead-contact/'.$id : null;
    }
}
