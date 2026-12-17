<?php

namespace App\Services\Visibility;

use App\Models\User;
use App\Support\CallAccess;
use App\Support\FeatureFlags;
use Illuminate\Http\Request;

/**
 * The Mine / Team / All pills on the leads, tasks, meetings, calls and deals lists.
 *
 * The pills only NARROW what the role scope and team grants already let the viewer see; they
 * never widen it. "Team" lists teammates' records and never the viewer's own (a record that
 * is also the viewer's, e.g. a lead they manage as relationship manager, stays under Mine).
 * "All" exists only for a role whose view scope is `all`.
 *
 * Leads add two narrower pills, each shown only when it has something in it: "Referred by me"
 * (leads whose referrer is the viewer's lead agent, crm.lead-referrer-access) and "As
 * relationship manager" (leads the viewer is an active RM of, crm.lead-relationship-managers).
 *
 * The last pill the viewer picked is remembered per page in a cookie the browser writes
 * (`hibarr_scope_<page>` = `<userId>:<pill>`, see EncryptCookies); no cookie → Mine.
 *
 * Behind `crm.record-scope-pills`: while it is off, nothing here is active and the lists keep
 * today's unfiltered behaviour.
 */
final class RecordScope
{
    public const PARAM = 'record_scope';

    public const MINE = 'mine';

    public const TEAM = 'team';

    public const ALL = 'all';

    /** Leads only: the leads the viewer referred. */
    public const REFERRED = 'referred';

    /** Leads only: the leads the viewer is relationship manager of. */
    public const MANAGED = 'managed';

    /** The role permission whose `all` value means "may list everyone's records". */
    private const VIEW_PERMISSION = [
        'leads' => 'view_lead',
        'deals' => 'view_deals',
        'tasks' => 'view_tasks',
        'meetings' => 'view_lead_follow_up',
    ];

    public static function enabled(): bool
    {
        return FeatureFlags::enabled('crm.record-scope-pills');
    }

    public static function cookieName(Entity $entity): string
    {
        return 'hibarr_scope_'.$entity->value;
    }

    /**
     * @return array{pills: list<string>, team: array{id: int, name: string}|null}
     */
    public static function options(User $user, Entity $entity, ?bool $seesAll = null): array
    {
        $rv = app(RecordVisibility::class);
        $pills = [self::MINE];
        $team = null;

        if ($entity === Entity::Leads) {
            $me = (int) $user->id;
            if (LeadAccess::referrerAccessEnabled() && $rv->hasReferredLeads($me)) {
                $pills[] = self::REFERRED;
            }
            // An `added` role scope never shows RM leads, so the pill would always be empty.
            if ($rv->rmEnabled()
                && in_array((string) $user->permission('view_lead'), ['owned', 'both', 'all'], true)
                && $rv->managedLeadIdList($me) !== []) {
                $pills[] = self::MANAGED;
            }
        }

        $mates = $entity === Entity::Calls
            ? CallAccess::teamCallUserIds($user)
            : $rv->teammateIds($user, $entity, Ability::View);

        if ($mates !== []) {
            $pills[] = self::TEAM;
            $info = $rv->teamOf((int) $user->id);
            if ($info !== null) {
                $team = ['id' => (int) $info['team_id'], 'name' => (string) $info['name']];
            }
        }

        $seesAll ??= $entity === Entity::Calls
            ? CallAccess::canManageCalls($user)
            : (isset(self::VIEW_PERMISSION[$entity->value])
                && (string) $user->permission(self::VIEW_PERMISSION[$entity->value]) === 'all');
        if ($seesAll) {
            $pills[] = self::ALL;
        }

        return ['pills' => $pills, 'team' => $team];
    }

    /**
     * The pill a list page opens on: an explicit `record_scope` it was asked for, else the one
     * remembered in the cookie, else Mine. Null while the feature is off.
     */
    public static function active(Request $request, User $user, Entity $entity, ?bool $seesAll = null, string $default = self::MINE): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $pills = self::options($user, $entity, $seesAll)['pills'];

        $asked = $request->input(self::PARAM);
        if (is_string($asked) && in_array($asked, $pills, true)) {
            return $asked;
        }

        $remembered = (string) $request->cookies->get(self::cookieName($entity), '');
        [$ownerId, $pill] = array_pad(explode(':', $remembered, 2), 2, '');
        if ((int) $ownerId === (int) $user->id && in_array($pill, $pills, true)) {
            return $pill;
        }

        return in_array($default, $pills, true) ? $default : self::MINE;
    }

    /**
     * What the query layer filters by: only a pill the page asked for explicitly (the page
     * controller merges its resolved one into the request), validated against what the viewer
     * may use. Lets other callers of the same services, which never send one, stay unfiltered.
     */
    public static function requested(Request $request, User $user, Entity $entity, ?bool $seesAll = null): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $asked = $request->input(self::PARAM);

        return is_string($asked) && in_array($asked, self::options($user, $entity, $seesAll)['pills'], true)
            ? $asked
            : null;
    }

    /**
     * The Inertia prop the pills render from, or null when the feature is off. Also merges the
     * resolved pill into the request so the page's own queries filter by it.
     *
     * @return array{active: string, pills: list<string>, team: array{id: int, name: string}|null, userId: int}|null
     */
    public static function forPage(Request $request, User $user, Entity $entity, ?bool $seesAll = null, string $default = self::MINE): ?array
    {
        $active = self::active($request, $user, $entity, $seesAll, $default);
        if ($active === null) {
            return null;
        }

        $request->merge([self::PARAM => $active]);

        return [
            'active' => $active,
            'userId' => (int) $user->id,
        ] + self::options($user, $entity, $seesAll);
    }

    /**
     * Tasks: the pill IS the quick filter (all / mine / team / byme / open ...), so the page
     * opens on the one asked for, else the one remembered, else "Assigned to me". Merges it
     * into the request as `quick_filter` so the list, its counts and the bulk actions agree.
     *
     * @return array{active: string, pills: list<string>, team: array{id: int, name: string}|null, userId: int}|null
     */
    public static function forTasksPage(Request $request, User $user): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $options = self::options($user, Entity::Tasks);
        $allowed = ['all', 'mine', 'byme', 'open', 'today', 'overdue', 'mentioned'];
        if ($options['team'] !== null) {
            $allowed[] = self::TEAM;
        }

        $asked = $request->input('quick_filter');
        $active = is_string($asked) && in_array($asked, $allowed, true) ? $asked : null;

        if ($active === null) {
            [$ownerId, $remembered] = array_pad(
                explode(':', (string) $request->cookies->get(self::cookieName(Entity::Tasks), ''), 2),
                2,
                ''
            );
            if ((int) $ownerId === (int) $user->id && in_array($remembered, $allowed, true)) {
                $active = $remembered;
            }
        }

        $active ??= self::MINE;
        $request->merge(['quick_filter' => $active]);

        return ['active' => $active, 'userId' => (int) $user->id] + $options;
    }
}
