<?php

namespace App\Services\Qualification;

use App\Enums\QualificationStatus;
use App\Models\Deal;
use App\Models\LeadPipeline;
use App\Models\LeadQualification;
use App\Models\QualificationDealRule;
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
        private QualificationAnswerResolver $answers,
    ) {}

    /**
     * @return array{
     *     deals: list<array{key: int, name: ?string, url: ?string, pipeline: ?string, written: list<string>, skipped: list<array{label: string, reason: string}>}>,
     *     waiting: array{all_pipelines: bool, pipelines: list<string>, fields: list<string>}|null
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
        $label = fn (string $field) => $labels[$field] ?? null;

        $deals = $writes
            ->filter(fn (QualificationDealWrite $write) => $write->deal !== null)
            ->map(function (QualificationDealWrite $write) use ($viewer, $label, $pipelineNames) {
                // The write is the system's; someone who cannot open the deal only learns that one was updated.
                $canView = $this->canView($viewer, $write->deal);

                return [
                    'key' => $write->id,
                    'name' => $canView ? $write->deal->name : null,
                    'url' => $canView ? route('deals.show', $write->deal_id) : null,
                    'pipeline' => $canView ? $pipelineNames->get($write->deal->lead_pipeline_id) : null,
                    'written' => array_values(array_filter(array_map($label, $write->written_fields ?? []))),
                    'skipped' => $canView
                        ? array_values(array_filter(
                            array_map(fn (array $skip) => ['label' => $label($skip['field']), 'reason' => $skip['reason']], $write->skipped_fields ?? []),
                            fn (array $skip) => $skip['label'] !== null
                        ))
                        : [],
                ];
            })
            ->values()
            ->all();

        $waiting = $this->waiting($qualification, $label, $pipelineNames->all(), $writes->pluck('rule_id')->filter()->all());

        return $deals === [] && $waiting === null ? null : ['deals' => $deals, 'waiting' => $waiting];
    }

    /**
     * Answers a future deal would receive. Only the lead's latest completed call of a script can fill one,
     * and a rule that already wrote this call to a deal is no longer waiting.
     *
     * @param  callable(string): ?string  $label
     * @param  array<int, string>  $pipelineNames
     * @param  list<int>  $usedRuleIds
     * @return array{all_pipelines: bool, pipelines: list<string>, fields: list<string>}|null
     */
    private function waiting(LeadQualification $qualification, callable $label, array $pipelineNames, array $usedRuleIds): ?array
    {
        $isLatest = ! LeadQualification::query()
            ->where('lead_id', $qualification->lead_id)
            ->where('template_id', $qualification->template_id)
            ->where('status', QualificationStatus::Completed)
            ->where(fn ($query) => $query
                ->where('completed_at', '>', $qualification->completed_at)
                ->orWhere(fn ($same) => $same->where('completed_at', $qualification->completed_at)->where('id', '>', $qualification->id)))
            ->exists();

        if (! $isLatest) {
            return null;
        }

        $answers = $qualification->answers()->get()->keyBy('segment_key');
        $fields = [];
        $pipelines = [];
        $allPipelines = false;

        /** @var QualificationDealRule $rule */
        foreach ($this->writer->rulesFor($qualification) as $rule) {
            if (in_array($rule->id, $usedRuleIds, true)
                || ! $rule->writesOn(QualificationDealWrite::TRIGGER_DEAL_CREATED)
                || (! $rule->applies_to_all_pipelines && $rule->pipeline_ids === [])) {
                continue;
            }

            $ruleFields = [];
            foreach ($rule->mappings as $mapping) {
                $answer = $answers->get($mapping->segment_key);
                $name = $label($mapping->deal_field);

                if ($answer && $name !== null && $this->answers->resolveReadable($answer, $mapping->option_map) !== []) {
                    $ruleFields[$mapping->deal_field] = $name;
                }
            }

            if ($ruleFields === []) {
                continue;
            }

            $fields += $ruleFields;
            $allPipelines = $allPipelines || $rule->applies_to_all_pipelines;
            foreach ($rule->pipeline_ids as $pipelineId) {
                $pipelines[] = $pipelineNames[$pipelineId] ?? null;
            }
        }

        return $fields === [] ? null : [
            'all_pipelines' => $allPipelines,
            'pipelines' => array_values(array_filter($pipelines)),
            'fields' => array_values($fields),
        ];
    }

    private function canView(User $viewer, Deal $deal): bool
    {
        return PermissionService::checkAccess($viewer, 'view_deals', $deal, [
            'added' => 'added_by',
            'owned' => fn ($user, $deal) => $deal->isVisibleToUser($user->id),
        ])['canAccess'];
    }
}
