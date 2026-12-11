<?php

namespace App\Http\Controllers\Concerns;

use App\Models\SoftphoneCallPoolAgent;
use App\Models\SoftphoneDevice;
use App\Support\FeatureFlags;

/**
 * Shared gate for endpoints an agent calls to place or receive a call on a
 * softphone line: the feature is on and the user may call on that line.
 */
trait FindsCallableSoftphoneDevice
{
    protected function assertSoftphoneEnabled(): void
    {
        abort_unless(FeatureFlags::enabled('crm.softphone'), 404);
    }

    /** A line of this company that the current user may call on. */
    protected function findCallableDevice(int $id): SoftphoneDevice
    {
        $this->assertSoftphoneEnabled();

        $currentUser = user();
        abort_if(
            $currentUser === null
            || (($currentUser->status ?? 'active') !== 'active')
            || (($currentUser->login ?? 'enable') === 'disable'),
            403
        );

        abort_403(
            ! $currentUser->hasRole('admin')
            && ! in_array($currentUser->permission('make_softphone_calls'), ['all', 'added'], true)
        );

        if (! $currentUser->hasRole('admin')) {
            $allowedLines = SoftphoneCallPoolAgent::allowedDeviceIdsForUser(
                (int) company()->id,
                (int) $currentUser->id
            );
            abort_if($allowedLines !== null && ! in_array($id, $allowedLines, true), 403);
        }

        return SoftphoneDevice::findOrFail($id);
    }
}
