<?php

namespace Fleetbase\Services\DatabaseBackup;

use Fleetbase\Models\DatabaseBackup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Checks that a backup run's stored file can be restored, without restoring it.
 *
 * Downloads the file, then: its size matches what the run recorded; its SHA-256 matches the
 * checksum recorded when it was written (runs from before checksums were recorded are
 * reported without one); it decompresses to the end of the gzip stream (a truncated or
 * corrupt archive fails); it starts like a MySQL dump, has at least one table and ends with
 * mysqldump's completion marker.
 *
 * The outcome is kept on the run (`verified_at`, `verification`).
 */
class DatabaseBackupVerifier
{
    public const CHUNK_BYTES = 1048576;

    public function __construct(protected DatabaseBackupService $backups)
    {
    }

    /**
     * @param bool $keepFile keep the downloaded file and return its path (the restore imports it); the caller deletes it
     *
     * @return array{verification: array, file: ?string}
     */
    public function verify(DatabaseBackup $run, bool $keepFile = false): array
    {
        $issues = [];
        $file   = null;
        $result = [
            'ok'          => false,
            'size'        => null,
            'checksum'    => null,
            'tables'      => 0,
            'created_at'  => ($run->completed_at ?? $run->started_at)?->toIso8601String(),
            'app_version' => $run->app_version,
            'issues'      => [],
            'checked_at'  => Carbon::now()->toIso8601String(),
        ];

        try {
            if ($run->status !== DatabaseBackup::STATUS_COMPLETED || !$run->path) {
                throw new DatabaseBackupException('This run did not complete, so it has no file to restore.');
            }

            if ($run->pruned_at) {
                throw new DatabaseBackupException('Retention removed this backup\'s file on ' . $run->pruned_at->toDateString() . '.');
            }

            $file = $this->download($run, $result);

            if ($run->size_bytes !== null && $result['size'] !== (int) $run->size_bytes) {
                $issues[] = sprintf('The stored file is %d bytes but the run recorded %d.', $result['size'], $run->size_bytes);
            }

            if ($run->checksum && !hash_equals((string) $run->checksum, (string) $result['checksum'])) {
                $issues[] = 'The file\'s checksum does not match the one recorded when it was written, so it has changed since.';
            }

            $issues = array_merge($issues, $this->inspect($file, $result));
        } catch (\Throwable $e) {
            $issues[] = $e instanceof DatabaseBackupException ? $e->getMessage() : 'The file could not be read: ' . Str::limit($e->getMessage(), 300);
        }

        $result['issues'] = array_values($issues);
        $result['ok']     = $issues === [];

        $this->remember($run, $result);

        if (!$keepFile || !$result['ok']) {
            if ($file && is_file($file)) {
                @unlink($file);
            }
            $file = null;
        }

        return ['verification' => $result, 'file' => $file];
    }

    /**
     * Copy the stored file to a local temporary file, hashing it on the way.
     */
    protected function download(DatabaseBackup $run, array &$result): string
    {
        $disk = $this->backups->diskForRun($run);

        if (!$disk->exists($run->path)) {
            throw new DatabaseBackupException("The file is missing from the \"{$run->disk}\" disk.");
        }

        $directory = rtrim((string) config('database-backups.tmp_dir', sys_get_temp_dir()), '/');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new DatabaseBackupException("Cannot create the backup directory {$directory}.");
        }

        $file   = $directory . '/verify-' . $run->uuid . '-' . Str::random(8) . '.sql.gz';
        $in     = $disk->readStream($run->path);
        $out    = @fopen($file, 'wb');
        $hash   = hash_init('sha256');
        $size   = 0;

        if (!is_resource($in) || $out === false) {
            throw new DatabaseBackupException('The file could not be opened for reading.');
        }

        try {
            while (!feof($in)) {
                $chunk = fread($in, static::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new DatabaseBackupException('Reading the file stopped part way.');
                }
                if ($chunk === '') {
                    continue;
                }
                hash_update($hash, $chunk);
                fwrite($out, $chunk);
                $size += strlen($chunk);
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($file);

            throw $e;
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }

        fclose($out);

        $result['size']     = $size;
        $result['checksum'] = hash_final($hash);

        return $file;
    }

    /**
     * Decompress the whole file, counting tables and checking how the dump starts and ends.
     *
     * @return array<int, string> issues
     */
    protected function inspect(string $file, array &$result): array
    {
        $issues  = [];
        $handle  = fopen($file, 'rb');
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        $head    = '';
        $tail    = '';
        $carry   = '';
        $tables  = 0;
        $corrupt = false;

        while (!feof($handle)) {
            $chunk = fread($handle, static::CHUNK_BYTES);
            if ($chunk === false || $chunk === '') {
                continue;
            }

            set_error_handler(fn () => true);
            try {
                $data = inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);
            } finally {
                restore_error_handler();
            }
            if ($data === false) {
                $corrupt = true;
                break;
            }

            if (strlen($head) < 256) {
                $head .= substr($data, 0, 256 - strlen($head));
            }
            $tail = substr($tail . $data, -512);

            $lines = explode("\n", $carry . $data);
            $carry = array_pop($lines);
            foreach ($lines as $line) {
                if (str_starts_with($line, 'CREATE TABLE ')) {
                    $tables++;
                }
            }
            // Only a line's start matters, and INSERT lines can run to megabytes.
            if (strlen($carry) > 64) {
                $carry = substr($carry, 0, 64);
            }

            if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                break;
            }
        }

        fclose($handle);

        if (str_starts_with($carry, 'CREATE TABLE ')) {
            $tables++;
        }

        $result['tables'] = $tables;

        if ($corrupt) {
            return ['The file is not a readable gzip archive.'];
        }

        if (inflate_get_status($inflate) !== ZLIB_STREAM_END) {
            $issues[] = 'The archive ends early, so the file is truncated.';
        }

        if (!preg_match('/^-- (MySQL|MariaDB) dump/', ltrim($head))) {
            $issues[] = 'The file does not start like a MySQL dump.';
        }

        if ($tables === 0) {
            $issues[] = 'The dump contains no tables.';
        }

        if (!str_contains($tail, DatabaseBackupService::COMPLETION_MARKER)) {
            $issues[] = 'The dump does not end with mysqldump\'s completion marker, so it is incomplete.';
        }

        return $issues;
    }

    protected function remember(DatabaseBackup $run, array $result): void
    {
        try {
            $run->forceFill(['verified_at' => Carbon::now(), 'verification' => $result])->save();
        } catch (\Throwable $e) {
            Log::warning('Could not record a database backup verification', ['run' => $run->uuid, 'error' => $e->getMessage()]);
        }
    }
}
