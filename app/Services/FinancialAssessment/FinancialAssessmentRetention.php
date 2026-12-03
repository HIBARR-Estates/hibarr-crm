<?php

namespace App\Services\FinancialAssessment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erases a lead's financial assessments when the lead is deleted.
 *
 * Leads are soft-deleted, so the database's `ON DELETE CASCADE` never fires for the
 * delete people actually perform; and financial figures are among the most sensitive
 * things the CRM holds. The rows are therefore hard-deleted here (lines, every
 * assessment including discarded drafts, and the summary row), the same way call
 * transcripts go with the lead. A merge moves them first and does not call this.
 */
class FinancialAssessmentRetention
{
    /** @return int assessments erased */
    public function purgeForLead(int $leadId): int
    {
        if (! Schema::hasTable('financial_assessments')) {
            return 0;
        }

        return DB::transaction(function () use ($leadId) {
            $ids = DB::table('financial_assessments')->where('lead_id', $leadId)->pluck('id')->all();

            if (Schema::hasTable('lead_financial_summaries')) {
                DB::table('lead_financial_summaries')->where('lead_id', $leadId)->delete();
            }

            if ($ids === []) {
                return 0;
            }

            // Lines first, and the previous-line pointers go with them (a set-null FK would only null them).
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table('financial_assessment_lines')->whereIn('assessment_id', $chunk)->delete();
            }
            DB::table('financial_assessments')->whereIn('id', $ids)->delete();

            return count($ids);
        });
    }
}
