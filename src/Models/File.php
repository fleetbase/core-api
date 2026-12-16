<?php

namespace Fleetbase\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Casts\PolymorphicType;
use Fleetbase\Support\Utils;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\SendsWebhooks;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mimey\MimeTypes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class File extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior {
        getApiPayloadFromRequest as protected getApiPayloadFromRequestIncludingStorage;
    }
    use HasMetaAttributes;
    use HasSlug;
    use LogsActivity;
    use SendsWebhooks;

    /**
     * Extensions an uploaded file is never stored under, because a web server may execute them.
     */
    public const EXECUTABLE_UPLOAD_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'shtml', 'htaccess', 'cgi',
    ];

    /**
     * Data formats whose extension is kept even when content detection reports a looser type.
     */
    public const DATA_UPLOAD_EXTENSIONS = [
        'csv', 'tsv', 'txt', 'json', 'xls', 'xlsx', 'doc', 'docx', 'ppt', 'pptx', 'pdf',
        'zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'p12', 'pfx', 'pem', 'crt', 'cer', 'der', 'p7b', 'p7c',
    ];

    /**
     * Attributes that locate or describe the stored object. Only the server sets them, when it
     * writes the object; a client that could change them could point its own record at any key
     * on any disk and download it (GHSA-h773-vhxh-5hhr).
     */
    public const SERVER_MANAGED_STORAGE_ATTRIBUTES = ['disk', 'path', 'bucket', 'etag', 'file_size'];

    /**
     * Top-level folders on a storage disk that hold server data, not uploads: the purge commands
     * write their dumps of request logs, webhook logs and activity under `backups/`. Clients
     * cannot upload into them, and no file record is served from them.
     */
    public const RESERVED_STORAGE_FOLDERS = ['backups'];

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'file';

    /**
     * The database connection to use.
     *
     * @var string
     */
    protected $connection = 'mysql';

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'files';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = ['public_id', 'company_uuid', 'uploader_uuid', 'subject_uuid', 'subject_type', 'disk', 'path', 'bucket', 'folder', 'meta', 'etag', 'original_filename', 'type', 'content_type', 'file_size', 'slug', 'caption'];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = ['url', 'hash_name'];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = [];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'meta'         => Json::class,
        'subject_type' => PolymorphicType::class,
    ];

    /**
     * Get the API payload from the request, without the attributes that locate the stored object.
     *
     * The generic `POST /int/v1/files` and `PUT /int/v1/files/{id}` routes fill the record from this
     * payload; the upload endpoints set the storage attributes themselves.
     */
    public function getApiPayloadFromRequest(Request $request): array
    {
        return Arr::except($this->getApiPayloadFromRequestIncludingStorage($request), static::SERVER_MANAGED_STORAGE_ATTRIBUTES);
    }

    /**
     * Whether a storage key falls under a folder reserved for server data (see RESERVED_STORAGE_FOLDERS).
     */
    public static function isReservedStoragePath(?string $path): bool
    {
        if (!is_string($path) || $path === '') {
            return false;
        }

        // Compare the first real segment, ignoring leading slashes, "./" segments and case.
        $segments = array_values(array_filter(preg_split('#[/\\\\]+#', $path), fn ($segment) => $segment !== '' && $segment !== '.'));
        $first    = strtolower($segments[0] ?? '');

        return in_array($first, static::RESERVED_STORAGE_FOLDERS, true);
    }

    /**
     * Whether this record points into a folder reserved for server data.
     */
    public function isInReservedStorageFolder(): bool
    {
        return static::isReservedStoragePath($this->path);
    }

    /**
     * Check a client-supplied upload folder and return it without surrounding slashes.
     *
     * The folder must be relative to the disk root, without "." or ".." segments, backslashes or
     * control characters, and outside the reserved server folders. An empty value means "uploads".
     *
     * @throws \InvalidArgumentException with a message that says what to change
     */
    public static function sanitizeUploadFolder(mixed $path, string $default = 'uploads'): string
    {
        if ($path === null || $path === '') {
            return $default;
        }

        if (!is_string($path)) {
            throw new \InvalidArgumentException('The upload "path" must be a folder name such as "uploads/documents".');
        }

        if (strlen($path) > 255) {
            throw new \InvalidArgumentException('The upload "path" must be at most 255 characters long.');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new \InvalidArgumentException('The upload "path" must not contain control characters.');
        }

        if (str_contains($path, '\\')) {
            throw new \InvalidArgumentException('The upload "path" must use forward slashes ("/") between folders, not backslashes.');
        }

        if (str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('The upload "path" must be relative, e.g. "uploads/documents", and must not start with "/".');
        }

        // Not empty after this: a value made only of slashes was refused as absolute above
        $path = rtrim($path, '/');

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('The upload "path" must not contain empty, "." or ".." folders.');
            }
        }

        if (static::isReservedStoragePath($path)) {
            throw new \InvalidArgumentException('The upload "path" cannot be inside "' . implode('", "', static::RESERVED_STORAGE_FOLDERS) . '"; that folder holds server data. Use a folder such as "uploads".');
        }

        return $path;
    }

    /**
     * Check a client-supplied upload folder for a base64 upload on `$disk`.
     *
     * Same rules as sanitizeUploadFolder(); on the `uploads` disk a leading "uploads/" is dropped,
     * as before, and the result is checked again against the reserved folders.
     *
     * @throws \InvalidArgumentException with a message that says what to change
     */
    public static function sanitizeUploadFolderForDisk(mixed $path, ?string $disk): string
    {
        $path = static::sanitizeUploadFolder($path);

        if (Str::startsWith($path, 'uploads') && $disk === 'uploads') {
            $path = str_replace('uploads/', '', $path);
        }

        if (static::isReservedStoragePath($path)) {
            throw new \InvalidArgumentException('The upload "path" cannot be inside "' . implode('", "', static::RESERVED_STORAGE_FOLDERS) . '"; that folder holds server data. Use a folder such as "uploads".');
        }

        return $path;
    }

    /**
     * Check a client-supplied file name and return it trimmed.
     *
     * The name must be a single file name (no folders), not start with a dot, contain no control
     * characters, and not end in an extension a web server may execute.
     *
     * @throws \InvalidArgumentException with a message that says what to change
     */
    public static function sanitizeUploadFileName(mixed $fileName): string
    {
        if (!is_string($fileName) || trim($fileName) === '') {
            throw new \InvalidArgumentException('Please provide a "file_name", e.g. "photo.jpg".');
        }

        $fileName = trim($fileName);

        if (strlen($fileName) > 255) {
            throw new \InvalidArgumentException('The "file_name" must be at most 255 characters long.');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $fileName)) {
            throw new \InvalidArgumentException('The "file_name" must not contain control characters.');
        }

        if (str_contains($fileName, '/') || str_contains($fileName, '\\')) {
            throw new \InvalidArgumentException('The "file_name" must be a file name such as "photo.jpg", without folders or slashes. Put the folder in "path".');
        }

        if (str_starts_with($fileName, '.')) {
            throw new \InvalidArgumentException('The "file_name" must not start with a dot.');
        }

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (in_array($extension, static::EXECUTABLE_UPLOAD_EXTENSIONS, true)) {
            throw new \InvalidArgumentException('The "file_name" must not end in ".' . $extension . '"; files with that extension are never stored.');
        }

        return $fileName;
    }

    /**
     * The storage key for a client-named upload that never replaces an existing object.
     *
     * When `$folder/$fileName` is taken, a random prefix is added to the name, so one upload
     * cannot overwrite another's object, whoever owns it.
     */
    public static function availableStorageKey(string $disk, string $folder, string $fileName): string
    {
        $key = ($folder === '' ? '' : $folder . '/') . $fileName;

        try {
            $taken = Storage::disk($disk)->exists($key);
        } catch (\Throwable $e) {
            // The write that follows reports an unusable disk with its own error.
            $taken = false;
        }

        if ($taken) {
            $key = ($folder === '' ? '' : $folder . '/') . Str::lower(Str::random(12)) . '-' . $fileName;
        }

        return $key;
    }

    /**
     * Get the options for generating the slug.
     */
    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('original_filename')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    /**
     * Get the activity log options for the model.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['subject_uuid', 'bucket', 'disk', 'path'])->logOnlyDirty();
    }

    /**
     * Get the disk name for the file.
     *
     * @return string the disk name
     */
    public function getDisk(): string
    {
        $disk = $this->disk;

        if (!$disk) {
            $disk = config('filesystems.default', env('FILESYSTEM_DRIVER'));
        }

        return $disk;
    }

    /**
     * Get the filesystem instance for the specified disk.
     *
     * @param string|null $disk The disk name. If null, the default disk will be used.
     *
     * @return \Illuminate\Contracts\Filesystem\Filesystem the filesystem instance
     */
    public function getFilesystem(?string $disk = null): \Illuminate\Contracts\Filesystem\Filesystem
    {
        $disk = $disk ? $disk : $this->getDisk();

        return Storage::disk($disk);
    }

    /**
     * Get the URL for the file.
     *
     * If the file is stored on S3, Google Cloud Storage or Azure Blob, a temporary signed URL will be generated.
     * If the file is stored locally, the asset URL will be returned.
     *
     * @return string the URL for the file
     */
    public function getUrlAttribute()
    {
        // Server data (purge backups) is never handed out, whatever a record says.
        if ($this->isInReservedStorageFolder()) {
            return null;
        }

        $disk = $this->getDisk();
        /** @var Storage $filesystem */
        $filesystem = $this->getFilesystem();

        if (in_array($disk, ['s3', 'gcs', 'azure'], true)) {
            return static::cachedTemporaryUrl($filesystem, $this->path, "file_url_{$this->uuid}");
        }

        $url = $filesystem->url($this->path);

        if ($disk === 'local') {
            return asset($url, !app()->environment(['development', 'local']));
        }

        return $url;
    }

    /**
     * Generate a signed URL for an object, cached for slightly less than its lifetime.
     */
    protected static function cachedTemporaryUrl($filesystem, string $path, string $cacheKey): string
    {
        // Cache for half the signature's lifetime, so every URL handed out has at least an hour left.
        // Callers (browser tabs, short-lived caches) hold the string after we return it.
        $bufferTime    = 60; // Buffer time in minutes
        $urlExpiration = 120; // URL expiration time in minutes (2 hours)

        // Check if the URL is already cached
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        // Generate a new temporary URL
        $url = $filesystem->temporaryUrl($path, now()->addMinutes($urlExpiration));

        // Cache the URL with a reduced expiration time for buffer
        Cache::put($cacheKey, $url, now()->addMinutes($urlExpiration - $bufferTime));

        return $url;
    }

    /**
     * Re-sign an absolute URL that was stored as a string and points into the configured S3 bucket.
     *
     * Some columns (e.g. legacy `avatar_url` values, cart item image URLs) hold a URL rather than a
     * File reference. Plain bucket URLs only work while the bucket is publicly readable, and stored
     * signed URLs stop working once their signature expires, so both are turned back into an object
     * key and signed afresh. Anything else (other hosts, flb-assets, relative paths, UUIDs) is
     * returned unchanged.
     */
    public static function signStoredUrl(?string $url): ?string
    {
        $key = static::s3KeyFromUrl($url);
        if ($key === null) {
            return $url;
        }

        return static::cachedTemporaryUrl(Storage::disk('s3'), $key, 'file_url_key_' . sha1($key));
    }

    /**
     * Extract the object key from a URL that points into the configured S3 bucket, or null.
     *
     * Recognises virtual-hosted (`bucket.s3.region.amazonaws.com/key`, `bucket.s3-region...`),
     * path-style (`s3.region.amazonaws.com/bucket/key`) and the disk's configured `url` (AWS_URL).
     */
    public static function s3KeyFromUrl(?string $url): ?string
    {
        if (!is_string($url) || !preg_match('#^https?://#i', $url)) {
            return null;
        }

        $bucket = config('filesystems.disks.s3.bucket');
        if (!is_string($bucket) || $bucket === '') {
            return null;
        }

        $key        = null;
        $withoutQs  = preg_split('/[?#]/', $url, 2)[0];
        $configured = config('filesystems.disks.s3.url');

        if (is_string($configured) && $configured !== '' && Str::startsWith($withoutQs, rtrim($configured, '/') . '/')) {
            $key = Str::after($withoutQs, rtrim($configured, '/') . '/');
        } else {
            $host   = strtolower((string) parse_url($withoutQs, PHP_URL_HOST));
            $path   = ltrim((string) parse_url($withoutQs, PHP_URL_PATH), '/');
            $quoted = preg_quote(strtolower($bucket), '#');

            if (preg_match('#^' . $quoted . '\.s3([.-][a-z0-9-]+)?\.amazonaws\.com$#', $host)) {
                $key = $path;
            } elseif (preg_match('#^s3([.-][a-z0-9-]+)?\.amazonaws\.com$#', $host) && Str::startsWith($path, $bucket . '/')) {
                $key = Str::after($path, $bucket . '/');
            }
        }

        if ($key === null || $key === '') {
            return null;
        }

        return rawurldecode($key);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function uploader()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Sets the uploader for the file using a User object.
     *
     * @param User $uploader the user object that represents the uploader
     *
     * @return File returns this instance to allow for method chaining
     */
    public function setUploader(User $uploader): File
    {
        $this->uploader_uuid = $uploader->uuid;

        return $this;
    }

    /**
     * Retrieves the MIME type associated with the file.
     *
     * @param string|null $extension Optional file extension to determine the MIME type. If null, it will use the default extension.
     *
     * @return string|null the MIME type corresponding to the given extension, or null if not found
     */
    public function getMimeType($extension = null): ?string
    {
        return static::getFileMimeType($extension);
    }

    /**
     * Extracts the file extension from the original filename, considering known multi-part extensions.
     *
     * @return string|null The file extension, including multi-part extensions (e.g., 'tar.gz'), or null if none found.
     */
    public function getExtensionFromFilename(): ?string
    {
        return static::parseExtensionFromFilename($this->original_filename);
    }

    /**
     * Parses the file extension from the given filename, accounting for known multi-part extensions.
     *
     * @param string $filename the filename from which to extract the extension
     *
     * @return string|null the file extension, including multi-part extensions if applicable
     */
    public static function parseExtensionFromFilename(string $filename): ?string
    {
        $knownExtensions = ['tar.gz', 'tar.bz2', 'tar.xz', 'tar.Z'];

        foreach ($knownExtensions as $ext) {
            if (substr($filename, -strlen($ext)) === $ext) {
                return $ext;
            }
        }

        // If no known multi-part extension is found, return the last extension
        return pathinfo($filename, PATHINFO_EXTENSION);
    }

    /**
     * Retrieves the file extension associated with the file, derived from the content type or original filename.
     *
     * @return string|null the file extension, or null if it cannot be determined
     */
    public function getExtension(): ?string
    {
        $mimeType = $this->content_type;
        if (!$mimeType) {
            $extensionFromFileName = $this->getExtensionFromFilename();
            $mimeType              = static::getMimeTypeFromExtension($extensionFromFileName);
        }

        return $mimeType ? static::getExtensionFromMimeType($this->content_type) : $this->getExtensionFromFilename();
    }

    /**
     * Determines the file extension based on a given MIME type.
     *
     * @param string $mimeType the MIME type for which to find the corresponding file extension
     *
     * @return string|null the file extension associated with the given MIME type
     */
    public static function getExtensionFromMimeType($mimeType): ?string
    {
        $mimes     = new MimeTypes();
        $extension = $mimes->getExtension($mimeType);

        if (!$extension) {
            $extensionSegments = explode('/', $mimeType);
            if (count($extensionSegments) > 1) {
                $extension = $extensionSegments[1];
            }
        }

        return $extension;
    }

    /**
     * Retrieves the MIME type associated with a specific file extension.
     *
     * @param string $extension the file extension for which to find the MIME type
     *
     * @return string|null the MIME type corresponding to the given file extension, or null if not found
     */
    public static function getMimeTypeFromExtension($extension): ?string
    {
        $mimes = new MimeTypes();

        return $mimes->getMimeType($extension);
    }

    /**
     * Retrieves the MIME type for a given file extension.
     *
     * @param string $extension the file extension to look up
     *
     * @return string|null the MIME type for the given extension
     */
    public static function getFileMimeType($extension): ?string
    {
        return static::getMimeTypeFromExtension($extension);
    }

    /**
     * Retrieves the MIME type from an uploaded file, attempting to determine it from the file's extension if necessary.
     *
     * @param UploadedFile $file the uploaded file from which to extract the MIME type
     *
     * @return string|null the MIME type of the uploaded file, or null if it cannot be determined
     */
    public static function getUploadedFileMimeType(UploadedFile $file): ?string
    {
        $filename        = $file->getClientOriginalName();
        $extension       = $file->getClientOriginalExtension();
        $parsedExtension = static::parseExtensionFromFilename($filename);
        $mimeType        = $file->getMimeType();
        if (!$mimeType) {
            if ($parsedExtension) {
                $mimeType = static::getFileMimeType($parsedExtension);
            }

            if (!$mimeType && $extension) {
                $mimeType = static::getFileMimeType($extension);
            }
        }

        return $mimeType;
    }

    /**
     * Creates a new file instance from an uploaded file.
     *
     * @param UploadedFile $file   the uploaded file object
     * @param string       $path   the path where the file is to be stored
     * @param string|null  $type   optional type of the file
     * @param int|null     $size   optional size of the file, defaults to the size from the file object
     * @param string|null  $disk   optional disk where the file is to be stored, defaults to the default filesystem disk
     * @param string|null  $bucket optional bucket on the disk, defaults to the default configuration
     *
     * @return File|null a new file instance or null on failure
     */
    public static function createFromUpload(UploadedFile $file, $path, $type = null, $size = null, $disk = null, $bucket = null): ?File
    {
        $disk   = is_null($disk) ? config('filesystems.default') : $disk;
        $bucket = is_null($bucket) ? config('filesystems.disks.' . $disk . '.bucket', config('filesystems.disks.s3.bucket')) : $bucket;
        $size   = is_null($size) ? $file->getSize() : $size;

        $data = [
            'company_uuid'      => session('company'),
            'uploader_uuid'     => session('user'),
            'original_filename' => $file->getClientOriginalName(),
            'content_type'      => static::getUploadedFileMimeType($file),
            'disk'              => $disk,
            'path'              => $path,
            'bucket'            => $bucket,
            'type'              => $type,
            'file_size'         => $size,
        ];

        return static::create($data);
    }

    public static function createFromBase64(string $base64, ?string $fileName = null, string $path = 'uploads', ?string $type = 'image', ?string $contentType = 'image/png', ?int $size = null, ?string $disk = null, ?string $bucket = null): bool|File
    {
        if (preg_match('/^data:(?<content_type>[^;]+);base64,(?<data>.+)$/', $base64, $matches)) {
            $contentType = $contentType ?? $matches['content_type'];
            $base64      = $matches['data'];
        }

        $disk     = is_null($disk) ? config('filesystems.default') : $disk;
        $bucket   = is_null($bucket) ? config('filesystems.disks.' . $disk . '.bucket', config('filesystems.disks.s3.bucket')) : $bucket;
        $size     = is_null($size) ? Utils::getBase64ImageSize($base64) : $size;
        $fileName = is_null($fileName) ? static::randomFileName() : $fileName;

        // Correct $path for uploads
        if (Str::startsWith($path, 'uploads') && $disk === 'uploads') {
            $path = str_replace('uploads/', '', $path);
        }

        // Set the full file path
        $fullPath = $path . '/' . $fileName;
        $uploaded = Storage::disk($disk)->put($fullPath, base64_decode($base64));
        if (!$uploaded) {
            return false;
        }

        // Prepare file data
        $data = [
            'company_uuid'      => session('company'),
            'uploader_uuid'     => session('user'),
            'disk'              => $disk,
            'original_filename' => basename($fullPath),
            'extension'         => 'png',
            'content_type'      => $contentType,
            'path'              => $fullPath,
            'bucket'            => $bucket,
            'type'              => $type,
            'file_size'         => $size,
        ];

        return static::create($data);
    }

    /**
     * Retrieves the hash name of the file based on its path.
     *
     * @return string the basename of the file path
     */
    public function getHashNameAttribute()
    {
        return basename($this->path);
    }

    /**
     * Sets the subject and type of the file.
     *
     * @param mixed       $model the model associated with the file
     * @param string|null $type  optional type of the file
     *
     * @return File returns this instance to allow for method chaining
     */
    public function setSubject($model, $type = null): File
    {
        $this->subject_uuid = data_get($model, 'uuid');
        $this->subject_type = Utils::getMutationType($model);

        if (is_string($type)) {
            $this->type = $type;
        }

        $this->save();

        return $this;
    }

    /**
     * Sets the key for the file by setting the subject.
     *
     * @param mixed       $model the model to associate with the file
     * @param string|null $type  optional type for the file
     *
     * @return File returns this instance to allow for method chaining
     */
    public function setKey($model, $type = null): File
    {
        return $this->setSubject($model, $type);
    }

    /**
     * Sets the subject's UUID and type from an HTTP request. This method supports updates from different
     * types of subject inputs, either 'subject_uuid' or 'subject_id' along with 'subject_type'.
     * Updates are based on the presence of specific request parameters.
     *
     * @param Request $request the HTTP request object containing the subject data
     *
     * @return File returns this instance to allow for method chaining after updating the subject's UUID and type
     */
    public function setSubjectFromRequest($request): File
    {
        $type = $request->input('subject_type');
        if ($request->has(['subject_uuid', 'subject_type'])) {
            $id = $request->input('subject_uuid');
            $this->update(
                [
                    'subject_uuid' => $id,
                    'subject_type' => Utils::getMutationType($type),
                ]
            );
        }

        if ($request->has(['subject_id', 'subject_type'])) {
            $id = $request->input('subject_id');
            $this->update(
                [
                    'subject_uuid' => Utils::getUuid($type, [
                        'public_id'    => $id,
                        'company_uuid' => session('company'),
                    ]),
                    'subject_type' => Utils::getMutationType($type),
                ]
            );
        }

        if ($request->has(['subject_type']) && $request->missing(['subject_uuid', 'subject_id'])) {
            $this->update(
                [
                    'subject_type' => Utils::getMutationType($type),
                ]
            );
        }

        return $this;
    }

    /**
     * Sets the type of the file.
     *
     * @param string|null $type the type of the file
     *
     * @return File returns this instance to allow for method chaining
     */
    public function setType($type = null): File
    {
        $this->type = $type;
        $this->save();

        return $this;
    }

    /**
     * Generates a random file name with a specified extension.
     *
     * @param string|null $extension the desired file extension; defaults to 'png'
     *
     * @return string the generated random file name with the specified extension
     */
    public static function randomFileName(?string $extension = 'png')
    {
        $extension = Str::startsWith($extension, '.') ? $extension : '.' . $extension;

        return uniqid() . strtolower($extension);
    }

    /**
     * Generates a random file name based on a request, with an optional specified extension.
     *
     * @param Request     $request   the request containing the file
     * @param string|null $extension the desired file extension; defaults to 'png'
     *
     * @return string the generated random file name
     */
    public static function randomFileNameFromRequest($request, string $filename = 'file', ?string $extension = null)
    {
        /** @var Request|\Fleetbase\Http\Requests\Internal\UploadFileRequest $request */
        /** @var \Illuminate\Http\File|Symfony\Component\HttpFoundation\File\File|\Symfony\Component\HttpFoundation\File\UploadedFile $file */
        if ($request->hasFile($filename)) {
            $file      = $request->file($filename);
            $extension = $extension ?? static::storageExtensionForUpload($file);
            $extension = Str::startsWith($extension, '.') ? $extension : '.' . $extension;
            $sqids     = new \Sqids\Sqids();

            return $sqids->encode([strlen($file->hashName()), time()]) . $extension;
        }

        return static::randomFileName($extension);
    }

    /**
     * The extension to store an uploaded file under.
     *
     * The client's extension is kept when it matches the type detected from the file's
     * contents, or when it is a plain data format that detection often reports loosely
     * (a CSV as text/plain, an XLSX as application/zip). Otherwise the extension is taken
     * from the detected type, falling back to "bin". Extensions a web server may execute
     * are never used.
     */
    public static function storageExtensionForUpload(UploadedFile $file): string
    {
        $clientExtension = strtolower($file->getClientOriginalExtension());
        $detectedType    = $file->getMimeType();
        $typeExtensions  = $detectedType ? \Symfony\Component\Mime\MimeTypes::getDefault()->getExtensions($detectedType) : [];

        if ($clientExtension !== '' && (in_array($clientExtension, $typeExtensions, true) || in_array($clientExtension, static::DATA_UPLOAD_EXTENSIONS, true))) {
            $extension = $clientExtension;
        } else {
            $extension = strtolower($file->guessExtension() ?? 'bin');
        }

        return in_array($extension, static::EXECUTABLE_UPLOAD_EXTENSIONS, true) ? 'bin' : $extension;
    }

    /**
     * Retrieves a collection of files based on UUIDs provided via a request.
     *
     * This method extracts an array of UUIDs from the request and retrieves
     * corresponding file models. It is static, allowing it to be called on the class itself
     * without needing an instance of the class.
     *
     * @param Request $request the HTTP request containing the 'files' array with UUIDs
     * @param string  $param   the Param which should hold the array of files
     *
     * @return Collection a collection of File models that match the provided UUIDs
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException if no model is found
     */
    public static function fromRequest(Request $request, string $param = 'files'): Collection
    {
        $ids = $request->inputArray($param);

        return static::whereIn('uuid', $ids)->get();
    }

    /**
     * Retrieves the contents of the file from the specified disk and path.
     *
     * This method utilizes the Laravel Storage facade to access the filesystem configured
     * for the model's specified disk and retrieves the file located at the model's path.
     * Error handling is included to manage cases where the disk or path might not be set,
     * or if the file does not exist on the disk.
     *
     * @return string|null the file contents as a string if found, or null if the file does not exist
     *
     * @throws \InvalidArgumentException                              if the disk or path property is not set
     * @throws \Illuminate\Contracts\Filesystem\FileNotFoundException if the file does not exist
     */
    public function getContents(): ?string
    {
        if (!isset($this->disk) || !isset($this->path)) {
            throw new \InvalidArgumentException('Disk or path is not specified.');
        }

        return Storage::disk($this->disk)->get($this->path);
    }
}
