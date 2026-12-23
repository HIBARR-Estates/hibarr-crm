<?php

namespace App\Services\Qualification;

use App\Models\CustomField;
use App\Models\CustomFieldGroup;
use App\Models\Deal;
use App\Models\LeadCategory;
use App\Models\LeadPipeline;
use App\Models\PipelineFieldScope;
use App\Services\CustomFieldMapping\CustomFieldValueConverter;
use App\Services\PipelineScopeResolverService;
use Illuminate\Support\Collection;

/**
 * The deal fields a qualification answer may be written into. The deal-side twin of LeadFieldCatalog.
 *
 * Deliberately absent: value, currency, products and packages (they feed payment requests and commission),
 * agent, pipeline, stage, outcome, lock, files, and payment or contract statuses.
 */
class DealFieldCatalog
{
    /** Text columns on `hibarr_deal_custom_fields` (varchar 255). */
    public const DETAIL_FIELDS = ['interested_in', 'motivation', 'purchase_timeline', 'budget_range', 'message'];

    public const CLOSE_DATE = 'close_date';

    public const CATEGORY = 'category_id';

    public const DETAIL_MAX_LENGTH = 255;

    private const CHOICE_TYPES = ['select', 'radio', 'multiselect', 'checkbox'];

    private const CUSTOM_FIELD_TYPES = ['text', 'textarea', 'email', 'url', 'number', 'date', ...self::CHOICE_TYPES];

    public function __construct(
        private PipelineScopeResolverService $scopes,
        private CustomFieldValueConverter $converter,
    ) {}

    /**
     * Fields for the settings page, each with the pipelines it is hidden in.
     *
     * @return list<array{value: string, label: string, group: string, type: string, values: list<array{value: string, label: string}>, hidden_in: list<int>}>
     */
    public function fields(int $companyId): array
    {
        $pipelineIds = LeadPipeline::withoutGlobalScopes()->where('company_id', $companyId)->pluck('id')->all();
        $customFields = $this->customFields($companyId);
        $hiddenIn = [];

        foreach ($pipelineIds as $pipelineId) {
            foreach ($this->hiddenFields((int) $pipelineId, $companyId, $customFields) as $field) {
                $hiddenIn[$field][] = (int) $pipelineId;
            }
        }

        return array_map(
            fn (array $field) => $field + ['hidden_in' => $hiddenIn[$field['value']] ?? []],
            $this->definitions($companyId, $customFields),
        );
    }

    /** @return array<string, string> field key => label */
    public function labels(int $companyId): array
    {
        return array_column($this->definitions($companyId, $this->customFields($companyId), withValues: false), 'label', 'value');
    }

    /**
     * Fields a pipeline never shows, in any of its stages.
     *
     * @param  Collection<int, CustomField>|null  $customFields
     * @return list<string>
     */
    public function hiddenFields(int $pipelineId, int $companyId, ?Collection $customFields = null): array
    {
        $visibleKeys = $this->scopes->resolveAllFieldKeys($pipelineId, Deal::CUSTOM_FIELD_MODEL, $companyId);
        $categoryIds = $this->scopes->resolveAllCategoryIds($pipelineId, $companyId);
        $hidden = [];

        $isHiddenKey = fn (string $type, string $key) => $visibleKeys !== null && ! in_array("{$type}:{$key}", $visibleKeys, true);

        foreach (self::DETAIL_FIELDS as $field) {
            if ($isHiddenKey(PipelineFieldScope::TYPE_HIBARR_FIELD, $field)) {
                $hidden[] = $field;
            }
        }

        foreach ([self::CLOSE_DATE, self::CATEGORY] as $field) {
            if ($isHiddenKey(PipelineFieldScope::TYPE_NATIVE_FIELD, $field)) {
                $hidden[] = $field;
            }
        }

        foreach ($customFields ?? $this->customFields($companyId) as $customField) {
            $categoryHidden = $categoryIds !== null
                && $customField->custom_field_category_id
                && ! in_array((int) $customField->custom_field_category_id, array_map('intval', $categoryIds), true);

            if ($categoryHidden || $isHiddenKey(PipelineFieldScope::TYPE_CUSTOM_FIELD, (string) $customField->id)) {
                $hidden[] = 'custom_field_'.$customField->id;
            }
        }

        return $hidden;
    }

    /** @return Collection<int, CustomField> */
    public function customFields(int $companyId): Collection
    {
        $groupIds = CustomFieldGroup::withoutGlobalScopes()->where('model', Deal::CUSTOM_FIELD_MODEL)->pluck('id');

        return CustomField::withoutGlobalScopes()
            ->whereIn('custom_field_group_id', $groupIds)
            ->where('company_id', $companyId)
            ->whereIn('type', self::CUSTOM_FIELD_TYPES)
            ->orderBy('label')
            ->get();
    }

    /**
     * @param  Collection<int, CustomField>  $customFields
     * @return list<array{value: string, label: string, group: string, type: string, values: list<array{value: string, label: string}>}>
     */
    private function definitions(int $companyId, Collection $customFields, bool $withValues = true): array
    {
        $fields = [];

        foreach (self::DETAIL_FIELDS as $name) {
            $fields[] = ['value' => $name, 'label' => ucfirst(str_replace('_', ' ', $name)), 'group' => 'Deal details', 'type' => 'text', 'values' => []];
        }

        $fields[] = ['value' => self::CLOSE_DATE, 'label' => 'Close date', 'group' => 'Deal details', 'type' => 'date', 'values' => []];
        $fields[] = [
            'value' => self::CATEGORY,
            'label' => 'Category',
            'group' => 'Deal details',
            'type' => 'select',
            'values' => $withValues ? $this->categoryValues($companyId) : [],
        ];

        foreach ($customFields as $customField) {
            $fields[] = [
                'value' => 'custom_field_'.$customField->id,
                'label' => (string) $customField->label,
                'group' => 'Custom fields',
                'type' => (string) $customField->type,
                'values' => in_array($customField->type, self::CHOICE_TYPES, true)
                    ? array_map(fn (string $value) => ['value' => $value, 'label' => $value], $this->options($customField))
                    : [],
            ];
        }

        return $fields;
    }

    /** @return list<string> */
    public function options(CustomField $customField): array
    {
        return array_values(array_filter(array_map('trim', $this->converter->optionList($customField)), fn (string $option) => $option !== ''));
    }

    /** @return list<array{value: string, label: string}> */
    private function categoryValues(int $companyId): array
    {
        return LeadCategory::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->orderBy('category_name')
            ->get(['id', 'category_name'])
            ->map(fn (LeadCategory $category) => ['value' => (string) $category->id, 'label' => (string) $category->category_name])
            ->values()
            ->all();
    }
}
