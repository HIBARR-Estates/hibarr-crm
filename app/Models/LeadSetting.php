<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class LeadSetting extends BaseModel
{
    use HasCompany, HasFactory;

    protected $table = 'lead_setting';

    /**
     * Persist the first-contact SLA for the current company.
     *
     * Assigned rather than mass-filled: this model declares no $fillable, so
     * it is totally guarded and fill() would throw.
     */
    public static function persistFirstContactSlaHours(int $hours, int $userId): self
    {
        $companyId = company()->id;
        $row = static::where('company_id', $companyId)->first();

        if (! $row) {
            $row = new static;
            $row->company_id = $companyId;
            $row->user_id = $userId;
        }

        $row->first_contact_sla_hours = $hours;
        $row->save();

        return $row;
    }

    /**
     * Persist what the lead table's contact call-to-action does per recommended method.
     *
     * @param  array<string, string>  $actions  method => action, already validated
     */
    public static function persistContactCtaActions(array $actions, int $userId): self
    {
        $companyId = company()->id;
        $row = static::where('company_id', $companyId)->first();

        if (! $row) {
            $row = new static;
            $row->company_id = $companyId;
            $row->user_id = $userId;
        }

        $row->contact_cta_actions = json_encode($actions);
        $row->save();

        return $row;
    }
}
