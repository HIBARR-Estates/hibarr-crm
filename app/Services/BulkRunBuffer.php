<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Holds what a bulk run has to say (one notification, not one per request) while
 * the client works through the run in batches that share a run id.
 */
class BulkRunBuffer
{
    /** How long the contents of an unfinished run are kept. */
    private const TTL_SECONDS = 7200;

    /**
     * Adds a batch's part. False when the caller has to notify by itself: the run was
     * finished before this batch was, or its contents are locked.
     *
     * @param  callable(array<mixed>): array<mixed>  $merge  gets the contents so far
     */
    public function add(string $runId, int $actorId, callable $merge): bool
    {
        $key = $this->key($runId, $actorId);

        try {
            return Cache::lock($key.':lock', 10)->block(5, function () use ($key, $merge) {
                if (Cache::has($key.':finished')) {
                    return false;
                }
                Cache::put($key, $merge(Cache::get($key, [])), self::TTL_SECONDS);

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * Ends the run and hands over its contents, once. Also called when a run stops
     * part-way, possibly while the server is still working on its last batch.
     *
     * @return array<mixed>
     */
    public function finish(string $runId, int $actorId): array
    {
        $key = $this->key($runId, $actorId);

        try {
            return Cache::lock($key.':lock', 10)->block(5, function () use ($key) {
                Cache::put($key.':finished', true, self::TTL_SECONDS);

                return Cache::pull($key, []);
            });
        } catch (LockTimeoutException) {
            Log::warning('Bulk run notification skipped: run is locked', ['actor_id' => $actorId]);

            return [];
        }
    }

    private function key(string $runId, int $actorId): string
    {
        return 'bulk-run:'.$actorId.':'.sha1($runId);
    }
}
