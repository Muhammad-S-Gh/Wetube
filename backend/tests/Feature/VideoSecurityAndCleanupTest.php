<?php

use App\Enums\UploadStateEnum;
use App\Models\User;
use App\Models\Video;
use Database\Seeders\K6TestUserSeeder;

it('only exposes an upload status to the video owner', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $video = Video::create([
        'user_id' => $owner->id,
        'title' => 'Private upload',
        'processed' => UploadStateEnum::PROCESSING->value,
    ]);

    $this->actingAs($otherUser)
        ->get("/videos/{$video->id}/status")
        ->assertForbidden();

    $this->actingAs($owner)
        ->get("/videos/{$video->id}/status")
        ->assertOk()
        ->assertJson(['processed' => UploadStateEnum::PROCESSING->value]);
});

it('throttles repeated admin login attempts', function () {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post(route('admin.login.post'), [
            'email' => 'admin@example.com',
            'password' => 'invalid-password',
        ]);
    }

    $this->post(route('admin.login.post'), [
        'email' => 'admin@example.com',
        'password' => 'invalid-password',
    ])->assertTooManyRequests();
});

it('cleans up stale processing videos without deleting completed videos', function () {
    $user = User::factory()->create();
    $staleProcessingVideo = Video::create([
        'user_id' => $user->id,
        'title' => 'Stuck upload',
        'processed' => UploadStateEnum::PROCESSING->value,
    ]);
    $staleProcessingVideo->forceFill(['created_at' => now()->subHours(2)])->save();

    $completedVideo = Video::create([
        'user_id' => $user->id,
        'title' => 'Finished upload',
        'processed' => UploadStateEnum::COMPLETED->value,
    ]);
    $completedVideo->forceFill(['created_at' => now()->subHours(2)])->save();

    $this->artisan('cleanup:videos')->assertSuccessful();

    $this->assertDatabaseMissing('videos', ['id' => $staleProcessingVideo->id]);
    $this->assertDatabaseHas('videos', ['id' => $completedVideo->id]);
});

it('refuses to seed shared-password load-test users outside local and testing', function () {
    $this->artisan('db:seed')->assertSuccessful();
    $this->assertDatabaseCount('users', 0);

    $this->app->detectEnvironment(static fn () => 'production');

    expect(fn () => app(K6TestUserSeeder::class)->run())
        ->toThrow(RuntimeException::class, 'only be seeded in local or testing environments');

    $this->assertDatabaseCount('users', 0);
});
