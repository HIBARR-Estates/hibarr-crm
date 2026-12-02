<?php

namespace App\Observers;

use App\Models\CommunicationActivity;
use App\Models\Lead;
use App\Notifications\LeadRelationshipManagerAssigned;
use App\Services\LeadRelationshipManagerService;

/**
 * Tells a lead's relationship managers when an inbound message lands on the lead.
 * Activities are created "pending" and linked to a lead afterwards, so this fires
 * when lead_id is first set (or the activity is created already linked).
 */
class CommunicationActivityRelationshipManagerObserver
{
    public function saved(CommunicationActivity $activity): void
    {
        if (! $activity->lead_id || ! ($activity->wasRecentlyCreated || $activity->wasChanged('lead_id'))) {
            return;
        }

        if (($activity->metadata['direction'] ?? 'inbound') !== 'inbound') {
            return;
        }

        $lead = Lead::withoutGlobalScopes()->find($activity->lead_id);
        if ($lead === null) {
            return;
        }

        try {
            app(LeadRelationshipManagerService::class)
                ->notifyManagers($lead, LeadRelationshipManagerAssigned::EVENT_INBOUND_ACTIVITY);
        } catch (\Throwable $e) {
            \Log::warning('Could not notify relationship managers of inbound activity', ['error' => $e->getMessage()]);
        }
    }
}
