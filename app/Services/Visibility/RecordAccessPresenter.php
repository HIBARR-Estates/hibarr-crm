<?php

namespace App\Services\Visibility;

use App\Models\Deal;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\FeatureFlags;

/**
 * What the signed-in user may DO with one record, computed on the server so the UI never has
 * to re-implement the role / team / relationship-manager rules (it used to mirror the role
 * scope string only, which offered Edit and Delete to a View-level teammate and hid Edit from
 * a Manage-level one).
 *
 * Built from the same gates the endpoints enforce (PermissionService::checkAccess with the
 * Access classes), so there is no second copy of the rules to drift. Behind
 * `crm.record-access-ui`: null while off, and the pages then keep their role-based gates.
 *
 * Shape: {can_view, can_edit, can_delete, can_transfer, via, team}
 *  - via:  admin | role | owner | added | assignee | agent | participant | watcher | rm | team | null
 *  - team: {id, name, level} when the access comes through the viewer's agent team, else null.
 */
final class RecordAccessPresenter
{
    public static function enabled(): bool
    {
        $rv = app(RecordVisibility::class);

        return FeatureFlags::enabled('crm.record-access-ui') && ($rv->teamsEnabled() || $rv->rmEnabled());
    }

    /** @return array<string, mixed>|null */
    public function forLead(Lead $lead, User $user): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $rules = ['added' => 'added_by', 'owned' => LeadAccess::OWNER_RULE];
        $canEdit = PermissionService::checkAccess($user, 'edit_lead', $lead, $rules)['canAccess'];
        $canDelete = PermissionService::checkAccess($user, 'delete_lead', $lead, $rules)['canAccess'];

        $rv = app(RecordVisibility::class);
        $teamLeadMove = $rv->isTeamLead($user)
            && $lead->lead_owner !== null
            && in_array((int) $lead->lead_owner, $rv->teamOf((int) $user->id)['member_ids'] ?? [], true);
        $canTransfer = $canEdit && (LeadAccess::mayTransferOwnership($lead, $user) || $teamLeadMove);

        $paths = array_column(app(AccessExplainer::class)->explainLead($user, $lead), 'path');

        return $this->shape($user, Entity::Leads, $paths, $canEdit, $canDelete, $canTransfer);
    }

    /** @return array<string, mixed>|null */
    public function forDeal(Deal $deal, User $user): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $rules = [
            'added' => 'added_by',
            'owned' => fn ($u, $d) => $d->hasTeamMemberAccess((int) $u->id),
        ];
        $canEdit = PermissionService::checkAccess($user, 'edit_deals', $deal, $rules)['canAccess'];
        $canDelete = PermissionService::checkAccess($user, 'delete_deals', $deal, $rules)['canAccess'];

        $paths = array_column(app(AccessExplainer::class)->explainDeal($user, $deal), 'path');

        return $this->shape($user, Entity::Deals, $paths, $canEdit, $canDelete, null);
    }

    /**
     * Cheap enough for list rows: reads only what the presenter already loaded (users).
     *
     * @return array<string, mixed>|null
     */
    public function forTask(Task $task, User $user): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $userId = (int) $user->id;
        $assigneeIds = $task->relationLoaded('users')
            ? $task->users->pluck('id')->map(fn ($id) => (int) $id)->all()
            : $task->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all();

        $deleteScope = (string) $user->permission('delete_tasks');
        $isAssignee = in_array($userId, $assigneeIds, true);
        $isAdder = (int) $task->added_by === $userId;
        $canDelete = $deleteScope === 'all'
            || ($deleteScope === 'added' && $isAdder)
            || ($deleteScope === 'owned' && $isAssignee)
            || ($deleteScope === 'both' && ($isAssignee || $isAdder));

        $paths = [];
        if ($isAssignee) {
            $paths[] = 'assignee';
        }
        if ($isAdder) {
            $paths[] = 'added_by';
        }
        if ($paths === [] && TaskAccess::allows($task, $user, Ability::View)) {
            $mates = app(RecordVisibility::class)->teammateIds($user, Entity::Tasks, Ability::View);
            $paths[] = array_intersect($assigneeIds, $mates) !== [] ? 'team_member' : 'relationship_manager';
        }

        return $this->shape($user, Entity::Tasks, $paths, TaskAccess::canEdit($task, $user), $canDelete, null);
    }

    /** @return array<string, mixed>|null */
    public function forFollowUp(DealFollowUp $followUp, User $user): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $editScope = (string) $user->permission('edit_lead_follow_up');
        $deleteScope = (string) $user->permission('delete_lead_follow_up');
        $isCreator = (int) $followUp->added_by === (int) $user->id;

        $canEdit = $editScope === 'all' || ($editScope === 'added' && FollowUpAccess::ownsOrManages($followUp, $user));
        $canDelete = $deleteScope === 'all' || ($deleteScope === 'added' && $isCreator);

        $paths = [];
        if ($isCreator) {
            $paths[] = 'added_by';
        } elseif ($followUp->hasParticipant((int) $user->id)) {
            $paths[] = 'participant';
        } elseif (FollowUpAccess::allows($followUp, $user, Ability::View)) {
            $paths[] = 'team_member';
        }

        return $this->shape($user, Entity::Meetings, $paths, $canEdit, $canDelete, null);
    }

    /**
     * @param  list<string>  $paths  AccessExplainer path names that apply
     * @return array<string, mixed>
     */
    private function shape(User $user, Entity $entity, array $paths, bool $canEdit, bool $canDelete, ?bool $canTransfer): array
    {
        $via = match (true) {
            in_array('admin', $paths, true) => 'admin',
            in_array('role_all', $paths, true) => 'role',
            in_array('owner', $paths, true) => 'owner',
            in_array('assignee', $paths, true) => 'assignee',
            in_array('agent', $paths, true) => 'agent',
            in_array('added_by', $paths, true) => 'added',
            in_array('participant', $paths, true) => 'participant',
            in_array('watcher', $paths, true) => 'watcher',
            in_array('relationship_manager', $paths, true) => 'rm',
            array_intersect($paths, ['team_lead', 'team_member']) !== [] => 'team',
            default => null,
        };

        $team = null;
        if ($via === 'team') {
            $info = app(RecordVisibility::class)->teamOf((int) $user->id);
            if ($info !== null) {
                $team = [
                    'id' => $info['team_id'],
                    'name' => $info['name'],
                    'level' => $info['levels'][$entity->value]->value,
                ];
            }
        }

        return [
            'can_view' => true,
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
            'can_transfer' => $canTransfer,
            'via' => $via,
            'team' => $team,
        ];
    }
}
