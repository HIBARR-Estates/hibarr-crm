<?php

namespace App\Services;

use App\Enums\QualificationActionRunStatus;
use App\Enums\QualificationActionType;
use App\Enums\QualificationOutcome;
use App\Enums\QualificationStatus;
use App\Models\Lead;
use App\Models\LeadLifecycleStatus;
use App\Models\LeadQualification;
use App\Models\LeadQualificationActionRun;
use App\Models\LeadQualificationAnswer;
use App\Services\Qualification\LeadFieldCatalog;
use App\Services\Qualification\QualificationActionCatalog;
use App\Services\Qualification\QualificationDealFieldWriter;
use App\Services\Qualification\QualificationLeadFieldWriter;
use App\Services\Qualification\QualificationOutcomePolicy;
use App\Traits\RecordsCrmEvents;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class LeadQualificationService
{
    use RecordsCrmEvents;

    public function listForLead(Lead $lead): Collection
    {
        return LeadQualification::where('lead_id', $lead->id)
            ->with(['answers', 'agent:id,name,image', 'actionRuns'])
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->get();
    }

    public function resolveWorkspaceForLead(Lead $lead): array
    {
        $qualifications = $this->listForLead($lead);

        $current = $qualifications->first(
            fn (LeadQualification $qualification) => $qualification->status === QualificationStatus::InProgress
        ) ?? $qualifications->first(
            fn (LeadQualification $qualification) => $qualification->status === QualificationStatus::Completed
        );

        $history = $qualifications
            ->filter(fn (LeadQualification $qualification) => ! $current || $qualification->id !== $current->id)
            ->values();

        return [
            'current' => $current,
            'history' => $history,
        ];
    }

    public function start(Lead $lead, array $data): LeadQualification
    {
        $qualifyingStatus = $this->resolveLifecycleStatus($lead->company_id, 'qualifying');

        $qualification = LeadQualification::create([
            'company_id' => $lead->company_id,
            'lead_id' => $lead->id,
            'template_id' => $data['template_id'],
            'template_version' => $data['template_version'],
            'template_name' => $data['template_name'] ?? null,
            'agent_id' => $data['agent_id'] ?? user()->id,
            'status' => QualificationStatus::InProgress,
            'agent_language' => $data['agent_language'] ?? null,
            'selected_branch_keys' => $data['selected_branch_keys'] ?? [],
            'current_segment_key' => $data['current_segment_key'] ?? null,
            'started_at' => now(),
        ]);

        if ($qualifyingStatus) {
            $lead->lead_lifecycle_status_id = $qualifyingStatus->id;
            $lead->save();
        }

        return $qualification->load(['answers', 'agent:id,name,image', 'actionRuns']);
    }

    public function upsertAnswer(LeadQualification $qualification, array $data): LeadQualificationAnswer
    {
        $this->assertInProgress($qualification);

        return LeadQualificationAnswer::updateOrCreate(
            [
                'lead_qualification_id' => $qualification->id,
                'segment_key' => $data['segment_key'],
            ],
            [
                'answer_values' => $data['answer_values'] ?? [],
                'answer_text' => $data['answer_text'] ?? null,
                // Only overwrite the snapshot when the client sent one, so a caller
                // that predates it can't wipe labels an earlier save recorded.
                ...(array_key_exists('question_label', $data) ? ['question_label' => $data['question_label']] : []),
                ...(array_key_exists('answer_labels', $data) ? ['answer_labels' => $data['answer_labels']] : []),
            ]
        );
    }

    public function updateNavigation(LeadQualification $qualification, array $data): LeadQualification
    {
        $this->assertInProgress($qualification);

        if (array_key_exists('current_segment_key', $data)) {
            $qualification->current_segment_key = $data['current_segment_key'];
        }

        if (array_key_exists('selected_branch_keys', $data)) {
            $qualification->selected_branch_keys = $data['selected_branch_keys'];
        }

        $qualification->save();

        return $qualification->load(['answers', 'agent:id,name,image']);
    }

    /**
     * @return array{qualification: LeadQualification, lead: array{id: int, lead_lifecycle_status_id: ?int, lead_lifecycle_status: ?LeadLifecycleStatus}|null}
     */
    public function complete(LeadQualification $qualification, array $data): array
    {
        $this->assertInProgress($qualification);

        $policy = app(QualificationOutcomePolicy::class);
        $rawOutcomes = $data['outcomes'] ?? (isset($data['outcome']) ? [$data['outcome']] : []);
        $outcomeValues = $policy->normalizeToValues($rawOutcomes);
        $winner = $policy->resolveWinner($outcomeValues);
        $lifecycleKey = $winner->lifecycleStatusKey();
        $lifecycleStatus = $this->resolveLifecycleStatus($qualification->company_id, $lifecycleKey);

        $qualification->status = QualificationStatus::Completed;
        $qualification->outcomes = $outcomeValues;
        $qualification->outcome = $winner;
        $qualification->outcome_comment = $data['outcome_comment'] ?? null;
        $qualification->outcome_triggered_at = isset($data['outcome_triggered_at'])
            ? $data['outcome_triggered_at']
            : now();
        if (array_key_exists('selected_branch_keys', $data)) {
            $qualification->selected_branch_keys = $data['selected_branch_keys'];
        }
        $qualification->completed_at = now();
        $qualification->save();

        $this->seedActionRuns($qualification, $data['actions'] ?? []);

        $lead = Lead::withoutGlobalScopes()->find($qualification->lead_id);
        if ($lead && $lifecycleStatus) {
            $lead->lead_lifecycle_status_id = $lifecycleStatus->id;
            $lead->save();
        }

        // Write captured answers into the lead per the script's field mapping.
        $qualification->load('answers');
        $writtenFields = app(QualificationLeadFieldWriter::class)->apply($qualification, $lead);
        $dealWrites = app(QualificationDealFieldWriter::class)->applyOnCallEnd($qualification);

        $this->recordCrmEvent('qualification_completed', $lead ?? $qualification, [
            'metadata' => [
                'qualification_id' => $qualification->id,
                'template_id' => $qualification->template_id,
                'template_version' => $qualification->template_version,
                'outcome' => $winner->value,
                'outcomes' => $outcomeValues,
                'winning_outcome' => $winner->value,
                'lifecycle_status_key' => $lifecycleKey,
                'outcome_comment' => $qualification->outcome_comment,
                'written_lead_fields' => $writtenFields,
                // Fields only: the lead timeline is open to people who may not see the deal.
                ...($dealWrites->isNotEmpty() ? ['written_deal_fields' => $dealWrites->flatMap->written_fields->unique()->values()->all()] : []),
                'comment' => $this->outcomeComment($winner, $data),
            ],
        ]);

        if ($lead) {
            app(LeadAutomationService::class)->process($lead->fresh() ?? $lead, 'qualification_completed');
        }

        return [
            'qualification' => $qualification->load(['answers', 'agent:id,name,image', 'actionRuns']),
            'lead' => $this->leadCompletionPatch($lead, $lifecycleStatus, $writtenFields),
        ];
    }

    /**
     * Minimal lead payload for the open lead page / qualify rail so written
     * fields show up without a full reload.
     *
     * @param  list<string>  $writtenFields
     * @return array<string, mixed>|null
     */
    private function leadCompletionPatch(
        ?Lead $lead,
        ?LeadLifecycleStatus $lifecycleStatus,
        array $writtenFields
    ): ?array {
        if (! $lead) {
            return null;
        }

        $status = $lifecycleStatus ?? $lead->lifecycleStatus;

        $patch = [
            'id' => $lead->id,
            'lead_lifecycle_status_id' => $lead->lead_lifecycle_status_id,
            'lead_lifecycle_status' => $status,
            'lifecycleStatus' => $status,
        ];

        if ($writtenFields === []) {
            return $patch;
        }

        $lead->refresh();

        $wroteCustom = false;
        $wroteCategory = false;
        $wroteName = false;
        $wroteMobile = false;
        $wroteOffice = false;

        foreach (array_unique($writtenFields) as $field) {
            if (LeadFieldCatalog::isCategoryField($field)) {
                $wroteCategory = true;

                continue;
            }

            if (LeadFieldCatalog::isCustomField($field)) {
                $wroteCustom = true;

                continue;
            }

            $patch[$field] = $this->scalarLeadAttribute($lead, $field);

            if ($field === 'client_name' || $field === 'salutation') {
                $wroteName = true;
            }
            if ($field === 'mobile') {
                $wroteMobile = true;
            }
            if ($field === 'office') {
                $wroteOffice = true;
            }
        }

        if ($wroteCategory) {
            $lead->load(['category:id,category_name', 'categories:id,category_name']);
            $patch['category_id'] = $lead->category_id;
            $patch['category'] = $lead->category;
            $patch['categories'] = $lead->categories;
            $patch['category_ids'] = $lead->categories->pluck('id')->values()->all();
        }

        if ($wroteCustom) {
            $lead->withCustomFields();
            $patch['custom_fields_data'] = $lead->custom_fields_data;
        }

        if ($wroteName) {
            $patch['client_name_salutation'] = $lead->client_name_salutation;
            $salutation = $lead->salutation;
            $patch['salutation'] = $salutation instanceof \BackedEnum
                ? $salutation->value
                : $salutation;
            $patch['salutation_value'] = $patch['salutation'];
        }

        if ($wroteMobile) {
            $patch['mobile_with_phonecode'] = $lead->mobile_with_phonecode;
        }

        if ($wroteOffice) {
            $patch['office_phone_formatted'] = $lead->office_phone_formatted;
        }

        return $patch;
    }

    private function scalarLeadAttribute(Lead $lead, string $field): mixed
    {
        $value = $lead->getAttribute($field);

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->toDateString();
        }

        return $value;
    }

    /**
     * @param  list<array{type?: string, config?: array<string, mixed>|null}>  $actions
     */
    public function seedActionRuns(LeadQualification $qualification, array $actions): void
    {
        $catalog = app(QualificationActionCatalog::class);
        $seen = [];

        foreach ($actions as $action) {
            $type = is_array($action) ? (string) ($action['type'] ?? '') : '';
            if ($type === '' || isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;

            $enum = QualificationActionType::tryFrom($type);
            $status = $enum === null || $catalog->statusFor($type) === QualificationActionCatalog::STATUS_COMING_SOON
                ? QualificationActionRunStatus::Unavailable
                : QualificationActionRunStatus::Pending;

            LeadQualificationActionRun::create([
                'lead_qualification_id' => $qualification->id,
                'action_type' => $type,
                'status' => $status,
                'config' => is_array($action['config'] ?? null) ? $action['config'] : [],
            ]);
        }
    }

    public function markActionExecuted(
        LeadQualificationActionRun $actionRun,
        array $payload = [],
        ?string $error = null
    ): LeadQualificationActionRun {
        $qualification = $actionRun->qualification;
        if (! $qualification || $qualification->status !== QualificationStatus::Completed) {
            throw ValidationException::withMessages([
                'status' => ['Actions can only be executed on a completed qualification.'],
            ]);
        }

        if ($actionRun->status === QualificationActionRunStatus::Completed) {
            return $actionRun;
        }

        $catalog = app(QualificationActionCatalog::class);
        $type = $actionRun->action_type;

        if ($actionRun->status === QualificationActionRunStatus::Unavailable
            || ! $catalog->isExecutable($type)
        ) {
            throw ValidationException::withMessages([
                'action' => ['This action is not available to execute.'],
            ]);
        }

        if ($error) {
            $actionRun->status = QualificationActionRunStatus::Failed;
            $actionRun->error = $error;
            $actionRun->payload = $payload ?: $actionRun->payload;
            $actionRun->save();

            return $actionRun->fresh();
        }

        // Client has already performed registration side effects for executable
        // types; no-ops complete immediately with empty payload.
        $actionRun->status = QualificationActionRunStatus::Completed;
        $actionRun->payload = $payload;
        $actionRun->error = null;
        $actionRun->completed_at = now();
        $actionRun->save();

        return $actionRun->fresh();
    }

    public function abandon(LeadQualification $qualification): LeadQualification
    {
        $this->assertInProgress($qualification);

        $qualification->status = QualificationStatus::Abandoned;
        $qualification->save();

        return $qualification->load(['answers', 'agent:id,name,image']);
    }

    /**
     * Hard-delete a qualification run and its related answers / action runs.
     * Related rows are removed explicitly so delete works even when the local
     * schema lacks FK cascade (e.g. sqlite test harness).
     */
    public function delete(LeadQualification $qualification): void
    {
        LeadQualificationAnswer::where('lead_qualification_id', $qualification->id)->delete();
        LeadQualificationActionRun::where('lead_qualification_id', $qualification->id)->delete();
        $qualification->delete();
    }

    public function clearBranchAnswers(LeadQualification $qualification, array $segmentKeys): int
    {
        $this->assertInProgress($qualification);

        if (empty($segmentKeys)) {
            return 0;
        }

        return LeadQualificationAnswer::where('lead_qualification_id', $qualification->id)
            ->whereIn('segment_key', $segmentKeys)
            ->delete();
    }

    private function assertInProgress(LeadQualification $qualification): void
    {
        if ($qualification->status !== QualificationStatus::InProgress) {
            throw ValidationException::withMessages([
                'status' => ['Qualification is not in progress.'],
            ]);
        }
    }

    private function resolveLifecycleStatus(int $companyId, string $key): ?LeadLifecycleStatus
    {
        return LeadLifecycleStatus::findByKey($companyId, $key);
    }

    private function outcomeComment(QualificationOutcome $outcome, array $data): string
    {
        return match ($outcome) {
            QualificationOutcome::BookMeeting => 'Consultation booked',
            QualificationOutcome::InviteWebinar => $data['webinar_session_label'] ?? 'Webinar session registered',
            QualificationOutcome::Callback => 'Callback requested',
            QualificationOutcome::NoFit => 'Not a fit',
        };
    }
}
