<?php

namespace Fleetbase\Http\Controllers\Api\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\DownloadFileRequest;
use Fleetbase\Http\Requests\Internal\UploadBase64FileRequest;
use Fleetbase\Http\Requests\Internal\UploadFileRequest;
use Fleetbase\Http\Resources\DeletedResource;
use Fleetbase\Http\Resources\File as FileResource;
use Fleetbase\Models\File;
use Fleetbase\Support\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class FileController extends Controller
{
    /**
     * Creates a new Fleetbase File resource.
     *
     * @param \Fleetbase\Http\Requests\UploadFileRequest $request
     *
     * @return FileResource
     */
    public function create(UploadFileRequest $request)
    {
        $disk        = $request->input('disk', config('filesystems.default'));
        $bucket      = $request->input('bucket', config('filesystems.disks.' . $disk . '.bucket', config('filesystems.disks.s3.bucket')));
        $type        = $request->input('type');
        $size        = $request->input('file_size', $request->file->getSize());

        try {
            $path = File::sanitizeUploadFolder($request->input('path'));
        } catch (\InvalidArgumentException $e) {
            return response()->apiError($e->getMessage(), 422);
        }

        // Generate a filename
        $fileName = File::randomFileNameFromRequest($request);

        // Upload the file to storage disk
        try {
            $path = $request->file->storeAs(
                $path,
                $fileName,
                [
                    'disk' => $disk,
                ]
            );
        } catch (\Throwable $e) {
            return response()->apiError($e->getMessage());
        }

        // If file upload failed
        if ($path === false) {
            return response()->apiError('File upload failed.');
        }

        // Create a file record
        try {
            $file = File::createFromUpload($request->file, $path, $type, $size, $disk, $bucket);
        } catch (\Throwable $e) {
            return response()->apiError($e->getMessage());
        }

        // Set the subject ID specified
        $file->setSubjectFromRequest($request);

        // Response the File resource
        return new FileResource($file);
    }

    /**
     * Create a file using base64 data.
     *
     * @param \Fleetbase\Http\Requests\UploadBase64FileRequest $request
     *
     * @return FileResource
     */
    public function createFromBase64(UploadBase64FileRequest $request)
    {
        $disk        = $request->input('disk', config('filesystems.default'));
        $bucket      = $request->input('bucket', config('filesystems.disks.' . $disk . '.bucket', config('filesystems.disks.s3.bucket')));
        $data        = $request->input('data');
        $fileType    = $request->input('file_type', 'image');
        $contentType = $request->input('content_type', 'image/png');

        if (!$data) {
            return response()->apiError('Oops! Looks like nodata was provided for upload.', 400);
        }

        // The client names the folder and the file; neither may leave the upload area.
        try {
            $path     = File::sanitizeUploadFolderForDisk($request->input('path'), $disk);
            $fileName = File::sanitizeUploadFileName($request->input('file_name'));
        } catch (\InvalidArgumentException $e) {
            return response()->apiError($e->getMessage(), 422);
        }

        // Set the full file path, under a new key if the name is taken, so no existing object is replaced
        $fullPath = File::availableStorageKey($disk, $path, $fileName);
        $uploaded = false;

        // Upload file to path
        try {
            $uploaded = Storage::disk($disk)->put($fullPath, base64_decode($data));
        } catch (\Throwable $e) {
            return response()->apiError($e->getMessage());
        }

        // If file upload failed
        if ($uploaded === false) {
            return response()->apiError('File upload failed.');
        }

        // Create file record for upload
        try {
            $file = File::create([
                'company_uuid'      => session('company'),
                'uploader_uuid'     => session('user'),
                'disk'              => $disk,
                'original_filename' => $fileName,
                'extension'         => 'png',
                'content_type'      => $contentType,
                'path'              => $fullPath,
                'bucket'            => $bucket,
                'type'              => $fileType,
                'size'              => Utils::getBase64ImageSize($data),
            ]);
        } catch (\Throwable $e) {
            return response()->error($e->getMessage());
        }

        // Set the subject ID specified
        $file->setSubjectFromRequest($request);

        // Response the File resource
        return new FileResource($file);
    }

    /**
     * Handle file download.
     *
     * @return \Illuminate\Http\Response
     */
    public function download(?string $id, DownloadFileRequest $request)
    {
        // Find for the file
        try {
            $file = File::findRecordOrFail($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(
                [
                    'error' => 'File resource not found.',
                ],
                404
            );
        }

        // Purge backups and other server data are never served, whatever a record points to.
        if ($file->isInReservedStorageFolder()) {
            return response()->apiError('This file is stored in a folder reserved for server data and cannot be downloaded.', 403);
        }

        // The object is read from the disk the server stored it on; a `disk` in the request is ignored.
        /** @var \Illuminate\Filesystem\FilesystemAdapter $filesystem */
        $filesystem = $file->getFilesystem();

        return $filesystem->download($file->path, $file->original_filename);
    }

    /**
     * Updates a Fleetbase File resource.
     *
     * @param string $id
     *
     * @return FileResource
     */
    public function update($id, Request $request)
    {
        // Find for the file
        try {
            $file = File::findRecordOrFail($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(
                [
                    'error' => 'File resource not found.',
                ],
                404
            );
        }

        // Get request input
        $input = $request->only(['caption', 'meta']);
        if ($input) {
            $file->update($input);
        }

        // If attempting to rename file
        $filename = $request->input('filename');
        if ($filename) {
            $file->update(['original_filename' => $filename]);
        }

        // Response the File resource
        return new FileResource($file);
    }

    /**
     * Query for Fleetbase Contact resources.
     *
     * @return \Fleetbase\Http\Resources\ContactCollection
     */
    public function query(Request $request)
    {
        $results = File::queryWithRequest($request);

        return FileResource::collection($results);
    }

    /**
     * Finds a single Fleetbase File resources.
     *
     * @return FileResource
     */
    public function find($id)
    {
        // Find for the File
        try {
            $file = File::findRecordOrFail($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(
                [
                    'error' => 'File resource not found.',
                ],
                404
            );
        }

        // Response the File resource
        return new FileResource($file);
    }

    /**
     * Deletes a Fleetbase File resources.
     *
     * @return FileResource
     */
    public function delete($id)
    {
        // Finde for the File
        try {
            $file = File::findRecordOrFail($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(
                [
                    'error' => 'File resource not found.',
                ],
                404
            );
        }

        // Delete the File
        $file->delete();

        // Response the File deleted resource
        return new DeletedResource($file);
    }
}
