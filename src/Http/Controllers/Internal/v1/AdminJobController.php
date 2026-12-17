<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminQueues;
use Fleetbase\Support\QueueHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Queues and failed jobs for system admins.
 *
 * GET    int/v1/admin/jobs/queues
 * GET    int/v1/admin/jobs/failed?queue=&query=&page=&limit=
 * GET    int/v1/admin/jobs/failed/{uuid}
 * POST   int/v1/admin/jobs/failed/retry   { ids?: [], all?: bool, queue? }
 * DELETE int/v1/admin/jobs/failed/{uuid}
 * POST   int/v1/admin/jobs/failed/flush   [admin.confirmed]
 */
class AdminJobController extends Controller
{
    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    /**
     * The most jobs one "retry all" pushes back; the response says how many remain.
     */
    public const RETRY_ALL_LIMIT = 1000;

    public function queues(Request $request): JsonResponse
    {
        $queues = array_map(fn (array $queue) => array_filter([
            'name'       => $queue['name'],
            'connection' => $queue['connection'],
            'size'       => $queue['size'],
            'error'      => $queue['error'] ?? null,
        ], fn ($value, $key) => $value !== null || $key === 'size', ARRAY_FILTER_USE_BOTH), AdminQueues::sizes());

        return response()->json([
            'queues' => $queues,
            'worker' => QueueHeartbeat::status(),
        ]);
    }

    public function failed(Request $request): JsonResponse
    {
        $limit = min(static::MAX_LIMIT, max(1, (int) $request->input('limit', static::DEFAULT_LIMIT)));
        $page  = max(1, (int) $request->input('page', 1));

        try {
            [$rows, $total] = AdminQueues::listFailed($this->filter($request, 'queue'), $this->filter($request, 'query'), $page, $limit);
        } catch (\Throwable $e) {
            return response()->error('Failed jobs cannot be read: ' . $e->getMessage(), 503);
        }

        return response()->json([
            'failed_jobs' => array_map(fn ($job) => AdminQueues::present($job), $rows),
            'meta'        => [
                'total'        => $total,
                'current_page' => $page,
                'last_page'    => max(1, (int) ceil($total / $limit)),
                'per_page'     => $limit,
            ],
        ]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $job = AdminQueues::findFailed($uuid);
        if (!$job) {
            return response()->error('Failed job not found.', 404);
        }

        return response()->json(['failed_job' => AdminQueues::present($job, true)]);
    }

    public function retry(Request $request): JsonResponse
    {
        $request->validate([
            'ids'   => ['required_without:all', 'array', 'max:' . static::RETRY_ALL_LIMIT],
            'ids.*' => ['string', 'max:191'],
            'all'   => ['sometimes', 'boolean'],
            'queue' => ['sometimes', 'nullable', 'string', 'max:191'],
        ]);

        $all   = $request->boolean('all');
        $queue = $this->filter($request, 'queue');
        $ids   = $all ? AdminQueues::failedIds($queue, static::RETRY_ALL_LIMIT) : (array) $request->input('ids', []);

        if (!$ids) {
            return response()->json(['retried' => [], 'missing' => [], 'errors' => [], 'remaining' => 0, 'audit_log' => null]);
        }

        $result    = AdminQueues::retry($ids);
        $remaining = $all ? AdminQueues::failedCount() : 0;
        $log       = null;

        if ($result['retried']) {
            $count = count($result['retried']);
            $log   = AdminAudit::record('job.retried', [
                'subject_type' => 'job',
                'subject_uuid' => $count === 1 ? $result['retried'][0]['id'] : null,
                'subject_name' => $count === 1 ? $result['retried'][0]['name'] : $count . ' failed jobs',
                'after'        => [
                    'count' => $count,
                    'all'   => $all,
                    'queue' => $queue,
                    'jobs'  => array_slice($result['retried'], 0, 50),
                ],
            ]);
        }

        return response()->json(array_merge($result, [
            'remaining' => $remaining,
            'audit_log' => $this->auditPayload($log),
        ]));
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $job = AdminQueues::findFailed($uuid);
        if (!$job || !AdminQueues::forget($uuid)) {
            return response()->error('Failed job not found.', 404);
        }

        $presented = AdminQueues::present($job);
        $log       = AdminAudit::record('job.deleted', [
            'subject_type' => 'job',
            'subject_uuid' => $presented['id'],
            'subject_name' => $presented['name'],
            'before'       => array_intersect_key($presented, array_flip(['connection', 'queue', 'name', 'exception_summary', 'failed_at'])),
        ]);

        return response()->json(['deleted' => true, 'audit_log' => $this->auditPayload($log)]);
    }

    public function flush(Request $request): JsonResponse
    {
        $count = AdminQueues::flushFailed();
        $log   = AdminAudit::record('job.flushed', [
            'subject_type' => 'job',
            'subject_name' => 'All failed jobs',
            'before'       => ['count' => $count],
            'after'        => ['count' => 0],
        ]);

        return response()->json(['deleted' => $count, 'audit_log' => $this->auditPayload($log)]);
    }

    protected function filter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected function auditPayload(?AdminAuditLog $log): ?array
    {
        return $log ? AdminAuditLog::toAuditArrays([$log])[0] : null;
    }
}
