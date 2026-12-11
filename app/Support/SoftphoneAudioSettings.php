<?php

namespace App\Support;

use App\Models\SoftphoneAudioConfig;
use Illuminate\Validation\Rule;

/**
 * Call audio an admin sets for the softphone: how the microphone is captured
 * and processed and which codecs are offered. Agents cannot change any of it.
 *
 * Stored as the `settings` JSON of a `softphone_audio_configs` row, either for
 * every line of the company ("all lines") or for one line. A row only holds
 * the keys the admin overrode; resolve() lays defaults <- all lines <- line.
 *
 * Keys:
 *   - `mic_profile`        processing profile (see MIC_PROFILES in the browser)
 *   - `mic_gain`           manual pre-amp multiplier before the compressor
 *   - `rnnoise`            run the denoiser worklet
 *   - `echo_cancellation`  getUserMedia echoCancellation constraint
 *   - `noise_suppression`  getUserMedia noiseSuppression constraint
 *   - `auto_gain_control`  getUserMedia autoGainControl constraint
 *   - `codec_order`        codecs in the order the SDP offers them
 *
 * Mirrored by DEFAULT_AUDIO_CONFIG in resources/js/lib/softphone/audioConfig.ts,
 * which the browser falls back to when the config cannot be fetched.
 */
class SoftphoneAudioSettings
{
    public const PROFILES = ['clear', 'multi_speaker_room', 'pstn_call', 'raw'];

    public const CODECS = ['opus', 'g722', 'pcmu', 'pcma'];

    public const MIN_GAIN = 0.5;

    public const MAX_GAIN = 20.0;

    public const DEFAULTS = [
        'mic_profile' => 'clear',
        'mic_gain' => 4.5,
        'rnnoise' => true,
        'echo_cancellation' => true,
        'noise_suppression' => false,
        'auto_gain_control' => true,
        'codec_order' => ['opus', 'g722', 'pcmu', 'pcma'],
    ];

    public const SOURCE_DEFAULT = 'default';

    public const SOURCE_ALL_LINES = 'all_lines';

    public const SOURCE_LINE = 'line';

    /** @return array<string, mixed> validator rules, keyed under `settings`. */
    public static function rules(): array
    {
        return [
            'settings' => ['required', 'array'],
            'settings.mic_profile' => ['nullable', 'string', Rule::in(self::PROFILES)],
            'settings.mic_gain' => ['nullable', 'numeric', 'between:'.self::MIN_GAIN.','.self::MAX_GAIN],
            'settings.rnnoise' => ['nullable', 'boolean'],
            'settings.echo_cancellation' => ['nullable', 'boolean'],
            'settings.noise_suppression' => ['nullable', 'boolean'],
            'settings.auto_gain_control' => ['nullable', 'boolean'],
            'settings.codec_order' => ['nullable', 'array', 'min:1', 'max:'.count(self::CODECS)],
            'settings.codec_order.*' => ['string', 'distinct', Rule::in(self::CODECS)],
        ];
    }

    /**
     * Keep only the keys the admin set, so a stored row holds overrides and
     * nothing else. Null and blank values mean "inherit".
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        $out = [];

        foreach (array_keys(self::DEFAULTS) as $key) {
            $value = $input[$key] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $out[$key] = match ($key) {
                'mic_profile' => (string) $value,
                'mic_gain' => round((float) $value, 2),
                'codec_order' => array_values(array_map('strval', $value)),
                default => (bool) $value,
            };
        }

        return $out;
    }

    /**
     * Effective audio for a line, from one query: defaults, then the all-lines
     * row, then the line's own row, key by key. Never cached: an admin's change
     * must reach the very next call.
     *
     * @return array{settings: array<string, mixed>, sources: array<string, string>}
     */
    public static function resolve(int $companyId, ?int $deviceId): array
    {
        $rows = SoftphoneAudioConfig::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('scope_key', [0, $deviceId ?? 0])
            ->get()
            ->keyBy(fn (SoftphoneAudioConfig $row): int => (int) $row->softphone_device_id);

        return self::merge(
            $rows->get(0)?->settings ?? [],
            $deviceId !== null ? ($rows->get($deviceId)?->settings ?? []) : [],
        );
    }

    /**
     * Lay the overrides over the defaults, key by key, and say where each
     * effective value came from.
     *
     * @param  array<string, mixed>  $allLines
     * @param  array<string, mixed>  $line
     * @return array{settings: array<string, mixed>, sources: array<string, string>}
     */
    public static function merge(array $allLines, array $line): array
    {
        $settings = self::DEFAULTS;
        $sources = array_fill_keys(array_keys(self::DEFAULTS), self::SOURCE_DEFAULT);

        foreach ([self::SOURCE_ALL_LINES => $allLines, self::SOURCE_LINE => $line] as $source => $overrides) {
            foreach (array_intersect_key($overrides, self::DEFAULTS) as $key => $value) {
                $settings[$key] = $value;
                $sources[$key] = $source;
            }
        }

        return ['settings' => $settings, 'sources' => $sources];
    }
}
