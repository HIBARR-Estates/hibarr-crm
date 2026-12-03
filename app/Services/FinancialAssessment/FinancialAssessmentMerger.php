<?php

namespace App\Services\FinancialAssessment;

use App\Models\FinancialAssessment;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves a duplicate lead's financial assessments onto the lead that survives a merge.
 *
 * Nothing is deleted or rewritten: every assessment keeps its figures, lines, frozen rates
 * and verification, and only changes owner, so the kept lead's history reads as one timeline.
 *
 *  - Both leads have a current final: the survivor's stays current; the duplicate's becomes
 *    superseded history (an older view of the same person, never a second "current").
 *  - Only the duplicate has one: it becomes the survivor's current final, and the survivor's
 *    summary row is rebuilt from it.
 *  - Both have an open draft: the survivor's draft is kept and the duplicate's is discarded
 *    (a lead has at most one open draft). It is soft-deleted, and counted in the merge event.
 *
 * Runs inside the merge transaction, and without the feature flag: the data has to follow
 * the lead even if the feature was later switched off.
 */
class FinancialAssessmentMerger
{
    public function __construct(
        private readonly AssessmentService $assessments,
        private readonly LeadFinancialSummaryProjector $projector,
    ) {}

    /** @return array{moved: int, superseded: int, discarded_drafts: int} counts only, never figures */
    public function merge(Lead $primary, Lead $duplicate): array
    {
        $counts = ['moved' => 0, 'superseded' => 0, 'discarded_drafts' => 0];

        if (! Schema::hasTable('financial_assessments')) {
            return $counts;
        }

        $from = (int) $duplicate->id;
        $to = (int) $primary->id;

        $primaryHasCurrent = $this->exists('current_lead_id', $to);
        $primaryHasDraft = $this->exists('draft_lead_id', $to);
        $promoted = null;

        $rows = DB::table('financial_assessments')->where('lead_id', $from)->orderBy('id')->get(['id', 'status', 'deleted_at']);

        foreach ($rows as $row) {
            $update = ['lead_id' => $to, 'draft_lead_id' => null, 'current_lead_id' => null];

            if ($row->deleted_at === null && $row->status === 'final') {
                if ($primaryHasCurrent) {
                    $update['status'] = 'superseded';
                    $counts['superseded']++;
                } else {
                    $update['current_lead_id'] = $to;
                    $primaryHasCurrent = true;
                    $promoted = (int) $row->id;
                }
            } elseif ($row->deleted_at === null && $row->status === 'draft') {
                if ($primaryHasDraft) {
                    $update['deleted_at'] = now();
                    $counts['discarded_drafts']++;
                } else {
                    $update['draft_lead_id'] = $to;
                    $primaryHasDraft = true;
                }
            }

            DB::table('financial_assessments')->where('id', $row->id)->update($update);
            $counts['moved']++;
        }

        // A line that credited the duplicate as its contributor now credits the kept lead.
        if (Schema::hasTable('financial_assessment_lines')) {
            DB::table('financial_assessment_lines')->where('contributor_lead_id', $from)->update(['contributor_lead_id' => $to]);
        }

        $this->projector->forget($from);

        if ($promoted !== null) {
            $final = FinancialAssessment::withoutGlobalScopes()->findOrFail($promoted);
            $this->projector->project($final, $this->assessments->refreshAfterDays((int) $final->company_id));
        }

        return $counts;
    }

    private function exists(string $column, int $leadId): bool
    {
        return DB::table('financial_assessments')->where($column, $leadId)->whereNull('deleted_at')->exists();
    }
}
