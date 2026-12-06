<?php

namespace App\Http\Controllers\Admin\Education;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Education\StoreVideoRequest;
use App\Http\Requests\Admin\Education\UpdateVideoPublicationRequest;
use App\Http\Requests\Admin\Education\UpdateVideoRequest;
use App\Jobs\ProcessVideo;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Lesson;
use App\Models\LessonVideo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class VideoController extends Controller
{
    public function index(
        Course $course,
        CourseModule $module,
        Lesson $lesson
    ): View {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.view');
        $this->requireLessonOwnership($course, $module, $lesson);

        $videos = $lesson
            ->videos()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $stats = [
            'total' => $videos->count(),
            'draft' => $videos->where('status', LessonVideo::STATUS_DRAFT)->count(),
            'published' => $videos->where('status', LessonVideo::STATUS_PUBLISHED)->count(),
            'archived' => $videos->where('status', LessonVideo::STATUS_ARCHIVED)->count(),
            'pending' => $videos->where('processing_status', LessonVideo::PROCESSING_PENDING)->count(),
            'processing' => $videos->where('processing_status', LessonVideo::PROCESSING_PROCESSING)->count(),
            'ready' => $videos->where('processing_status', LessonVideo::PROCESSING_READY)->count(),
            'failed' => $videos->where('processing_status', LessonVideo::PROCESSING_FAILED)->count(),
            'downloadable' => $videos->where('is_downloadable', true)->count(),
        ];

        $permissions = $this->educationPermissions($admin);

        return view(
            'admin.education.videos.index',
            compact('course', 'module', 'lesson', 'videos', 'stats', 'permissions')
        );
    }

    public function create(
        Course $course,
        CourseModule $module,
        Lesson $lesson
    ): View {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.create');
        $this->requireLessonOwnership($course, $module, $lesson);

        return view(
            'admin.education.videos.create',
            compact('course', 'module', 'lesson')
        );
    }

    public function uploadChunk(Request $request, Course $course, CourseModule $module, Lesson $lesson): \Illuminate\Http\JsonResponse
    {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.create');
        $this->requireLessonOwnership($course, $module, $lesson);

        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'extension' => ['required', 'in:mp4,mov,m4v,webm,mkv'],
            'total' => ['required', 'integer', 'min:1', 'max:'.(1024 * (int) config('tradex.media.max_upload_kb', 4194304))],
            'offset' => ['required', 'integer', 'min:0', 'lte:total'],
            'chunk' => ['nullable', 'file', 'max:8192'],
        ]);

        return response()->json(app(\App\Services\Education\ResumableVideoUpload::class)->receive(
            (int) $admin->id,
            (int) $lesson->id,
            $data,
            $request->file('chunk'),
        ));
    }

    public function store(
        StoreVideoRequest $request,
        Course $course,
        CourseModule $module,
        Lesson $lesson
    ): RedirectResponse {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.create');
        $this->requireLessonOwnership($course, $module, $lesson);
        $path = $request->validated('import_source_path');
        if (! is_string($path) || ! str_starts_with($path, 'video-imports/resumable/')) {
            return $this->storeVideo($request, $course, $module, $lesson, $admin);
        }

        $prefix = preg_quote("video-imports/resumable/{$admin->id}/{$lesson->id}/", '~');
        abort_unless(preg_match('~^'.$prefix.'([a-f0-9-]{36})-[0-9]+\.(mp4|mov|m4v|webm|mkv)$~D', $path, $matches), 403);
        $uuid = $matches[1];

        return \Illuminate\Support\Facades\Cache::lock("lesson-video-upload:$uuid", 600)
            ->block(3, function () use ($request, $course, $module, $lesson, $admin, $uuid) {
                if (LessonVideo::query()->where('uuid', $uuid)->where('lesson_id', $lesson->id)
                    ->where('created_by_admin_id', $admin->id)->exists()) {
                    return redirect()->route(
                        'admin.education.courses.modules.lessons.videos.index',
                        compact('course', 'module', 'lesson')
                    );
                }

                return $this->storeVideo($request, $course, $module, $lesson, $admin, $uuid);
            });
    }

    private function storeVideo(
        StoreVideoRequest $request,
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        AdminUser $admin,
        ?string $uploadUuid = null
    ): RedirectResponse {
        $validated = $request->validated();
        $uploadedFile = $request->file('video_file');
        $importSourcePath = $validated['import_source_path'] ?? null;

        if (
            $uploadedFile !== null
            && ! $uploadedFile instanceof UploadedFile
        ) {
            throw ValidationException::withMessages([
                'video_file' => 'The uploaded video could not be read.',
            ]);
        }

        $storedUpload = null;
        $videoUuid = null;
        $isPipelineManaged = $uploadedFile instanceof UploadedFile || $importSourcePath !== null;

        try {
            if ($isPipelineManaged) {
                $videoUuid = $uploadUuid ?? Str::uuid()->toString();

                $storedUpload = $uploadedFile instanceof UploadedFile
                    ? $this->storeUploadedSource(
                        $uploadedFile,
                        (string) ($validated['storage_disk'] ?? 'private'),
                        $videoUuid
                    )
                    : $this->storeImportedSource(
                        (string) $importSourcePath,
                        (string) ($validated['storage_disk'] ?? 'private'),
                        $videoUuid
                    );
            }

            $video = DB::transaction(function () use (
                $course,
                $module,
                $lesson,
                $validated,
                $request,
                $admin,
                $uploadedFile,
                $storedUpload,
                $videoUuid,
                $isPipelineManaged
            ): LessonVideo {
                $lockedLesson = Lesson::query()
                    ->where('course_module_id', $module->id)
                    ->whereHas(
                        'module',
                        fn ($query) => $query->where(
                            'course_id',
                            $course->id
                        )
                    )
                    ->lockForUpdate()
                    ->findOrFail($lesson->id);

                $isUploaded = $isPipelineManaged;

                $video = LessonVideo::query()->create([
                    'uuid' => $videoUuid,
                    'lesson_id' => $lockedLesson->id,
                    'title' => $validated['title'],
                    'short_description' => $validated['short_description'] ?? null,
                    'description' => $validated['description'] ?? null,
                    'storage_disk' => $validated['storage_disk'] ?? 'private',
                    'source_path' => $isUploaded
                        ? $storedUpload['path']
                        : $validated['source_path'],
                    'hls_master_path' => $isUploaded
                        ? null
                        : ($validated['hls_master_path'] ?? null),
                    'streaming_asset_key' => $isUploaded
                        ? null
                        : ($validated['streaming_asset_key'] ?? null),
                    'thumbnail_path' => $isUploaded
                        ? null
                        : ($validated['thumbnail_path'] ?? null),
                    'duration_seconds' => $isUploaded
                        ? null
                        : ($validated['duration_seconds'] ?? null),
                    'file_size_bytes' => $isUploaded
                        ? $storedUpload['size']
                        : ($validated['file_size_bytes'] ?? null),
                    'mime_type' => $isUploaded
                        ? $storedUpload['mime_type']
                        : ($validated['mime_type'] ?? null),
                    'processing_status' => LessonVideo::PROCESSING_PENDING,
                    'processing_progress' => 3,
                    'processing_stage' => 'Upload saved. Waiting for the background video worker.',
                    'processing_detail_json' => [
                        'current_step' => 'QUEUED',
                        'last_update_at' => now()->toIso8601String(),
                    ],
                    'processing_started_at' => null,
                    'processing_heartbeat_at' => null,
                    'processing_error' => null,
                    'processed_at' => null,
                    'status' => LessonVideo::STATUS_DRAFT,
                    'published_at' => null,
                    'is_downloadable' => (bool) ($validated['is_downloadable'] ?? false),
                    'sort_order' => (int) ($validated['sort_order'] ?? 0),
                    'created_by_admin_id' => $admin->id,
                    'updated_by_admin_id' => $admin->id,
                ]);

                AuditLog::record(
                    actorType: 'ADMIN',
                    actorId: $admin->id,
                    action: 'VIDEO_CREATED',
                    module: 'EDUCATION',
                    targetType: 'LESSON_VIDEO',
                    targetId: $video->id,
                    newValues: $this->auditSnapshot($video),
                    ipAddress: $request->ip(),
                    userAgent: $request->userAgent()
                );

                return $video;
            });

            if ($isPipelineManaged) {
                try {
                    ProcessVideo::dispatch(
                        $video->id
                    );
                } catch (Throwable $exception) {
                    $video->forceFill([
                        'processing_status' => LessonVideo::PROCESSING_FAILED,
                        'processing_error' => Str::limit(
                            'Queue dispatch failed: '.$exception->getMessage(),
                            8000,
                            ''
                        ),
                        'processed_at' => now(),
                    ])->save();

                    Log::error(
                        'TradeX video source was stored but HLS queue dispatch failed.',
                        [
                            'video_id' => $video->id,
                            'video_uuid' => $video->uuid,
                            'error' => Str::limit(
                                $exception->getMessage(),
                                2000
                            ),
                        ]
                    );
                }
            }
        } catch (Throwable $exception) {
            if (
                is_array($storedUpload)
                && isset($storedUpload['disk'], $storedUpload['path'])
            ) {
                try {
                    Storage::disk(
                        $storedUpload['disk']
                    )->delete(
                        $storedUpload['path']
                    );
                } catch (Throwable $cleanupException) {
                    Log::warning(
                        'TradeX could not clean up a failed video upload.',
                        [
                            'disk' => $storedUpload['disk'],
                            'path_sha256' => hash(
                                'sha256',
                                $storedUpload['path']
                            ),
                            'error' => Str::limit(
                                $cleanupException->getMessage(),
                                1000
                            ),
                        ]
                    );
                }
            }

            throw $exception;
        }

        return redirect()
            ->route(
                'admin.education.courses.modules.lessons.videos.index',
                [
                    'course' => $course,
                    'module' => $module,
                    'lesson' => $lesson,
                ]
            )
            ->with(
                'success',
                $uploadedFile instanceof UploadedFile
                    ? 'Video uploaded successfully as draft. HLS processing has been queued.'
                    : 'Video created successfully as draft and queued for processing.'
            );
    }

    public function edit(
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        LessonVideo $video
    ): View {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.update');
        $this->requireVideoOwnership($course, $module, $lesson, $video);

        return view(
            'admin.education.videos.edit',
            compact('course', 'module', 'lesson', 'video')
        );
    }

    public function processingStatus(
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        LessonVideo $video
    ): JsonResponse {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.view');
        $this->requireVideoOwnership($course, $module, $lesson, $video);

        $video->refresh();

        $repairRequired =
            $video->processing_status === LessonVideo::PROCESSING_READY
            && ! $video->hasPlaybackReference();

        $progress = match (true) {
            $repairRequired => min(99, max(1, (int) $video->processing_progress)),
            $video->processing_status === LessonVideo::PROCESSING_READY => 100,
            $video->processing_status === LessonVideo::PROCESSING_FAILED => max(1, (int) $video->processing_progress),
            $video->processing_status === LessonVideo::PROCESSING_PROCESSING => max(10, (int) $video->processing_progress),
            default => max(3, (int) $video->processing_progress),
        };

        $stage = trim((string) $video->processing_stage);

        if ($repairRequired) {
            $stage = 'Protected playback reference is missing. Run Repair Protected HLS before previewing or publishing.';
        } elseif ($stage === '') {
            $stage = match ($video->processing_status) {
                LessonVideo::PROCESSING_READY => 'HLS processing completed successfully.',
                LessonVideo::PROCESSING_FAILED => 'Processing failed. Review the error and retry.',
                LessonVideo::PROCESSING_PROCESSING => 'The background worker is processing this video.',
                default => 'Waiting for the background video worker to start.',
            };
        }

        $heartbeatAt =
            $video->processing_heartbeat_at;

        $stalled =
            $video->processing_status === LessonVideo::PROCESSING_PROCESSING
            && $heartbeatAt !== null
            && $heartbeatAt->lt(
                now()->subSeconds(30)
            );

        return response()->json([
            'status' => $video->processing_status,
            'publication_status' => $video->status,
            'progress' => min(100, max(0, $progress)),
            'stage' => $stage,
            'detail' => is_array($video->processing_detail_json)
                ? $video->processing_detail_json
                : [],
            'heartbeat_at' =>
                $heartbeatAt?->toIso8601String(),
            'stalled' => $stalled,
            'error' => $video->processing_status === LessonVideo::PROCESSING_FAILED
                ? $video->processing_error
                : null,
            'complete' => $video->processing_status === LessonVideo::PROCESSING_READY
                && ! $repairRequired,
            'failed' => $video->processing_status === LessonVideo::PROCESSING_FAILED,
            'repair_required' => $repairRequired,
            'terminal' => $repairRequired
                || $video->processing_status === LessonVideo::PROCESSING_READY
                || $video->processing_status === LessonVideo::PROCESSING_FAILED,
            'processed_at' => $video->processed_at?->toIso8601String(),
        ]);
    }

    public function retryProcessing(
        Request $request,
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        LessonVideo $video
    ): RedirectResponse {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.update');
        $this->requireVideoOwnership($course, $module, $lesson, $video);

        $repairingMissingPlayback =
            $video->processing_status === LessonVideo::PROCESSING_READY
            && ! $video->hasPlaybackReference();

        if (
            $video->processing_status !== LessonVideo::PROCESSING_FAILED
            && ! $repairingMissingPlayback
        ) {
            throw ValidationException::withMessages([
                'video' => 'Only a failed video or a READY video with a missing protected playback reference can be queued again.',
            ]);
        }

        $diskName = trim((string) $video->storage_disk);
        $sourcePath = trim((string) $video->source_path);

        if (
            ! in_array($diskName, ['private', 's3-private'], true)
            || $sourcePath === ''
            || ! Storage::disk($diskName)->exists($sourcePath)
        ) {
            throw ValidationException::withMessages([
                'video' => 'The original protected video file is missing. Upload the video again as a new record.',
            ]);
        }

        $failedRendition = $video->processing_status === LessonVideo::PROCESSING_FAILED
            ? data_get($video->processing_detail_json, 'failed_rendition')
            : null;

        DB::transaction(function () use ($video, $lesson, $admin, $request, $failedRendition): void {
            $lockedVideo = LessonVideo::query()
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->findOrFail($video->id);

            $repairRequired =
                $lockedVideo->processing_status === LessonVideo::PROCESSING_READY
                && ! $lockedVideo->hasPlaybackReference();

            if (
                $lockedVideo->processing_status !== LessonVideo::PROCESSING_FAILED
                && ! $repairRequired
            ) {
                throw ValidationException::withMessages([
                    'video' => 'This video is no longer eligible for retry or HLS repair.',
                ]);
            }

            $before = $this->auditSnapshot($lockedVideo);
            $lockedVideo->forceFill([
                'hls_master_path' => null,
                'thumbnail_path' => null,
                'duration_seconds' => null,
                'processing_status' => LessonVideo::PROCESSING_PENDING,
                'processing_progress' => 3,
                'processing_stage' => $repairRequired
                    ? 'Protected HLS repair queued. Waiting for the background video worker.'
                    : 'Retry queued. Waiting for the background video worker.',
                'processing_detail_json' => [
                    'current_step' => 'QUEUED',
                    'last_update_at' => now()->toIso8601String(),
                ],
                'processing_started_at' => null,
                'processing_heartbeat_at' => null,
                'processing_error' => null,
                'processed_at' => null,
                'updated_by_admin_id' => $admin->id,
            ])->save();

            AuditLog::record(
                actorType: 'ADMIN',
                actorId: $admin->id,
                action: 'VIDEO_PROCESSING_RETRIED',
                module: 'EDUCATION',
                targetType: 'LESSON_VIDEO',
                targetId: $lockedVideo->id,
                oldValues: $before,
                newValues: $this->auditSnapshot($lockedVideo->fresh()),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent()
            );
        });

        try {
            ProcessVideo::dispatch($video->id, is_string($failedRendition) && $failedRendition !== '' ? $failedRendition : null);
        } catch (Throwable $exception) {
            $video->refresh()->forceFill([
                'processing_status' => LessonVideo::PROCESSING_FAILED,
                'processing_stage' => 'Retry queue dispatch failed.',
                'processing_error' => Str::limit('Queue dispatch failed: '.$exception->getMessage(), 8000, ''),
                'processed_at' => now(),
            ])->save();

            throw ValidationException::withMessages([
                'video' => 'The retry could not be queued. Please try again.',
            ]);
        }

        return redirect()
            ->route(
                'admin.education.courses.modules.lessons.videos.edit',
                compact('course', 'module', 'lesson', 'video')
            )
            ->with(
                'success',
                $repairingMissingPlayback
                    ? 'Protected HLS repair queued using the existing uploaded source.'
                    : 'Video processing retry queued using the existing uploaded file.'
            );
    }

    public function update(
        UpdateVideoRequest $request,
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        LessonVideo $video
    ): RedirectResponse {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.update');
        $this->requireVideoOwnership($course, $module, $lesson, $video);

        $validated = $request->validated();

        DB::transaction(function () use (
            $lesson,
            $video,
            $validated,
            $request,
            $admin
        ): void {
            $lockedVideo = LessonVideo::query()
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->findOrFail($video->id);

            $before = $this->auditSnapshot($lockedVideo);
            $updates = [];

            foreach ([
                'title',
                'short_description',
                'description',
                'storage_disk',
                'source_path',
                'hls_master_path',
                'streaming_asset_key',
                'thumbnail_path',
                'duration_seconds',
                'file_size_bytes',
                'mime_type',
                'is_downloadable',
                'sort_order',
            ] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updates[$field] = $validated[$field];
                }
            }

            if (array_key_exists('is_downloadable', $updates)) {
                $updates['is_downloadable'] = (bool) (
                    $updates['is_downloadable']
                    ?? false
                );
            }

            if (array_key_exists('sort_order', $updates)) {
                $updates['sort_order'] = (int) (
                    $updates['sort_order']
                    ?? 0
                );
            }

            $updates['updated_by_admin_id'] = $admin->id;
            $lockedVideo->fill($updates);

            if (! $lockedVideo->isDirty()) {
                return;
            }

            $lockedVideo->save();

            [$oldValues, $newValues] = $this->auditChanges(
                $before,
                $this->auditSnapshot($lockedVideo->fresh())
            );

            AuditLog::record(
                actorType: 'ADMIN',
                actorId: $admin->id,
                action: 'VIDEO_UPDATED',
                module: 'EDUCATION',
                targetType: 'LESSON_VIDEO',
                targetId: $lockedVideo->id,
                oldValues: $oldValues,
                newValues: $newValues,
                ipAddress: $request->ip(),
                userAgent: $request->userAgent()
            );
        });

        return redirect()
            ->route(
                'admin.education.courses.modules.lessons.videos.index',
                ['course' => $course, 'module' => $module, 'lesson' => $lesson]
            )
            ->with('success', 'Video updated successfully.');
    }

    public function publication(
        UpdateVideoPublicationRequest $request,
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        LessonVideo $video
    ): RedirectResponse {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.publish');
        $this->requireVideoOwnership($course, $module, $lesson, $video);

        $action = $request->publicationAction();
        $reason = $request->auditReason();

        $message = DB::transaction(function () use (
            $lesson,
            $video,
            $request,
            $admin,
            $action,
            $reason
        ): string {
            $lockedVideo = LessonVideo::query()
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->findOrFail($video->id);

            $before = $this->auditSnapshot($lockedVideo);

            if ($action === UpdateVideoPublicationRequest::ACTION_PUBLISH) {
                abort_unless(
                    $lockedVideo->status === LessonVideo::STATUS_DRAFT,
                    422,
                    'Only a draft video can be published.'
                );

                abort_unless(
                    $lockedVideo->processing_status === LessonVideo::PROCESSING_READY,
                    422,
                    'The video must finish processing before publication.'
                );

                abort_unless(
                    $lockedVideo->hasPlaybackReference(),
                    422,
                    'The video requires a protected HLS path or streaming asset reference before publication.'
                );

                $lockedVideo->status = LessonVideo::STATUS_PUBLISHED;
                $lockedVideo->published_at = now();
                $auditAction = 'VIDEO_PUBLISHED';
                $message = 'Video published successfully.';
            } else {
                abort_unless(
                    $lockedVideo->status === LessonVideo::STATUS_PUBLISHED,
                    422,
                    'Only a published video can be unpublished.'
                );

                $lockedVideo->status = LessonVideo::STATUS_DRAFT;
                $lockedVideo->published_at = null;
                $auditAction = 'VIDEO_UNPUBLISHED';
                $message = 'Video unpublished successfully.';
            }

            $lockedVideo->updated_by_admin_id = $admin->id;
            $lockedVideo->save();

            [$oldValues, $newValues] = $this->auditChanges(
                $before,
                $this->auditSnapshot($lockedVideo->fresh())
            );

            if ($reason !== null) {
                $newValues['reason'] = $reason;
            }

            AuditLog::record(
                actorType: 'ADMIN',
                actorId: $admin->id,
                action: $auditAction,
                module: 'EDUCATION',
                targetType: 'LESSON_VIDEO',
                targetId: $lockedVideo->id,
                oldValues: $oldValues,
                newValues: $newValues,
                ipAddress: $request->ip(),
                userAgent: $request->userAgent()
            );

            return $message;
        });

        return redirect()
            ->route(
                'admin.education.courses.modules.lessons.videos.index',
                ['course' => $course, 'module' => $module, 'lesson' => $lesson]
            )
            ->with('success', $message);
    }

    public function destroy(
        Request $request,
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        LessonVideo $video
    ): RedirectResponse {
        $admin = $this->authenticatedAdmin();
        $this->requirePermission($admin, 'education.delete');
        $this->requireVideoOwnership($course, $module, $lesson, $video);

        DB::transaction(function () use (
            $lesson,
            $video,
            $request,
            $admin
        ): void {
            $lockedVideo = LessonVideo::query()
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->findOrFail($video->id);

            abort_if(
                $lockedVideo->status === LessonVideo::STATUS_PUBLISHED,
                422,
                'Unpublish the video before deleting it.'
            );

            abort_if(
                $lockedVideo->processing_status === LessonVideo::PROCESSING_PROCESSING,
                422,
                'Wait for active video processing to finish before deleting it.'
            );

            $before = $this->auditSnapshot($lockedVideo);

            $lockedVideo->updated_by_admin_id = $admin->id;
            $lockedVideo->save();
            $lockedVideo->delete();

            AuditLog::record(
                actorType: 'ADMIN',
                actorId: $admin->id,
                action: 'VIDEO_DELETED',
                module: 'EDUCATION',
                targetType: 'LESSON_VIDEO',
                targetId: $lockedVideo->id,
                oldValues: $before,
                newValues: [
                    'deleted_at' => $lockedVideo->deleted_at?->toISOString(),
                ],
                ipAddress: $request->ip(),
                userAgent: $request->userAgent()
            );
        });

        return redirect()
            ->route(
                'admin.education.courses.modules.lessons.videos.index',
                ['course' => $course, 'module' => $module, 'lesson' => $lesson]
            )
            ->with('success', 'Video deleted successfully.');
    }

    private function storeUploadedSource(
        UploadedFile $uploadedFile,
        string $diskName,
        string $videoUuid
    ): array {
        if (! in_array($diskName, ['private', 's3-private'], true)) {
            throw ValidationException::withMessages([
                'storage_disk' => 'Video storage must use an approved private disk.',
            ]);
        }

        $mimeType = trim(
            (string) (
                $uploadedFile->getMimeType()
                ?: $uploadedFile->getClientMimeType()
                ?: 'application/octet-stream'
            )
        );

        $extension = $this->safeVideoExtension(
            $uploadedFile,
            $mimeType
        );

        $path = 'education/videos/'
            .$videoUuid
            .'/source/source.'
            .$extension;

        $stream = fopen(
            $uploadedFile->getRealPath(),
            'rb'
        );

        if (! is_resource($stream)) {
            throw ValidationException::withMessages([
                'video_file' => 'The uploaded video could not be opened for protected storage.',
            ]);
        }

        try {
            $stored = Storage::disk(
                $diskName
            )->put(
                $path,
                $stream,
                [
                    'visibility' => 'private',
                ]
            );
        } finally {
            fclose($stream);
        }

        if (! $stored) {
            throw ValidationException::withMessages([
                'video_file' => 'The uploaded video could not be saved to protected storage.',
            ]);
        }

        return [
            'disk' => $diskName,
            'path' => $path,
            'size' => max(
                0,
                (int) ($uploadedFile->getSize() ?: 0)
            ),
            'mime_type' => Str::limit(
                $mimeType,
                120,
                ''
            ),
        ];
    }

    private function storeImportedSource(
        string $importPath,
        string $diskName,
        string $videoUuid
    ): array {
        if ($diskName !== 'private') {
            throw ValidationException::withMessages([
                'storage_disk' => 'cPanel imports are available only for Private Local Storage.',
            ]);
        }

        if (! str_starts_with($importPath, 'video-imports/')) {
            throw ValidationException::withMessages([
                'import_source_path' => 'The cPanel import path must be inside video-imports/.',
            ]);
        }

        $disk = Storage::disk('private');

        if (! $disk->exists($importPath) || ! $disk->fileExists($importPath)) {
            throw ValidationException::withMessages([
                'import_source_path' => 'No private cPanel video was found at that import path.',
            ]);
        }

        $extension = strtolower((string) pathinfo($importPath, PATHINFO_EXTENSION));

        if (! in_array($extension, ['mp4', 'mov', 'm4v', 'webm', 'mkv'], true)) {
            throw ValidationException::withMessages([
                'import_source_path' => 'The cPanel import must be MP4, MOV, M4V, WebM or MKV.',
            ]);
        }

        $destination = 'education/videos/'.$videoUuid.'/source/source.'.$extension;
        $stream = $disk->readStream($importPath);

        if (! is_resource($stream)) {
            throw ValidationException::withMessages([
                'import_source_path' => 'The selected private cPanel video could not be opened.',
            ]);
        }

        try {
            $stored = $disk->put($destination, $stream, ['visibility' => 'private']);
        } finally {
            fclose($stream);
        }

        if (! $stored) {
            throw ValidationException::withMessages([
                'import_source_path' => 'The private cPanel video could not be copied into the HLS queue.',
            ]);
        }

        if (str_starts_with($importPath, 'video-imports/resumable/')) {
            // The web process creates the source; the queue worker uses its
            // shared group to traverse the directory and write HLS renditions.
            $file = $disk->path($destination);
            foreach ([dirname($file, 4), dirname($file, 3), dirname($file, 2), dirname($file)] as $directory) {
                if (! chmod($directory, 02770)) {
                    $disk->delete($destination);
                    throw new \RuntimeException('Could not prepare private video permissions.');
                }
            }
            if (! chmod($file, 0660)) {
                $disk->delete($destination);
                throw new \RuntimeException('Could not prepare private source permissions.');
            }
        }

        // Keep the inbox source until an administrator deletes it. This preserves recovery
        // ability if database or queue processing fails after the protected copy succeeds.

        return [
            'disk' => 'private',
            'path' => $destination,
            'size' => max(0, (int) $disk->size($destination)),
            'mime_type' => Str::limit((string) ($disk->mimeType($destination) ?: 'application/octet-stream'), 120, ''),
        ];
    }

    private function safeVideoExtension(
        UploadedFile $uploadedFile,
        string $mimeType
    ): string {
        $byMime = match (strtolower($mimeType)) {
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/x-m4v' => 'm4v',
            'video/webm' => 'webm',
            'video/x-matroska' => 'mkv',
            default => null,
        };

        if ($byMime !== null) {
            return $byMime;
        }

        $clientExtension = strtolower(
            trim(
                (string) $uploadedFile->getClientOriginalExtension()
            )
        );

        return in_array(
            $clientExtension,
            ['mp4', 'mov', 'm4v', 'webm', 'mkv'],
            true
        )
            ? $clientExtension
            : 'video';
    }

    private function requireVideoOwnership(
        Course $course,
        CourseModule $module,
        Lesson $lesson,
        LessonVideo $video
    ): void {
        $this->requireLessonOwnership($course, $module, $lesson);

        abort_unless(
            (int) $video->lesson_id === (int) $lesson->id,
            404
        );
    }

    private function requireLessonOwnership(
        Course $course,
        CourseModule $module,
        Lesson $lesson
    ): void {
        abort_unless(
            (int) $module->course_id === (int) $course->id,
            404
        );

        abort_unless(
            (int) $lesson->course_module_id === (int) $module->id,
            404
        );
    }

    private function authenticatedAdmin(): AdminUser
    {
        $admin = auth('admin')->user();

        abort_unless($admin instanceof AdminUser, 401);

        return $admin;
    }

    private function requirePermission(
        AdminUser $admin,
        string $permission
    ): void {
        abort_unless($admin->hasPermission($permission), 403);
    }

    private function educationPermissions(AdminUser $admin): array
    {
        return [
            'view' => $admin->hasPermission('education.view'),
            'create' => $admin->hasPermission('education.create'),
            'update' => $admin->hasPermission('education.update'),
            'delete' => $admin->hasPermission('education.delete'),
            'publish' => $admin->hasPermission('education.publish'),
        ];
    }

    private function auditSnapshot(LessonVideo $video): array
    {
        return [
            'uuid' => $video->uuid,
            'lesson_id' => $video->lesson_id,
            'title' => $video->title,
            'short_description' => $video->short_description,
            'description_sha256' => $video->description !== null
                ? hash('sha256', $video->description)
                : null,
            'description_length' => $video->description !== null
                ? mb_strlen($video->description)
                : 0,
            'storage_disk' => $video->storage_disk,
            'source_path_sha256' => $video->source_path !== null
                ? hash('sha256', $video->source_path)
                : null,
            'hls_master_path_sha256' => $video->hls_master_path !== null
                ? hash('sha256', $video->hls_master_path)
                : null,
            'streaming_asset_key_sha256' => $video->streaming_asset_key !== null
                ? hash('sha256', $video->streaming_asset_key)
                : null,
            'thumbnail_path_sha256' => $video->thumbnail_path !== null
                ? hash('sha256', $video->thumbnail_path)
                : null,
            'duration_seconds' => $video->duration_seconds,
            'file_size_bytes' => $video->file_size_bytes,
            'mime_type' => $video->mime_type,
            'processing_status' => $video->processing_status,
            'processed_at' => $video->processed_at?->toISOString(),
            'status' => $video->status,
            'published_at' => $video->published_at?->toISOString(),
            'is_downloadable' => $video->is_downloadable,
            'sort_order' => $video->sort_order,
            'created_by_admin_id' => $video->created_by_admin_id,
            'updated_by_admin_id' => $video->updated_by_admin_id,
        ];
    }

    private function auditChanges(
        array $before,
        array $after
    ): array {
        $oldValues = [];
        $newValues = [];
        $keys = array_unique(
            array_merge(
                array_keys($before),
                array_keys($after)
            )
        );

        foreach ($keys as $key) {
            $oldValue = $before[$key] ?? null;
            $newValue = $after[$key] ?? null;

            if ($oldValue === $newValue) {
                continue;
            }

            $oldValues[$key] = $oldValue;
            $newValues[$key] = $newValue;
        }

        return [$oldValues, $newValues];
    }
}
