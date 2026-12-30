<?php

namespace App\Services\Qualification;

use App\Enums\QualificationStatus;
use App\Models\Deal;
use App\Models\LeadPipeline;
use App\Models\LeadQualification;
use App\Models\QualificationDealWrite;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\FeatureFlags;

/**
 * What a completed call wrote to deals, and what still waits for one, as the viewer may see it.
 */
class QualificationDealSaveSummary
{
    public function __construct(
        private DealFieldCatalog $catalog,
        private QualificationDealFieldWriter $writer,
        private QualificationDealPush $push,
    ) {}

    /**
     * @return array{
     *     deals: list<array{key: int, name: ?string, url: ?string, pipeline: ?string, written: list<array{field: string, label: string}>, skipped: list<array{field: string, label: string, reason: string}>}>,
     *     waiting: list<array{all_pipelines: bool, pipelines: list<string>, fields: list<array{field: string, label: string}>}>
     *     can_push: bool,
     * }|null null when there is nothing to show
     */
    public function forQualification(LeadQualification $qualification, User $viewer): ?array
    {
        if (! FeatureFlags::enabled(QualificationDealFieldWriter::FLAG) || $qualification->status !== QualificationStatus::Completed) {
            return null;
        }

        $writes = QualificationDealWrite::where('lead_qualification_id', $qualification->id)->with('deal')->orderBy('id')->get();
        $labels = $this->catalog->labels((int) $qualification->company_id);
        $pipelineNames = LeadPipeline::withoutGlobalScopes()->where('company_id', $qualification->company_id)->pluck('name', 'id');
        // A field that was deleted since has no label and is left out.
        $named = fn (array $fields) => array_map(
            fn (string $field) => ['field' => $field, 'label' => $labels[$field]],
            array_values(array_filter($fields, fn (string $field) => isset($labels[$field])))
        );

        $deals = $writes
            ->filter(fn (QualificationDealWrite $write) => $write->deal !== null)
            ->map(function (QualificationDealWrite $write) use ($viewer, $labels, $named, $pipelineNames) {
                // The write is the system's; someone who cannot open the deal only learns that one was updated.
                $canView = $this->canView($viewer, $write->deal);

                return [
                    'key' => $write->id,
                    'name' => $canView ? $write->deal->name : null,
                    'url' => $canView ? route('deals.show', $write->deal_id) : null,
                    'pipeline' => $canView ? $pipelineNames->get($write->deal->lead_pipeline_id) : null,
                    'written' => $canView ? $named($write->written_fields ?? []) : [],
                    'skipped' => $canView
                        ? array_values(array_map(
                            fn (array $skip) => $skip + ['label' => $labels[$skip['field']]],
                            array_filter($write->skipped_fields ?? [], fn (array $skip) => isset($labels[$skip['field']]))
                        ))
                        : [],
                ];
            })
            ->values()
            ->all();

        $waiting = $this->waiting($qualification, $named, $pipelineNames->all());

        $canPush = $this->push->isPossible($qualification, $viewer);

        return $deals === [] && $waiting === [] && ! $canPush ? null : ['deals' => $deals, 'waiting' => $waiting, 'can_push' => $canPush];
    }

    /**
     * What the next new deal would receive from this call, asked of the writer pipeline by pipeline. Pipelines
     * that receive the same fields are listed together.
     *
     * @param  callable(list<string>): list<array{field: string, label: string}>  $named
     * @param  array<int, string>  $pipelineNames
     * @return list<array{all_pipelines: bool, pipelines: list<string>, fields: list<array{field: string, label: string}>}>
     */
    private function waiting(LeadQualification $qualification, callable $named, array $pipelineNames): array
    {
        $candidates = $this->writer->newDealCandidates((int) $qualification->company_id, (int) $qualification->lead_id);
        $customFields = $this->catalog->customFields((int) $qualification->company_id);
        $fieldsByRule = [];
        $groups = [];

        foreach ($pipelineNames as $pipelineId => $name) {
            $source = $this->writer->sourceForNewDeal($candidates, $pipelineId);

            // Another call of this lead fills new deals here.
            if ($source === null || ! $source['call']->is($qualification)) {
                continue;
            }

            $rule = $this->writer->ruleForPipeline($source['rules'], $pipelineId);
            $fieldsByRule[$rule->id] ??= $this->writer->fieldsForNewDeal($qualification, $rule);

            if ($fieldsByRule[$rule->id] === []) {
                continue;
            }

            $hidden = $this->catalog->hiddenFields($pipelineId, (int) $qualification->company_id, $customFields);
            $fields = array_values(array_diff($fieldsByRule[$rule->id], $hidden));

            if ($fields !== []) {
                $key = implode('|', $fields);
                $groups[$key]['fields'] = $fields;
                $groups[$key]['pipelines'][] = $name;
            }
        }

        return array_values(array_map(fn (array $group) => [
            'all_pipelines' => count($group['pipelines']) === count($pipelineNames),
            'pipelines' => $group['pipelines'],
            'fields' => $named($group['fields']),
        ], $groups));
    }

    private function canView(User $viewer, Deal $deal): bool
    {
        return PermissionService::checkAccess($viewer, 'view_deals', $deal, [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->isVisibleToUser($user->id),
        ])['canAccess'];
    }
}
