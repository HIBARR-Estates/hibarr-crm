<?php

namespace App\Support;

use App\Models\LeadSetting;

/**
 * What the call-to-action next to a lead's contact clock does, per recommended contact method.
 *
 * A channel recommends a method (call, WhatsApp or email). On the lead table that shows as a button;
 * which CRM action the button runs is a company setting, chosen from the actions listed here:
 *  - call: place the call through the softphone / click-to-call (falls back to opening the lead
 *    when the user has no line or the lead has no number);
 *  - open_whatsapp: open a WhatsApp chat with the lead's number in a new tab;
 *  - compose_email: open the lead with the email composer ready;
 *  - log_action: open the lead with the log-an-action form ready;
 *  - open_lead: just open the lead.
 */
final class ContactCtaActions
{
    public const METHODS = ['call', 'whatsapp', 'email'];

    /** @var array<string, list<string>> The actions each method may be mapped to. */
    public const ALLOWED = [
        'call' => ['call', 'log_action', 'open_lead'],
        'whatsapp' => ['open_whatsapp', 'log_action', 'open_lead'],
        'email' => ['compose_email', 'log_action', 'open_lead'],
    ];

    /** @var array<string, string> */
    public const DEFAULTS = [
        'call' => 'call',
        'whatsapp' => 'open_whatsapp',
        'email' => 'compose_email',
    ];

    /**
     * The saved mapping with defaults filled in; an action no longer allowed for its method falls back
     * to the default.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, string>
     */
    public static function resolve(?array $stored): array
    {
        $out = [];
        foreach (self::METHODS as $method) {
            $value = $stored[$method] ?? null;
            $out[$method] = is_string($value) && in_array($value, self::ALLOWED[$method], true)
                ? $value
                : self::DEFAULTS[$method];
        }

        return $out;
    }

    /** The current company's mapping. @return array<string, string> */
    public static function forCompany(): array
    {
        $stored = LeadSetting::value('contact_cta_actions');
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        return self::resolve(is_array($stored) ? $stored : null);
    }
}
