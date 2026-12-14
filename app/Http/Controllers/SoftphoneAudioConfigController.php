<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsCallableSoftphoneDevice;
use App\Models\SoftphoneAudioConfig;
use App\Models\SoftphoneDevice;
use App\Support\CallAccess;
use App\Support\SoftphoneAudioSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Call audio is set by call managers only and applied to every call. Agents
 * read the effective config for the line they are about to use (never cached,
 * so a change reaches the next call); managers read and edit the overrides.
 */
class SoftphoneAudioConfigController extends AccountBaseController
{
    use FindsCallableSoftphoneDevice;

    /** Scope segment of the PUT route that stands for "every line". */
    public const SCOPE_ALL = 'all';

    /** Effective audio for one line, fetched by the browser before each call. */
    public function show(int $id): JsonResponse
    {
        $device = $this->findCallableDevice($id);

        return response()
            ->json([
                'status' => 'success',
                'data' => SoftphoneAudioSettings::resolve((int) company()->id, $device->id),
            ])
            ->header('Cache-Control', 'no-store, max-age=0');
    }

    /** Everything the Audio settings tab shows. */
    public function index(): JsonResponse
    {
        $this->assertCanManageAudio();

        return $this->payload();
    }

    /** Create or replace the overrides of "all lines" or of one line. */
    public function upsert(Request $request, string $scope): JsonResponse
    {
        $this->assertCanManageAudio();
        $deviceId = $this->scopeDeviceId($scope);

        $validated = $request->validate(SoftphoneAudioSettings::rules());
        $settings = SoftphoneAudioSettings::normalize($validated['settings']);

        // A row holds overrides only: with none left there is nothing to keep.
        if ($settings === []) {
            $this->scopedQuery($deviceId)->delete();

            return $this->payload();
        }

        SoftphoneAudioConfig::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $this->companyId(), 'softphone_device_id' => $deviceId],
            ['settings' => $settings, 'updated_by' => (int) user()->id],
        );

        return $this->payload();
    }

    /** Drop a line's overrides so it follows "all lines" again. */
    public function destroy(int $lineId): JsonResponse
    {
        $this->assertCanManageAudio();
        $this->scopeDeviceId((string) $lineId);

        $this->scopedQuery($lineId)->delete();

        return $this->payload();
    }

    private function assertCanManageAudio(): void
    {
        $this->assertSoftphoneEnabled();
        abort_unless(CallAccess::canManageCalls(user()), 403);
    }

    private function companyId(): int
    {
        return (int) company()->id;
    }

    /** Null for "all lines"; otherwise the id of a line of this company. */
    private function scopeDeviceId(string $scope): ?int
    {
        if ($scope === self::SCOPE_ALL) {
            return null;
        }

        abort_unless(ctype_digit($scope), 404);

        return SoftphoneDevice::query()
            ->where('company_id', $this->companyId())
            ->findOrFail((int) $scope)
            ->id;
    }

    private function scopedQuery(?int $deviceId)
    {
        return SoftphoneAudioConfig::withoutGlobalScopes()
            ->where('company_id', $this->companyId())
            ->where('scope_key', $deviceId ?? 0);
    }

    /**
     * The fresh state of the tab, so the browser can patch what it holds:
     * stored overrides plus the effective values (and where each came from)
     * for "all lines" and for every line.
     */
    private function payload(): JsonResponse
    {
        $overrides = SoftphoneAudioConfig::withoutGlobalScopes()
            ->where('company_id', $this->companyId())
            ->get()
            ->keyBy(fn (SoftphoneAudioConfig $row): int => (int) $row->softphone_device_id)
            ->map(fn (SoftphoneAudioConfig $row): array => $row->settings);

        $allLines = $overrides->get(0, []);

        $lines = SoftphoneDevice::query()
            ->where('company_id', $this->companyId())
            ->orderByDesc('is_default')
            ->orderBy('label')
            ->get(['id', 'label', 'is_active'])
            ->map(fn (SoftphoneDevice $device): array => [
                'id' => $device->id,
                'label' => $device->label,
                'is_active' => $device->is_active !== false,
                'overrides' => $overrides->get($device->id),
                'effective' => SoftphoneAudioSettings::merge($allLines, $overrides->get($device->id, [])),
            ])
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'defaults' => SoftphoneAudioSettings::DEFAULTS,
                'all_lines' => [
                    'overrides' => $allLines,
                    'effective' => SoftphoneAudioSettings::merge($allLines, []),
                ],
                'lines' => $lines,
            ],
        ]);
    }
}
