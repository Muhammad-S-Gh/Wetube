<?php

use App\Enums\UploadStateEnum;
use App\Jobs\Video\OptimizedUploadJob;
use App\Models\Media;
use App\Models\User;
use App\Models\Video;
use App\Services\CloudinaryMediaService;
use App\Services\ModerationService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('uploads_tmp');
    Storage::disk('uploads_tmp')->put('video.mp4', 'video');
    Storage::disk('uploads_tmp')->put('thumbnail.png', 'image');

    $this->user = User::factory()->create();
    $this->video = Video::create([
        'user_id' => $this->user->id,
        'title' => 'A sample video',
        'processed' => UploadStateEnum::PROCESSING->value,
    ]);

    $this->moderation = Mockery::mock(ModerationService::class);
    $this->moderation->shouldReceive('moderateImage')
        ->once()
        ->andReturn(['pass' => true]);
    $this->moderation->shouldReceive('moderateVideo')
        ->once()
        ->andReturn(['pass' => true]);

    $this->cloudinary = Mockery::mock(CloudinaryMediaService::class)->makePartial();
    $this->cloudinary->shouldReceive('uploadVideoFromPath')->once()->andReturn([
        'public_id' => 'video-public-id',
        'secure_url' => 'https://example.test/video.mp4',
        'resource_type' => 'video',
        'format' => 'mp4',
        'width' => 1920,
        'height' => 1080,
        'duration' => 60,
    ]);
    $this->cloudinary->shouldReceive('uploadImageFromPath')->once()->andReturn([
        'public_id' => 'image-public-id',
        'secure_url' => 'https://example.test/thumbnail.jpg',
        'resource_type' => 'image',
        'format' => 'jpg',
        'width' => 320,
        'height' => 180,
    ]);

    $this->resizedImage = tempnam(sys_get_temp_dir(), 'wetube-test-');
    $this->job = Mockery::mock(
        OptimizedUploadJob::class,
        [$this->video->id, 'video.mp4', 'thumbnail.png']
    )->makePartial();
    $this->job->shouldAllowMockingProtectedMethods();
    $this->job->shouldReceive('resizeThumbnailForUpload')
        ->once()
        ->andReturn($this->resizedImage);
});

it('finalizes the video and media records together after successful uploads', function () {
    $this->job->shouldNotReceive('cleanupCloudinaryAssets');

    $this->job->handle($this->moderation, $this->cloudinary);

    expect($this->video->fresh()->processed)->toBe(UploadStateEnum::COMPLETED);
    $this->assertDatabaseCount('media', 2);
    $this->assertDatabaseHas('notifications', [
        'user_id' => $this->user->id,
        'notification' => 'site.notification_video_upload_completed',
        'success' => true,
    ]);
});

it('rolls back partial media on failure and marks the video failed after retries are exhausted', function () {
    $this->job->shouldReceive('cleanupCloudinaryAssets')
        ->once()
        ->with('video-public-id', 'image-public-id');

    $createdMedia = 0;
    Media::creating(function () use (&$createdMedia): void {
        if (++$createdMedia === 2) {
            throw new RuntimeException('Simulated media persistence failure');
        }
    });

    $failure = new RuntimeException('Simulated media persistence failure');

    expect(fn () => $this->job->handle($this->moderation, $this->cloudinary))
        ->toThrow(RuntimeException::class, 'Simulated media persistence failure');

    expect($this->video->fresh()->processed)->toBe(UploadStateEnum::PROCESSING);
    $this->assertDatabaseCount('media', 0);
    expect(Storage::disk('uploads_tmp')->allFiles())->toHaveCount(2);
    $this->assertDatabaseCount('notifications', 0);

    $this->job->failed($failure);

    expect($this->video->fresh()->processed)->toBe(UploadStateEnum::FAILED);
    expect(Storage::disk('uploads_tmp')->allFiles())->toBeEmpty();
    $this->assertDatabaseHas('notifications', [
        'user_id' => $this->user->id,
        'notification' => 'site.notification_video_upload_failed',
        'success' => false,
    ]);
});
