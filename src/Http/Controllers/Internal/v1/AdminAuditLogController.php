<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\AdminAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The system admin audit log.
 *
 * GET int/v1/admin/audit-logs?group=&action=&admin=&company=&subject=&query=&from=&to=&page=&limit=
 * GET int/v1/admin/audit-logs/export?<same filters>  (CSV)
 * GET int/v1/admin/audit-logs/{id}
 */
class AdminAuditLogController extends Controller
{
    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    public const EXPORT_MAX_ROWS = 50000;

    public function index(Request $request): JsonResponse
    {
        $limit = min(static::MAX_LIMIT, max(1, (int) $request->input('limit', static::DEFAULT_LIMIT)));
        $page  = max(1, (int) $request->input('page', 1));
        $query = $this->filtered($request);

        $total = (clone $query)->count();
        $logs  = $query->latestFirst()->forPage($page, $limit)->get();

        return response()->json([
            'audit_logs' => AdminAuditLog::toAuditArrays($logs),
            'meta'       => [
                'total'        => $total,
                'current_page' => $page,
                'last_page'    => max(1, (int) ceil($total / $limit)),
                'per_page'     => $limit,
            ],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $log = AdminAuditLog::findByIdentifier($id);
        if (!$log) {
            return response()->error('Audit log entry not found.', 404);
        }

        return response()->json(['audit_log' => AdminAuditLog::toAuditArrays([$log])[0]]);
    }

    public function export(Request $request): StreamedResponse
    {
        $query    = $this->filtered($request)->latestFirst()->limit(static::EXPORT_MAX_ROWS);
        $filename = 'admin-audit-log-' . Carbon::now()->format('Ymd-His') . '.csv';

        return new StreamedResponse(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'created_at', 'admin', 'admin_email', 'action', 'group', 'subject_type', 'subject_name', 'subject_uuid', 'organization', 'reason', 'note', 'confirmed', 'ip', 'before', 'after'], escape: '\\');

            $query->get()->chunk(500)->each(function ($chunk) use ($out) {
                foreach (AdminAuditLog::toAuditArrays($chunk) as $row) {
                    fputcsv($out, [
                        $row['id'],
                        $row['created_at'],
                        $row['admin']['name'] ?? $row['admin_name'],
                        $row['admin']['email'] ?? null,
                        $row['action'],
                        $row['group'],
                        $row['subject_type'],
                        $row['subject_name'],
                        $row['subject_uuid'],
                        $row['company_name'],
                        $row['reason'],
                        $row['note'],
                        !empty(((array) $row['meta'])['confirmed']) ? 'yes' : 'no',
                        ((array) $row['meta'])['ip'] ?? null,
                        $row['before'] === null ? null : json_encode($row['before']),
                        $row['after'] === null ? null : json_encode($row['after']),
                    ], escape: '\\');
                }
            });

            fclose($out);
        }, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * The entries matching the request's filters.
     */
    protected function filtered(Request $request): Builder
    {
        $query = AdminAuditLog::query();

        if ($groups = $this->listInput($request, 'group')) {
            $query->whereIn('group', $groups);
        }

        if ($actions = $this->listInput($request, 'action')) {
            $query->where(function (Builder $query) use ($actions) {
                foreach ($actions as $action) {
                    if (Str::endsWith($action, ['.*', '*'])) {
                        $query->orWhere('action', 'like', $this->escapeLike(rtrim($action, '*')) . '%');
                    } else {
                        $query->orWhere('action', $action);
                    }
                }
            });
        }

        if ($admin = $this->stringInput($request, 'admin')) {
            $query->whereIn('admin_uuid', $this->resolveUuids('users', $admin));
        }

        if ($company = $this->stringInput($request, 'company')) {
            $query->whereIn('company_uuid', $this->resolveUuids('companies', $company));
        }

        if ($subject = $this->stringInput($request, 'subject')) {
            $query->where(function (Builder $query) use ($subject) {
                $query->where('subject_uuid', $subject)->orWhere('subject_type', $subject);
            });
        }

        if ($search = $this->stringInput($request, 'query')) {
            $like = '%' . $this->escapeLike($search) . '%';
            $query->where(function (Builder $query) use ($like) {
                foreach (['action', 'admin_name', 'subject_name', 'reason', 'note', 'public_id'] as $column) {
                    $query->orWhere($column, 'like', $like);
                }
            });
        }

        if ($from = $this->dateInput($request, 'from')) {
            $query->where('created_at', '>=', $from);
        }

        if ($to = $this->dateInput($request, 'to', true)) {
            $query->where('created_at', '<=', $to);
        }

        return $query;
    }

    /**
     * The uuids an id can mean: itself, and the uuid of the row whose public id it is.
     *
     * @return array<int, string>
     */
    protected function resolveUuids(string $table, string $id): array
    {
        $uuids = [$id];

        try {
            $uuid = (new AdminAuditLog())->getConnection()->table($table)->where('public_id', $id)->value('uuid');
            if ($uuid) {
                $uuids[] = $uuid;
            }
        } catch (\Throwable $e) {
            // table without public ids
        }

        return $uuids;
    }

    /**
     * @return array<int, string>
     */
    protected function listInput(Request $request, string $key): array
    {
        $value = $request->input($key);
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', $items), fn ($item) => $item !== ''));
    }

    protected function stringInput(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    protected function dateInput(Request $request, string $key, bool $endOfDay = false): ?Carbon
    {
        $value = $this->stringInput($request, $key);
        if ($value === null) {
            return null;
        }

        try {
            $date = Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }

        // A bare date covers the whole day.
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $date = $date->endOfDay();
        }

        return $date;
    }

    protected function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
