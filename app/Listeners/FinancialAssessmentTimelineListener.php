<?php

namespace App\Listeners;

use App\Events\FinancialAssessmentFinalised;
use App\Events\FinancialAssessmentVerified;
use App\Models\FinancialAssessment;
use App\Models\Lead;
use App\Scopes\CompanyScope;
use App\Traits\RecordsCrmEvents;
use Illuminate\Support\Facades\Log;

/**
 * Puts financial assessment milestones on the lead's timeline: finalised, verified and an
 * "available now" override. The rows say who did it and which assessment, never an amount
 * or a reason; the figures stay behind the financial permissions on the Financials tab.
 * A failure here is logged and never undoes the finalise or verify.
 */
class FinancialAssessmentTimelineListener
{
    use RecordsCrmEvents;

    public function handleFinalised(FinancialAssessmentFinalised $event): void
    {
        $assessment = $event->assessment;
        $userId = $this->actor($assessment->prepared_by_user_id);

        $this->record('financial_assessment_finalised', $assessment, $userId, [
            'comment' => 'Financial assessment finalised',
            'source' => $assessment->source->value,
        ]);

        if ($assessment->available_now_override !== null) {
            $this->record('financial_assessment_override', $assessment, $userId, [
                'comment' => 'Available now was overridden',
            ]);
        }
    }

    public function handleVerified(FinancialAssessmentVerified $event): void
    {
        $assessment = $event->assessment;

        $this->record('financial_assessment_verified', $assessment, $this->actor($assessment->verified_by_user_id), [
            'comment' => 'Financial assessment verified',
        ]);
    }

    /** @param  array<string, mixed>  $metadata */
    private function record(string $slug, FinancialAssessment $assessment, ?int $userId, array $metadata): void
    {
        try {
            $lead = Lead::withoutGlobalScope(CompanyScope::class)->find($assessment->lead_id);
            if ($lead === null) {
                return;
            }

            $this->recordCrmEvent($slug, $lead, [
                'company_id' => (int) $assessment->company_id,
                'user_id' => $userId,
                'metadata' => $metadata + [
                    'assessment_id' => (int) $assessment->id,
                    'as_of_date' => $assessment->as_of_date->toDateString(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[FinancialAssessmentTimelineListener] could not record the timeline event', [
                'slug' => $slug,
                'assessment_id' => $assessment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** The signed-in person who acted, else whoever the assessment names. */
    private function actor(?int $fallback): ?int
    {
        $user = function_exists('user') ? user() : auth()->user();

        return $user?->id ? (int) $user->id : $fallback;
    }
}
