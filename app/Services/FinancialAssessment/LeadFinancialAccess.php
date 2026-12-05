<?php

namespace App\Services\FinancialAssessment;

use App\Models\Lead;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\FeatureFlags;

/**
 * Who may see and change a lead's financial assessment.
 *
 * Three permissions of their own sit on top of the lead permissions, so a role can be
 * given the lead without its money:
 *
 *   view_lead_financials       see the Financials tab, and filter / sort / export by the figures
 *   edit_lead_financials       start and edit a draft assessment
 *   finalise_lead_financials   finalise, verify and override "available now"
 *
 * Each is all-or-none, and each is checked *together with* the lead permission for that
 * lead (view_lead / edit_lead, including its "added" and "owned" scopes): the financial
 * permission opens the door, the lead permission decides which leads it opens for.
 * Editing and finalising also need view, because nobody should change what they cannot see.
 */
final class LeadFinancialAccess
{
    public const VIEW = 'view_lead_financials';

    public const EDIT = 'edit_lead_financials';

    public const FINALISE = 'finalise_lead_financials';

    private const LEAD_RULES = ['added' => 'added_by', 'owned' => 'lead_owner'];

    public static function featureOn(): bool
    {
        return FeatureFlags::enabled('crm.lead-financial-assessments');
    }

    /**
     * Whether the signed-in person may see financial figures at all (the lead permission
     * still narrows the leads they see). Gates list filters, sort, the column and export.
     */
    public static function canViewAny(?User $user = null): bool
    {
        $user ??= self::currentUser();

        return self::featureOn() && $user !== null && self::holds($user, self::VIEW);
    }

    public static function canView(?User $user, Lead $lead): bool
    {
        $user ??= self::currentUser();

        return self::featureOn()
            && $user !== null
            && self::holds($user, self::VIEW)
            && self::leadAccess($user, 'view_lead', $lead);
    }

    public static function canEdit(?User $user, Lead $lead): bool
    {
        $user ??= self::currentUser();

        return self::canView($user, $lead)
            && self::holds($user, self::EDIT)
            && self::leadAccess($user, 'edit_lead', $lead);
    }

    public static function canFinalise(?User $user, Lead $lead): bool
    {
        $user ??= self::currentUser();

        return self::canView($user, $lead)
            && self::holds($user, self::FINALISE)
            && self::leadAccess($user, 'edit_lead', $lead);
    }

    /** @return array{view: bool, edit: bool, finalise: bool} */
    public static function forLead(?User $user, Lead $lead): array
    {
        return [
            'view' => self::canView($user, $lead),
            'edit' => self::canEdit($user, $lead),
            'finalise' => self::canFinalise($user, $lead),
        ];
    }

    private static function holds(User $user, string $permission): bool
    {
        return $user->permission($permission) === 'all';
    }

    private static function leadAccess(User $user, string $permission, Lead $lead): bool
    {
        return (bool) PermissionService::checkAccess($user, $permission, $lead, self::LEAD_RULES)['canAccess'];
    }

    private static function currentUser(): ?User
    {
        $user = function_exists('user') ? user() : auth()->user();

        return $user instanceof User ? $user : null;
    }
}
