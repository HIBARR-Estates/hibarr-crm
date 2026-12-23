<?php

namespace App\Services\Qualification;

use App\Models\LeadQualificationAnswer;

/**
 * Reads the value(s) an answer stands for, given the mapping's option map. Shared by the lead and deal writers.
 */
class QualificationAnswerResolver
{
    /**
     * Mapped option targets, else the free text, else the raw answer values.
     *
     * @param  array<string, string|null>|null  $optionMap
     * @return list<string>
     */
    public function resolve(LeadQualificationAnswer $answer, ?array $optionMap): array
    {
        $optionMap ??= [];
        $answerValues = $this->answerValues($answer);

        if ($optionMap !== [] && $answerValues !== []) {
            return $this->mapOptions($optionMap, $answerValues);
        }

        $text = trim((string) ($answer->answer_text ?? ''));

        return $text !== '' ? [$text] : $answerValues;
    }

    /**
     * Same, but a chosen option without a map is read as its label. Its raw key is never returned, and the
     * note typed next to it is not the answer.
     *
     * @param  array<string, string|null>|null  $optionMap
     * @return list<string>
     */
    public function resolveReadable(LeadQualificationAnswer $answer, ?array $optionMap): array
    {
        $optionMap ??= [];
        $answerValues = $this->answerValues($answer);

        if ($answerValues === []) {
            $text = trim((string) ($answer->answer_text ?? ''));

            return $text !== '' ? [$text] : [];
        }

        return $optionMap !== []
            ? $this->mapOptions($optionMap, $answerValues)
            : $this->clean($answer->answer_labels ?? []);
    }

    public function isChoice(LeadQualificationAnswer $answer): bool
    {
        return $this->answerValues($answer) !== [];
    }

    /** @return list<string> */
    private function answerValues(LeadQualificationAnswer $answer): array
    {
        return array_values(array_filter(
            array_map('strval', $answer->answer_values ?? []),
            fn (string $value) => $value !== ''
        ));
    }

    /**
     * @param  array<string, string|null>  $optionMap
     * @param  list<string>  $answerValues
     * @return list<string>
     */
    private function mapOptions(array $optionMap, array $answerValues): array
    {
        return $this->clean(array_map(fn (string $key) => $optionMap[$key] ?? '', $answerValues));
    }

    /** @return list<string> */
    private function clean(array $values): array
    {
        return array_values(array_filter(
            array_map(fn ($value) => trim((string) $value), $values),
            fn (string $value) => $value !== ''
        ));
    }
}
