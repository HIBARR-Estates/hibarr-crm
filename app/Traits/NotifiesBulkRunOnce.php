<?php

namespace App\Traits;

use App\Notifications\BulkActionCompleted;
use App\Services\BulkRunBuffer;
use Illuminate\Http\Request;

/** Sends one BulkActionCompleted email per bulk run, also when the client sends it in batches. */
trait NotifiesBulkRunOnce
{
    /** @param list<array{label: string, url?: string|null}> $records */
    protected function notifyBulkAction(Request $request, string $module, string $action, array $records): void
    {
        $runId = (string) $request->input('bulk_run_id');

        if ($runId === '') {
            $this->sendBulkActionCompleted($module, $action, $records);

            return;
        }

        $held = app(BulkRunBuffer::class)->add($runId, (int) user()->id, fn (array $run) => [
            'module' => $module,
            'action' => $action,
            'records' => array_merge($run['records'] ?? [], $records),
        ]);

        if (! $held) {
            $this->sendBulkActionCompleted($module, $action, $records);
        }

        if ($request->boolean('bulk_run_final')) {
            $this->finishBulkRunNotification($request, stopped: false);
        }
    }

    /** $stopped: the client gave up part-way, so the email must not say the action completed. */
    protected function finishBulkRunNotification(Request $request, bool $stopped = true): void
    {
        $runId = (string) $request->input('bulk_run_id');

        if ($runId !== '') {
            app(BulkRunBuffer::class)->finish(
                $runId,
                (int) user()->id,
                fn (array $run) => $this->sendBulkActionCompleted($run['module'], $run['action'], $run['records'], $stopped),
            );
        }
    }

    private function sendBulkActionCompleted(string $module, string $action, array $records, bool $stopped = false): void
    {
        if (user() && $records !== []) {
            user()->notify(new BulkActionCompleted($module, $action, count($records), $records, $stopped));
        }
    }
}
