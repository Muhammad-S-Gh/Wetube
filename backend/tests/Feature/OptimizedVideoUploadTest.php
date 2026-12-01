<?php

use App\Enums\UploadStateEnum;
use App\Jobs\Video\OptimizedUploadJob;
use App\Models\User;
use App\Models\Video;
use App\Services\ModerationService;
use App\Services\VideoService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake('uploads_tmp');
    Queue::fake();

    $this->user = User::factory()->create();
    $this->moderation = Mockery::mock(ModerationService::class);
    $this->app->instance(ModerationService::class, $this->moderation);
    $this->validUpload = fn () => [
        'title' => 'A sample video',
        'description' => 'A sample description',
        'image' => UploadedFile::fake()->create('thumbnail.png', 10, 'image/png'),
        'video' => UploadedFile::fake()->create('clip.mp4', 100, 'video/mp4'),
    ];
});

it('allows an authenticated user to submit an optimized upload and creates a processing video', function () {
    $this->moderation
        ->shouldReceive('moderateText')
        ->twice()
        ->withAnyArgs()
        ->andReturn(['pass' => true, 'reason' => 'clean']);

    $response = $this->actingAs($this->user)
        ->from(route('videos.create'))
        ->post(route('videos.optimizedStore'), ($this->validUpload)());

    $video = Video::query()->sole();

    $response->assertRedirect(route('videos.create'));
    $response->assertSessionHas('video_id', $video->id);
    $this->assertDatabaseHas('videos', [
        'id' => $video->id,
        'user_id' => $this->user->id,
        'title' => 'A sample video',
        'description' => 'A sample description',
        'processed' => UploadStateEnum::PROCESSING->value,
    ]);
    expect($video->processed)->toBe(UploadStateEnum::PROCESSING);
});

it('dispatches the optimized upload job with the video id and stored temporary files', function () {
    $this->moderation
        ->shouldReceive('moderateText')
        ->twice()
        ->withAnyArgs()
        ->andReturn(['pass' => true, 'reason' => 'clean']);

    $this->actingAs($this->user)
        ->from(route('videos.create'))
        ->post(route('videos.optimizedStore'), ($this->validUpload)());

    $video = Video::query()->sole();
    $disk = Storage::disk('uploads_tmp');

    Queue::assertPushed(OptimizedUploadJob::class, function (OptimizedUploadJob $job) use ($video, $disk) {
        $videoId = (new ReflectionProperty($job, 'videoId'))->getValue($job);
        $videoPath = (new ReflectionProperty($job, 'videoPath'))->getValue($job);
        $imagePath = (new ReflectionProperty($job, 'imagePath'))->getValue($job);

        return $videoId === $video->id
            && $disk->exists($videoPath)
            && $disk->exists($imagePath)
            && str_ends_with($videoPath, '.mp4')
            && str_ends_with($imagePath, '.png');
    });
});

it('rejects missing and invalid upload fields without creating a video or dispatching a job', function () {
    $payload = ($this->validUpload)();
    unset($payload['title']);
    $payload['image'] = UploadedFile::fake()->create('thumbnail.txt', 1, 'text/plain');
    $payload['video'] = UploadedFile::fake()->create('clip.txt', 1, 'text/plain');

    $response = $this->actingAs($this->user)
        ->from(route('videos.create'))
        ->post(route('videos.optimizedStore'), $payload);

    $response->assertSessionHasErrors(['title', 'image', 'video']);
    $this->assertDatabaseCount('videos', 0);
    Queue::assertNothingPushed();
});

it('rejects SVG thumbnails before image processing', function () {
    $payload = ($this->validUpload)();
    $payload['image'] = UploadedFile::fake()->create('thumbnail.svg', 10, 'image/svg+xml');

    $response = $this->actingAs($this->user)
        ->from(route('videos.create'))
        ->post(route('videos.optimizedStore'), $payload);

    $response->assertSessionHasErrors('image');
    $this->assertDatabaseCount('videos', 0);
    Queue::assertNothingPushed();
});

it('rejects another optimized upload while the user has a processing video', function () {
    Video::create([
        'user_id' => $this->user->id,
        'title' => 'Already processing',
        'processed' => UploadStateEnum::PROCESSING->value,
    ]);

    $response = $this->actingAs($this->user)
        ->from(route('videos.create'))
        ->post(route('videos.optimizedStore'), ($this->validUpload)());

    $response->assertSessionHasErrors('video');
    $this->assertDatabaseCount('videos', 1);
    Queue::assertNothingPushed();
});

it('rechecks the processing limit while creating the video record', function () {
    Video::create([
        'user_id' => $this->user->id,
        'title' => 'Already processing',
        'processed' => UploadStateEnum::PROCESSING->value,
    ]);

    $this->moderation
        ->shouldReceive('moderateText')
        ->twice()
        ->withAnyArgs()
        ->andReturn(['pass' => true, 'reason' => 'clean']);

    $payload = ($this->validUpload)();
    $payload['user_id'] = $this->user->id;

    expect(fn () => app(VideoService::class)->uploadVideoOptimized($payload))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseCount('videos', 1);
    expect(Storage::disk('uploads_tmp')->allFiles())->toBeEmpty();
    Queue::assertNothingPushed();
});

it('does not create a video or queue work when temporary storage rejects the upload', function () {
    $this->moderation
        ->shouldReceive('moderateText')
        ->twice()
        ->withAnyArgs()
        ->andReturn(['pass' => true, 'reason' => 'clean']);

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturn(false);
    $disk->shouldReceive('delete')->once()->andReturn(true);
    Storage::shouldReceive('disk')
        ->with('uploads_tmp')
        ->twice()
        ->andReturn($disk);

    $payload = ($this->validUpload)();
    $payload['user_id'] = $this->user->id;

    expect(fn () => app(VideoService::class)->uploadVideoOptimized($payload))
        ->toThrow(RuntimeException::class, 'Unable to store the uploaded thumbnail');

    $this->assertDatabaseCount('videos', 0);
    Queue::assertNothingPushed();
});

it('requires guests to authenticate before using the optimized upload endpoint', function () {
    $response = $this->post(route('videos.optimizedStore'));

    $response->assertRedirect(route('login'));
    $this->assertDatabaseCount('videos', 0);
    Queue::assertNothingPushed();
});
