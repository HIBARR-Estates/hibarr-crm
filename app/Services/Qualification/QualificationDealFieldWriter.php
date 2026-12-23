<?php

namespace App\Services\Qualification;

use App\Enums\QualificationStatus;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\HibarrDealFields;
use App\Models\LeadCategory;
use App\Models\LeadQualification;
use App\Models\LeadQualificationAnswer;
use App\Models\QualificationDealFieldMapping;
use App\Models\QualificationDealRule;
use App\Models\QualificationDealWrite;
use App\Models\QualificationFieldMapping;
use App\Models\QualificationScriptSetting;
use App\Services\CustomFieldMapping\CustomFieldValueConverter;
use App\Services\PackagePipelineRouterService;
use App\Services\PackageRoutingFieldCatalog;
use App\Support\FeatureFlags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes a completed qualification call's answers into deals, per the script's deal rules.
 *
 * A pipeline's own rule wins over the "All pipelines" rule, even while it is off or set to another moment:
 * that is how one pipeline opts out. Neither entry point ever throws: a bad mapping must not fail a call
 * or block a new deal.
 */
class QualificationDealFieldWriter
{
    public const FLAG = 'crm.qualification-deal-mapping';

    public const SKIP_HAS_VALUE = 'has_value';

    public const SKIP_HIDDEN = 'hidden';

    public const SKIP_NOT_CONVERTIBLE = 'not_convertible';

    public const SKIP_TOO_LONG = 'too_long';

    public function __construct(
        private DealFieldCatalog $catalog,
        private QualificationAnswerResolver $answers,
        private CustomFieldValueConverter $converter,
    ) {}

    /**
     * The call just ended: update every open, unlocked deal of the lead that a rule covers. Fields hidden in a
     * deal's pipeline are left out for that deal. One deal that fails does not stop the others.
     *
     * @return Collection<int, QualificationDealWrite>
     */
    public function applyOnCallEnd(LeadQualification $qualification): Collection
    {
        $context = ['qualification_id' => $qualification->id];

        return $this->guarded(function () use ($qualification, $context) {
            $rules = $this->rulesFor($qualification);

            if ($rules->isEmpty()) {
                return null;
            }

            return $this->openDeals($qualification)
                ->where('is_locked', false)
                ->get(['id', 'lead_pipeline_id'])
                ->filter(fn (Deal $deal) => $this->ruleForPipeline($rules, (int) $deal->lead_pipeline_id)
                    ?->writesOn(QualificationDealWrite::TRIGGER_CALL_END))
                ->map(fn (Deal $deal) => $this->guarded(
                    fn () => $this->write($qualification, (int) $deal->id, $rules, QualificationDealWrite::TRIGGER_CALL_END),
                    $context + ['deal_id' => $deal->id]
                ))
                ->filter()
                ->values()
                ->toBase();
        }, $context) ?? collect();
    }

    /** The deals of the call's lead that are not won or lost, newest first. */
    public function openDeals(LeadQualification $qualification): Builder
    {
        return Deal::query()
            ->where('company_id', $qualification->company_id)
            ->where('lead_id', $qualification->lead_id)
            ->whereNull('outcome_status')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * An agent saves a completed call to a deal by hand, also when it was saved there before.
     *
     * @param  bool  $replace  also write over values where the mapping says "Only if empty"
     * @return bool false when the deal can no longer be saved to, or saving failed
     */
    public function push(LeadQualification $qualification, int $dealId, bool $replace): bool
    {
        return $this->guarded(
            fn () => $this->write($qualification, $dealId, $this->rulesFor($qualification), QualificationDealWrite::TRIGGER_MANUAL, replace: $replace),
            ['qualification_id' => $qualification->id, 'deal_id' => $dealId]
        ) !== null;
    }

    /**
     * What push() would do to each mapped field that has an answer. `status` is "write", "same" (the deal already
     * has this value) or a skip reason; a "has_value" field is written when the agent chooses to replace.
     *
     * @return list<array{field: string, status: string, value: ?string, current: ?string}>
     */
    public function preview(LeadQualification $qualification, Deal $deal, QualificationDealRule $rule): array
    {
        [$values, $skipped] = $this->collectValues($qualification, $deal, $rule);
        [$replacing] = $this->collectValues($qualification, $deal, $rule, replace: true);
        $dates = $this->catalog->customFields((int) $deal->company_id)->where('type', 'date')->map(fn (CustomField $field) => 'custom_field_'.$field->id)->all();
        $rows = [];

        foreach ($values + $replacing + $skipped as $field => $ignored) {
            $value = $values[$field] ?? $replacing[$field] ?? null;
            $isDate = in_array($field, $dates, true);
            $stored = $this->currentValue($deal, $field);
            $new = $this->readable($field, $value, $isDate);

            $rows[] = [
                'field' => $field,
                'status' => $new !== null && $this->parts($value, $isDate) === $this->parts($stored, $isDate) ? 'same' : ($skipped[$field] ?? 'write'),
                'value' => $new,
                'current' => $this->readable($field, $stored, $isDate),
            ];
        }

        return $rows;
    }

    /**
     * A deal was just created: fill it from the lead's latest completed call that has a rule for the deal's
     * pipeline. Call it after the form's own values are saved and the deal is routed to its final pipeline.
     */
    public function applyOnDealCreated(Deal $deal, bool $packageExplicitlySelected = false): ?QualificationDealWrite
    {
        return $this->guarded(function () use ($deal, $packageExplicitlySelected) {
            // The caller's copy may predate the routing.
            $deal = Deal::query()->find($deal->id, ['id', 'company_id', 'lead_id', 'lead_pipeline_id']);

            if (! $deal?->lead_id || ! $deal->lead_pipeline_id) {
                return null;
            }

            $source = $this->sourceForNewDeal(
                $this->newDealCandidates((int) $deal->company_id, (int) $deal->lead_id),
                (int) $deal->lead_pipeline_id
            );

            return $source
                ? $this->write($source['call'], (int) $deal->id, $source['rules'], QualificationDealWrite::TRIGGER_DEAL_CREATED, $packageExplicitlySelected)
                : null;
        }, ['deal_id' => $deal->id]);
    }

    /**
     * The calls a new deal of this lead can be filled from, newest first: the latest completed one of each script.
     *
     * @return Collection<int, array{call: LeadQualification, rules: Collection<int, QualificationDealRule>}>
     */
    public function newDealCandidates(int $companyId, int $leadId): Collection
    {
        return LeadQualification::query()
            ->where('company_id', $companyId)
            ->where('lead_id', $leadId)
            ->where('status', QualificationStatus::Completed)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get()
            ->unique('template_id')
            ->values()
            ->map(fn (LeadQualification $call) => ['call' => $call, 'rules' => $this->rulesFor($call)]);
    }

    /**
     * The one call that fills a new deal in this pipeline.
     *
     * @param  Collection<int, array{call: LeadQualification, rules: Collection<int, QualificationDealRule>}>  $candidates
     * @return array{call: LeadQualification, rules: Collection<int, QualificationDealRule>}|null
     */
    public function sourceForNewDeal(Collection $candidates, int $pipelineId): ?array
    {
        return $candidates->first(
            fn (array $candidate) => $this->ruleForPipeline($candidate['rules'], $pipelineId)?->writesOn(QualificationDealWrite::TRIGGER_DEAL_CREATED)
        );
    }

    /**
     * The fields a call would write into a new, still empty deal, before hiding: the caller takes off the fields
     * each pipeline hides, so the answers are read and converted once.
     *
     * @return list<string>
     */
    public function fieldsForNewDeal(LeadQualification $qualification, QualificationDealRule $rule): array
    {
        $deal = (new Deal)->forceFill(['company_id' => $qualification->company_id]);

        return array_keys($this->collectValues($qualification, $deal, $rule)[0]);
    }

    /** @return Collection<int, QualificationDealRule> */
    public function rulesFor(LeadQualification $qualification): Collection
    {
        $setting = QualificationScriptSetting::withoutGlobalScopes()
            ->where('company_id', $qualification->company_id)
            ->where('template_id', $qualification->template_id)
            ->first();

        if (! $setting) {
            return collect();
        }

        $rules = $setting->dealRules()->with('mappings')->get();
        $pipelines = DB::table('qualification_deal_rule_pipelines')->whereIn('rule_id', $rules->pluck('id'))->get()->groupBy('rule_id');

        return $rules->each(fn (QualificationDealRule $rule) => $rule->setAttribute(
            'pipeline_ids',
            $pipelines->get($rule->id, collect())->pluck('lead_pipeline_id')->map(fn ($id) => (int) $id)->all()
        ));
    }

    /** @param  Collection<int, QualificationDealRule>  $rules */
    public function ruleForPipeline(Collection $rules, int $pipelineId): ?QualificationDealRule
    {
        return $rules->first(fn (QualificationDealRule $rule) => ! $rule->applies_to_all_pipelines && in_array($pipelineId, $rule->pipeline_ids, true))
            ?? $rules->first(fn (QualificationDealRule $rule) => $rule->applies_to_all_pipelines);
    }

    /** @param  Collection<int, QualificationDealRule>  $rules */
    private function write(
        LeadQualification $qualification,
        int $dealId,
        Collection $rules,
        string $trigger,
        bool $packageExplicitlySelected = false,
        bool $replace = false,
    ): ?QualificationDealWrite {
        $written = [];
        $write = DB::transaction(function () use ($qualification, $dealId, $rules, $trigger, $replace, &$written) {
            $deal = Deal::query()->where('company_id', $qualification->company_id)->lockForUpdate()->find($dealId);

            // updateCustomFieldData() does not check the lock, so it is checked here, under the row lock.
            if (! $deal || $deal->is_locked) {
                return null;
            }

            // The deal may have moved to another lead or pipeline, or been closed, since it was picked.
            $rule = $this->ruleForPipeline($rules, (int) $deal->lead_pipeline_id);

            if ((int) $deal->lead_id !== (int) $qualification->lead_id
                || ! $rule?->writesOn($trigger)
                || ($trigger !== QualificationDealWrite::TRIGGER_DEAL_CREATED && $deal->outcome_status !== null)) {
                return null;
            }

            $earlier = QualificationDealWrite::where('lead_qualification_id', $qualification->id)->where('deal_id', $dealId)->first();

            // Automatic saves run once per call and deal; only an agent can repeat one.
            if ($earlier && $trigger !== QualificationDealWrite::TRIGGER_MANUAL) {
                return null;
            }

            [$values, $skipped] = $this->collectValues($qualification, $deal, $rule, $replace);

            if ($values === [] && $skipped === []) {
                return null;
            }

            $this->store($deal, $values, $trigger);
            $written = array_keys($values);

            // What an earlier save wrote stays listed as saved, not as "already had a value".
            $saved = array_values(array_unique([...($earlier?->written_fields ?? []), ...$written]));
            $skipped = array_diff_key($skipped, array_flip($saved));

            return QualificationDealWrite::updateOrCreate([
                'lead_qualification_id' => $qualification->id,
                'deal_id' => $dealId,
            ], [
                'rule_id' => $rule->id,
                'trigger' => $trigger,
                'written_fields' => $saved,
                'skipped_fields' => array_map(
                    fn (string $field, string $reason) => ['field' => $field, 'reason' => $reason],
                    array_keys($skipped),
                    $skipped
                ),
            ]);
        });

        if ($write && $written !== []) {
            $this->routeByWrittenFields($dealId, $written, $packageExplicitlySelected);
        }

        return $write;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>} [field => value, field => skip reason]
     */
    private function collectValues(LeadQualification $qualification, Deal $deal, QualificationDealRule $rule, bool $replace = false): array
    {
        $companyId = (int) $deal->company_id;
        $mappings = $rule->mappings->keyBy('segment_key');
        $customFields = $this->catalog->customFields($companyId);
        $hidden = $this->catalog->hiddenFields((int) $deal->lead_pipeline_id, $companyId, $customFields);
        $customFields = $customFields->keyBy(fn (CustomField $field) => 'custom_field_'.$field->id);
        $values = [];
        $skipped = [];

        foreach ($qualification->answers()->orderBy('id')->get() as $answer) {
            /** @var QualificationDealFieldMapping|null $mapping */
            $mapping = $mappings->get($answer->segment_key);
            $field = $mapping?->deal_field;

            if (! $field || ! $this->isKnownField($field, $customFields)) {
                continue;
            }

            $answerValues = $this->answers->resolveReadable($answer, $mapping->option_map);

            if ($answerValues === []) {
                continue;
            }

            if (in_array($field, $hidden, true)) {
                $skipped[$field] = self::SKIP_HIDDEN;

                continue;
            }

            if ($mapping->write_mode !== QualificationFieldMapping::MODE_OVERWRITE
                && (array_key_exists($field, $values) || (! $replace && ! $this->isEmptyOnDeal($deal, $field)))) {
                $skipped[$field] ??= self::SKIP_HAS_VALUE;

                continue;
            }

            $converted = $this->convert($field, $answerValues, $answer, $customFields->get($field), $companyId);

            if ($converted['reason'] !== null) {
                $skipped[$field] = $converted['reason'];

                continue;
            }

            $values[$field] = $converted['value'];
        }

        // Two questions can share a field: once one of them is written, the field is not "skipped".
        return [$values, array_diff_key($skipped, $values)];
    }

    /** @param  Collection<string, CustomField>  $customFields */
    private function isKnownField(string $field, Collection $customFields): bool
    {
        return in_array($field, [...DealFieldCatalog::DETAIL_FIELDS, DealFieldCatalog::CATEGORY], true)
            || $customFields->has($field);
    }

    /**
     * @param  list<string>  $values
     * @return array{value: mixed, reason: ?string}
     */
    private function convert(string $field, array $values, LeadQualificationAnswer $answer, ?CustomField $customField, int $companyId): array
    {
        // "select" keeps an option label with a comma in one piece; typed text may list several values.
        $neutral = count($values) > 1
            ? ['kind' => CustomFieldValueConverter::NEUTRAL_LIST, 'value' => $values, 'type' => 'multiselect']
            : ['kind' => CustomFieldValueConverter::NEUTRAL_TEXT, 'value' => $values[0], 'type' => $this->answers->isChoice($answer) ? 'select' : 'text'];

        if (in_array($field, DealFieldCatalog::DETAIL_FIELDS, true)) {
            $text = implode(', ', $values);

            return mb_strlen($text) > DealFieldCatalog::DETAIL_MAX_LENGTH
                ? ['value' => null, 'reason' => self::SKIP_TOO_LONG]
                : ['value' => $text, 'reason' => null];
        }

        if ($field === DealFieldCatalog::CATEGORY) {
            $id = count($values) === 1 ? $this->categoryId($companyId, $values[0]) : null;

            return ['value' => $id, 'reason' => $id === null ? self::SKIP_NOT_CONVERTIBLE : null];
        }

        $options = [];
        foreach ($this->catalog->options($customField) as $option) {
            $options[mb_strtolower($option)] = $option;
        }
        $missing = [];

        return $this->result($this->converter->toCustomField($neutral, $customField, $options, false, $missing));
    }

    /**
     * @param  array{value: mixed, reason: ?string}  $converted
     * @return array{value: mixed, reason: ?string}
     */
    private function result(array $converted): array
    {
        return ['value' => $converted['value'], 'reason' => $converted['reason'] === null ? null : self::SKIP_NOT_CONVERTIBLE];
    }

    private function categoryId(int $companyId, string $value): ?int
    {
        $query = LeadCategory::withoutGlobalScopes()->where('company_id', $companyId);

        $id = ctype_digit($value)
            ? $query->where('id', (int) $value)->value('id')
            : $query->whereRaw('LOWER(category_name) = ?', [mb_strtolower($value)])->value('id');

        return $id === null ? null : (int) $id;
    }

    private function isEmptyOnDeal(Deal $deal, string $field): bool
    {
        if (! $deal->exists) {
            return true;
        }

        $value = $this->currentValue($deal, $field);

        return blank($value) || trim((string) $value) === '[]';
    }

    private function currentValue(Deal $deal, string $field): mixed
    {
        return match (true) {
            in_array($field, DealFieldCatalog::DETAIL_FIELDS, true) => $deal->hibarrFields?->getAttribute($field),
            LeadFieldCatalog::isCustomField($field) => $deal->getCustomFieldsData()['field_'.$this->customFieldId($field)] ?? null,
            default => $deal->getAttribute($field),
        };
    }

    /** A stored value as an agent reads it; null when there is none. */
    private function readable(string $field, mixed $value, bool $isDate): ?string
    {
        if ($field === DealFieldCatalog::CATEGORY && $value) {
            $value = LeadCategory::withoutGlobalScopes()->find($value)?->category_name;
        }

        return implode(', ', $this->parts($value, $isDate)) ?: null;
    }

    /**
     * The separate values in a stored value, so a list and one option with a comma in it stay different.
     *
     * @return list<string>
     */
    private function parts(mixed $value, bool $isDate): array
    {
        if (blank($value)) {
            return [];
        }

        if ($isDate) {
            return [(string) rescue(fn () => Carbon::parse($value)->format(company()?->date_format ?? 'Y-m-d'), $value, false)];
        }

        $list = is_string($value) && str_starts_with($value, '[') ? json_decode($value, true) : null;

        return array_map('strval', is_array($list) ? array_values($list) : [$value]);
    }

    /** @param  array<string, mixed>  $values */
    private function store(Deal $deal, array $values, string $trigger): void
    {
        $details = array_intersect_key($values, array_flip(DealFieldCatalog::DETAIL_FIELDS));
        $columns = array_intersect_key($values, array_flip([DealFieldCatalog::CATEGORY]));
        $custom = [];

        foreach ($values as $field => $value) {
            if (LeadFieldCatalog::isCustomField($field)) {
                // `field_<id>` is the key form that change tracking (timeline, automations) recognises.
                $custom['field_'.$this->customFieldId($field)] = $value;
            }
        }

        if ($columns !== []) {
            $deal->forceFill($columns);
            // On a new deal this is still part of creating it, not a separate update.
            $trigger === QualificationDealWrite::TRIGGER_DEAL_CREATED ? $deal->saveQuietly() : $deal->save();
        }

        if ($details !== []) {
            HibarrDealFields::updateOrCreate(['deal_id' => $deal->id], $details);
        }

        if ($custom !== []) {
            $deal->updateCustomFieldData($custom, (int) $deal->company_id);
        }
    }

    /**
     * A written field can be a package routing trigger. The deal is routed once; mapping is not applied again.
     *
     * @param  list<string>  $fields
     */
    private function routeByWrittenFields(int $dealId, array $fields, bool $packageExplicitlySelected): void
    {
        $this->guarded(function () use ($dealId, $fields, $packageExplicitlySelected) {
            $deal = Deal::query()->find($dealId);
            $keys = $deal
                ? app(PackageRoutingFieldCatalog::class)->routingFieldKeysFromPayload(array_fill_keys($fields, true), (int) $deal->company_id)
                : [];

            if ($keys !== []) {
                app(PackagePipelineRouterService::class)->attemptRoutingFromDealState($deal, $keys, $packageExplicitlySelected);
            }

            return null;
        }, ['deal_id' => $dealId, 'step' => 'package_routing']);
    }

    private function customFieldId(string $field): int
    {
        return (int) str_replace('custom_field_', '', $field);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @param  array<string, mixed>  $context
     * @return T|null null as well when the flag is off or the operation failed
     */
    private function guarded(callable $operation, array $context): mixed
    {
        try {
            return FeatureFlags::enabled(self::FLAG) ? $operation() : null;
        } catch (\Throwable $e) {
            Log::warning('Qualification deal mapping failed', $context + ['error' => $e->getMessage()]);

            return null;
        }
    }
}
