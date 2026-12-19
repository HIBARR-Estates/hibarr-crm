<?php

namespace App\Models;

use App\Services\WhatsNew\WhatsNewService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * App\Models\UserFeatureAnnouncement
 *
 * A user's interaction with a What's New entry. Created the first time the user
 * opens the entry, starts its tour or closes its banner; an entry with no row (and no completed
 * tour) is still "new" for that user while it is inside its new window.
 *
 * @property int $id
 * @property int $user_id
 * @property int $feature_announcement_id
 * @property \Illuminate\Support\Carbon|null $opened_at
 * @property \Illuminate\Support\Carbon|null $tour_started_at
 * @property \Illuminate\Support\Carbon|null $banner_dismissed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\FeatureAnnouncement $announcement
 * @property-read \App\Models\User $user
 */
class UserFeatureAnnouncement extends BaseModel
{
    protected $table = 'user_feature_announcements';

    protected $fillable = [
        'user_id',
        'feature_announcement_id',
        'opened_at',
        'tour_started_at',
        'banner_dismissed_at',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'tour_started_at' => 'datetime',
        'banner_dismissed_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::saved(function (UserFeatureAnnouncement $row) {
            WhatsNewService::forgetUserSummary((int) $row->user_id);
        });
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(FeatureAnnouncement::class, 'feature_announcement_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
