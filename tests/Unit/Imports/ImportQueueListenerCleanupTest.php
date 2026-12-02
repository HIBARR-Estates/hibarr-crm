<?php

namespace Tests\Unit\Imports;

use App\Traits\ImportExcel;
use Closure;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ImportQueueListenerCleanupTest extends TestCase
{
    private function cleanup(Dispatcher $events): void
    {
        $subject = new class
        {
            use ImportExcel;
        };

        $method = new \ReflectionMethod($subject, 'forgetQueueWorkCommandListeners');
        $method->setAccessible(true);
        $method->invoke($subject, $events);
    }

    /** A closure bound to a WorkCommand, like the ones queue:work registers. */
    private function workCommandListener(): Closure
    {
        $command = (new ReflectionClass(WorkCommand::class))->newInstanceWithoutConstructor();

        return Closure::bind(function () {
            return 'worker';
        }, $command, WorkCommand::class);
    }

    public function test_only_work_command_listeners_are_removed(): void
    {
        $events = new Dispatcher();

        $appListener = static fn () => 'app';
        $events->listen(JobFailed::class, $appListener);

        // queue:work slices 1 and 2 each register one; a job registers its own mid-slice.
        $events->listen(JobFailed::class, $this->workCommandListener());
        $jobListener = static fn () => 'job';
        $events->listen(JobFailed::class, $jobListener);
        $events->listen(JobFailed::class, $this->workCommandListener());
        $events->listen(JobProcessed::class, $this->workCommandListener());

        $this->cleanup($events);

        $raw = $events->getRawListeners();

        $this->assertSame([$appListener, $jobListener], $raw[JobFailed::class]);
        $this->assertSame([], $raw[JobProcessed::class] ?? []);
    }

    public function test_it_is_a_no_op_when_no_work_command_listeners_exist(): void
    {
        $events = new Dispatcher();
        $listener = static fn () => 'app';
        $events->listen(JobFailed::class, $listener);

        $this->cleanup($events);

        $this->assertSame([$listener], $events->getRawListeners()[JobFailed::class]);
    }
}
