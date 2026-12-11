<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Admin-set call audio for one line, or for every line of the company when
 * `softphone_device_id` is null. `settings` only holds the keys the admin
 * overrode; App\Support\SoftphoneAudioSettings merges them over the defaults.
 */
class SoftphoneAudioConfig extends BaseModel
{
    use HasCompany;

    protected $table = 'softphone_audio_configs';

    protected $fillable = [
        'company_id',
        'softphone_device_id',
        'settings',
        'updated_by',
    ];

    protected $casts = [
        'settings' => 'array',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(SoftphoneDevice::class, 'softphone_device_id');
    }
}
