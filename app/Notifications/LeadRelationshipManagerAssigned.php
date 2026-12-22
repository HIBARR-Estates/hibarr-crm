<?php

namespace App\Notifications;

use App\Models\Company;
use App\Models\Lead;

/**
 * In-app notice to a lead's relationship manager about a key event on that lead.
 *
 * Database channel only. Public scalars only (no Eloquent model), for the same
 * queue-serialisation reasons as LeadOwnerAssigned.
 */
class LeadRelationshipManagerAssigned extends BaseNotification
{
    public const EVENT_ASSIGNED = 'assigned';

    /** One digest for a bulk assignment: "added to N leads" instead of N notices. */
    public const EVENT_BULK_ASSIGNED = 'bulk_assigned';

    public const EVENT_OWNER_CHANGED = 'owner_changed';

    public const EVENT_INBOUND_ACTIVITY = 'inbound_activity';

    public const EVENT_SLA_BREACHED = 'sla_breached';

    public const EVENT_TEAM_LEAD_ASSIGNED = 'team_lead_assigned';

    public int $leadId = 0;

    public string $leadName = '';

    public string $event = self::EVENT_ASSIGNED;

    public ?int $companyId = null;

    /** Leads covered by a bulk digest (1 otherwise). */
    public int $count = 1;

    public function __construct(Lead $lead, string $event = self::EVENT_ASSIGNED, int $count = 1)
    {
        $this->count = $count;
        $this->leadId = (int) $lead->id;
        $this->leadName = $this->safeMailText($lead->getAttributes()['client_name'] ?? $lead->client_name ?? '', 200);
        $this->event = $event;
        $this->companyId = $lead->company_id !== null ? (int) $lead->company_id : null;
        // Few columns only: the notification is serialised onto the queue.
        $this->company = $this->companyId !== null
            ? Company::query()->select(['id', 'company_name', 'date_format'])->find($this->companyId)
            : null;

        $this->captureTriggeredByUser();
        $this->initUnsRouting();
    }

    public function via($notifiable): array
    {
        if ($this->isTriggeredByNotifiable($notifiable)) {
            return [];
        }

        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $key = match ($this->event) {
            self::EVENT_BULK_ASSIGNED => 'email.leadRelationshipManager.bulkAssigned',
            self::EVENT_OWNER_CHANGED => 'email.leadRelationshipManager.ownerChanged',
            self::EVENT_INBOUND_ACTIVITY => 'email.leadRelationshipManager.inboundActivity',
            self::EVENT_SLA_BREACHED => 'email.leadRelationshipManager.slaBreached',
            self::EVENT_TEAM_LEAD_ASSIGNED => 'email.leadRelationshipManager.teamLeadAssigned',
            default => 'email.leadRelationshipManager.assigned',
        };

        return [
            'id' => $this->leadId,
            'name' => $this->leadName,
            'event' => $this->event,
            'title' => __('email.leadRelationshipManager.subject'),
            'text' => $this->safeMailText(__($key, ['name' => $this->leadName, 'count' => $this->count]), 240),
        ];
    }
}
