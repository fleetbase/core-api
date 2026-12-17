<?php

namespace Fleetbase\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Spatie\ScheduleMonitor\Support\ScheduledTasks\ScheduledTaskFactory;

/**
 * A scheduled task a system admin runs now from Admin → Scheduled tasks
 * (POST int/v1/schedule-monitor/{id}/run).
 *
 * Runs on a queue worker, where the whole schedule is defined, and dispatches the same
 * starting/finished/failed events `schedule:run` does, so the schedule monitor records the
 * run like any other. A task defined with withoutOverlapping() is skipped while it is
 * already running.
 */
class RunScheduledTask implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * A task that fails is reported, not retried: the next scheduled run retries it.
     */
    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public string $taskName)
    {
    }

    public function handle(): void
    {
        $event = static::findEvent($this->taskName);
        if (!$event) {
            throw new \RuntimeException("The scheduled task \"{$this->taskName}\" is not in this server's schedule.");
        }

        $events  = app('events');
        $started = microtime(true);
        $events->dispatch(new ScheduledTaskStarting($event));

        try {
            $event->run(app());
        } catch (\Throwable $e) {
            $events->dispatch(new ScheduledTaskFailed($event, $e));

            throw $e;
        }

        $events->dispatch(new ScheduledTaskFinished($event, round(microtime(true) - $started, 2)));
    }

    /**
     * The scheduled event the schedule monitor knows by this name.
     */
    public static function findEvent(string $name, ?Schedule $schedule = null): ?Event
    {
        $schedule ??= app(Schedule::class);

        foreach ($schedule->events() as $event) {
            if (ScheduledTaskFactory::createForEvent($event)->name() === $name) {
                return $event;
            }
        }

        return null;
    }
}
