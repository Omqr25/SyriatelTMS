<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = '/api/v1/profile/photo';

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
    }

    #[TestWith(['HR'])]
    #[TestWith(['SUPERVISOR'])]
    #[TestWith(['TRAINEE'])]
    public function test_each_staff_role_can_upload_replace_and_remove_its_own_photo(string $role): void
    {
        $user = $this->staff($role);
        $token = JWTAuth::fromUser($user);
        $this->getJson(self::PHOTO)->assertUnauthorized();
        $this->asSession($token)->getJson(self::PHOTO)->assertNoContent();

        $first = $this->upload($token, UploadedFile::fake()->image('portrait.png', 800, 600))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $size = getimagesizefromstring($first->getContent());
        $this->assertSame([512, 384, IMAGETYPE_WEBP], array_slice($size, 0, 3));

        $fetched = $this->asSession($token)->get(self::PHOTO)->assertOk();
        $this->assertSame($first->getContent(), $fetched->getContent());
        $this->assertTrue($fetched->baseResponse->headers->hasCacheControlDirective('no-store'));

        $second = $this->upload($token, UploadedFile::fake()->image('new-portrait.jpg', 240, 300))->assertOk();
        $this->assertNotSame($first->getContent(), $second->getContent());
        $this->assertDatabaseCount('profile_photos', 1);
        $this->assertSame($second->getContent(), $this->asSession($token)->get(self::PHOTO)->getContent());

        $this->asSession($token)->deleteJson(self::PHOTO)->assertNoContent();
        $this->asSession($token)->getJson(self::PHOTO)->assertNoContent();
        $this->assertDatabaseCount('profile_photos', 0);
    }

    public function test_photos_are_private_and_invalid_uploads_keep_the_saved_photo(): void
    {
        $owner = JWTAuth::fromUser($this->staff('SUPERVISOR'));
        $peer = JWTAuth::fromUser($this->staff('HR'));

        $saved = $this->upload($owner, UploadedFile::fake()->image('portrait.png', 50, 50))->assertOk();
        $this->asSession($peer)->getJson(self::PHOTO)->assertNoContent();
        $this->asSession($peer)->deleteJson(self::PHOTO)->assertNoContent();

        $this->upload($owner, UploadedFile::fake()->create('unsupported.pdf', 10, 'application/pdf'))
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->upload($owner, UploadedFile::fake()->image('oversize.png')->size(5121))
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame($saved->getContent(), $this->asSession($owner)->get(self::PHOTO)->getContent());
    }

    public function test_thumbnail_preserves_aspect_ratio_and_reflects_replacement_and_removal(): void
    {
        $path = self::PHOTO.'?variant=thumbnail';
        $token = JWTAuth::fromUser($this->staff('TRAINEE'));
        $peer = JWTAuth::fromUser($this->staff('TRAINEE'));

        $this->getJson($path)->assertUnauthorized();
        $this->asSession($token)->getJson($path)->assertNoContent();

        $original = $this->upload($token, UploadedFile::fake()->image('wide.png', 800, 400))->assertOk();
        $thumbnail = $this->asSession($token)->get($path)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame([96, 48, IMAGETYPE_WEBP], array_slice(getimagesizefromstring($thumbnail->getContent()), 0, 3));
        $this->assertTrue($thumbnail->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertSame($original->getContent(), $this->asSession($token)->get(self::PHOTO)->getContent());
        $this->asSession($peer)->getJson($path)->assertNoContent();

        $this->upload($token, UploadedFile::fake()->image('tall.jpg', 240, 480))->assertOk();
        $replacement = $this->asSession($token)->get($path)->assertOk();
        $this->assertSame([48, 96, IMAGETYPE_WEBP], array_slice(getimagesizefromstring($replacement->getContent()), 0, 3));

        $this->asSession($token)->deleteJson(self::PHOTO)->assertNoContent();
        $this->asSession($token)->getJson($path)->assertNoContent();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));

        return $user;
    }

    private function asSession(string $token): static
    {
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();

        return $this->withToken($token);
    }

    private function upload(string $token, UploadedFile $image)
    {
        return $this->asSession($token)->post(self::PHOTO, ['image' => $image], ['Accept' => 'application/json']);
    }
}
