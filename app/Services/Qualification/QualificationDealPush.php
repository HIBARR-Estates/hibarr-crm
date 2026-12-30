<?php

namespace App\Services\Qualification;

use App\Models\Deal;
use App\Models\LeadPipeline;
use App\Models\LeadQualification;
use App\Models\QualificationDealWrite;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Support\Collection;

/**
 * Saving a completed call to deals by hand ("Save to deals"): the lead's open deals the agent may edit.
 */
class QualificationDealPush
{
    public const BLOCKED_LOCKED = 'locked';

    public const BLOCKED_NO_RULE = 'no_rule';

    public function __construct(
        private DealFieldCatalog $catalog,
        private QualificationDealFieldWriter $writer,
    ) {}

    public function isPossible(LeadQualification $qualification, User $agent): bool
    {
        $rules = $this->writer->rulesFor($qualification);

        return $rules->isNotEmpty()
            && $this->editableDeals($qualification, $agent)->contains(fn (Deal $deal) => $this->blockedBy($deal, $rules) === null);
    }

    /**
     * @return list<array{id: int, name: ?string, pipeline: ?string, blocked: ?string, fields: list<array{field: string, label: string, status: string, value: ?string, current: ?string}>}>
     */
    public function preview(LeadQualification $qualification, User $agent): array
    {
        $rules = $this->writer->rulesFor($qualification);
        $labels = $this->catalog->labels((int) $qualification->company_id);
        $pipelines = LeadPipeline::withoutGlobalScopes()->where('company_id', $qualification->company_id)->pluck('name', 'id');

        return $this->editableDeals($qualification, $agent)
            ->map(function (Deal $deal) use ($qualification, $rules, $labels, $pipelines) {
                $blocked = $this->blockedBy($deal, $rules);
                $fields = $blocked === null
                    ? $this->writer->preview($qualification, $deal, $this->writer->ruleForPipeline($rules, (int) $deal->lead_pipeline_id))
                    : [];

                return [
                    'id' => (int) $deal->id,
                    'name' => $deal->name,
                    'pipeline' => $pipelines->get($deal->lead_pipeline_id),
                    'blocked' => $blocked,
                    'fields' => array_map(fn (array $row) => $row + ['label' => $labels[$row['field']] ?? $row['field']], $fields),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $dealIds
     * @return list<int> the deals that could not be saved to
     */
    public function push(LeadQualification $qualification, User $agent, array $dealIds, bool $replace): array
    {
        $editable = $this->editableDeals($qualification, $agent)->modelKeys();

        return array_values(array_filter(
            $dealIds,
            fn (int $id) => ! in_array($id, $editable, true) || ! $this->writer->push($qualification, $id, $replace)
        ));
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Deal> */
    private function editableDeals(LeadQualification $qualification, User $agent): \Illuminate\Database\Eloquent\Collection
    {
        // As DealController::edit(): watchers may open a deal but not change it.
        $rules = ['added' => 'added_by', 'owned' => fn ($user, $deal) => $deal->hasTeamMemberAccess($user->id)];

        return $this->writer->openDeals($qualification)->get()
            ->filter(fn (Deal $deal) => PermissionService::checkAccess($agent, 'edit_deals', $deal, $rules)['canAccess']);
    }

    /** @param  Collection<int, \App\Models\QualificationDealRule>  $rules */
    private function blockedBy(Deal $deal, Collection $rules): ?string
    {
        return match (true) {
            (bool) $deal->is_locked => self::BLOCKED_LOCKED,
            ! $this->writer->ruleForPipeline($rules, (int) $deal->lead_pipeline_id)?->writesOn(QualificationDealWrite::TRIGGER_MANUAL) => self::BLOCKED_NO_RULE,
            default => null,
        };
    }
}
