<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Carbon\Carbon;
use Cron\CronExpression;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Jobs\RunScheduledTask;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Support\AdminAudit;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon as SupportCarbon;
use Spatie\ScheduleMonitor\Models\MonitoredScheduledTask;
use Spatie\ScheduleMonitor\Models\MonitoredScheduledTaskLogItem;

class ScheduleMonitorController extends Controller
{
    /**
     * Retrieve all scheduled tasks.
     *
     * This method returns a list of all monitored scheduled tasks.
     *
     * @param AdminRequest $request the incoming admin request
     *
     * @return \Illuminate\Http\JsonResponse returns the list of tasks as a JSON response
     */
    public function tasks(AdminRequest $request)
    {
        $tasks = MonitoredScheduledTask::all();
        $tasks = $tasks->map(function ($task) {
            $task->last_started_at_fmt  = $task->last_started_at instanceof Carbon ? $task->last_started_at->format('H:i j, M Y') : '-';
            $task->last_finished_at_fmt = $task->last_finished_at instanceof Carbon ? $task->last_finished_at->format('H:i j, M Y') : '-';
            $task->last_failed_at_fmt   = $task->last_failed_at instanceof Carbon ? $task->last_failed_at->format('H:i j, M Y') : '-';

            return static::withSchedule($task);
        });

        return response()->json($tasks);
    }

    /**
     * Retrieve log entries for a specific task.
     *
     * This method returns all log entries associated with a given scheduled task.
     *
     * @param int          $taskId  the ID of the monitored scheduled task
     * @param AdminRequest $request the incoming admin request
     *
     * @return \Illuminate\Http\JsonResponse returns the task logs as a JSON response
     */
    public function logs($taskId, AdminRequest $request)
    {
        $logs = MonitoredScheduledTaskLogItem::where('monitored_scheduled_task_id', $taskId)->latest('created_at')->take(20)->where('type', 'finished')->get();
        $logs = $logs->map(function ($log) {
            $log->created_at_fmt = $log->created_at instanceof Carbon ? $log->created_at->format('H:i Y-m-d') : '-';

            return $log;
        });

        return response()->json($logs);
    }

    /**
     * Finds a monitored scheduled task by its ID and returns it with formatted dates.
     *
     * This method retrieves a monitored scheduled task based on the provided task ID.
     * If the task is found, it formats the date-related fields (`last_started_at`,
     * `last_finished_at`, `last_failed_at`) into a more readable format.
     * If the task is not found, it returns a 404 error response.
     *
     * @param int|string   $taskId  the ID of the monitored scheduled task to find
     * @param AdminRequest $request the incoming request, containing any additional parameters
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response with the task data or an error message
     */
    public function findRecord($taskId, AdminRequest $request)
    {
        $task = MonitoredScheduledTask::where('id', $taskId)->first();
        if ($task) {
            $task->last_started_at_fmt  = $task->last_started_at instanceof Carbon ? $task->last_started_at->format('H:i j, M Y') : '-';
            $task->last_finished_at_fmt = $task->last_finished_at instanceof Carbon ? $task->last_finished_at->format('H:i j, M Y') : '-';
            $task->last_failed_at_fmt   = $task->last_failed_at instanceof Carbon ? $task->last_failed_at->format('H:i j, M Y') : '-';

            return response()->json(static::withSchedule($task));
        }

        return response()->error('No monitored task found.', 404);
    }

    /**
     * Run a scheduled task now (POST int/v1/schedule-monitor/{id}/run).
     *
     * Queued, so the request answers at once; the run is recorded by the schedule monitor
     * like a scheduled one, and a task that cannot be found on the worker lands in failed jobs.
     */
    public function run($taskId, AdminRequest $request)
    {
        $task = MonitoredScheduledTask::where('id', $taskId)->first();
        if (!$task) {
            return response()->error('No monitored task found.', 404);
        }

        app(Dispatcher::class)->dispatch(new RunScheduledTask($task->name));

        $log = AdminAudit::record('schedule.task_run', [
            'subject_type' => 'scheduled_task',
            'subject_uuid' => (string) $task->id,
            'subject_name' => $task->name,
            'meta'         => ['cron_expression' => $task->cron_expression],
        ]);

        return response()->json([
            'status'    => 'started',
            'audit_log' => $log ? AdminAuditLog::toAuditArrays([$log])[0] : null,
        ], 202);
    }

    /**
     * Add `next_run_at` and `is_stale` (the last due run has not started within the task's
     * grace time) to a task row.
     */
    public static function withSchedule(MonitoredScheduledTask $task): MonitoredScheduledTask
    {
        $task->next_run_at = null;
        $task->is_stale    = false;

        try {
            $timezone = $task->timezone ?: config('app.timezone', 'UTC');
            $cron     = new CronExpression((string) $task->cron_expression);
            $now      = SupportCarbon::now();
            $next     = SupportCarbon::instance($cron->getNextRunDate($now, 0, false, $timezone));
            $previous = SupportCarbon::instance($cron->getPreviousRunDate($now, 0, false, $timezone));
        } catch (\Throwable $e) {
            return $task;
        }

        $graceEnds = $previous->copy()->addMinutes((int) ($task->grace_time_in_minutes ?? 5));
        $started   = $task->last_started_at ? SupportCarbon::parse($task->last_started_at) : null;
        $tracked   = $task->created_at ? SupportCarbon::parse($task->created_at) : null;

        $task->next_run_at = $next->toIso8601String();
        $task->is_stale    = $now->greaterThan($graceEnds)
            && (!$tracked || $tracked->lessThan($previous))
            && (!$started || $started->lessThan($previous));

        return $task;
    }
}
