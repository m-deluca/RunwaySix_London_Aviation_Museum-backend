<?php

namespace Tests\Feature;

use App\Models\EventsBlog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PostImageTest extends TestCase
{
    private const URL = '/api/events-blogs';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null]);
        (require database_path('migrations/2026_04_06_114652_create_events_blog_table.php'))->up();
        Storage::fake('post_images');
    }

    public function test_upload_requires_authentication(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
    }

    public function test_upload_edit_replace_restore_and_remove(): void
    {
        Sanctum::actingAs(new User);
        $disk = Storage::disk('post_images');
        $data = $this->post(self::URL, [
            'title' => 'Test event', 'post_type' => 'event', 'event_date' => '2026-12-16',
            'image' => UploadedFile::fake()->image('museum.jpg', 2400, 1200),
        ], ['Accept' => 'application/json'])->assertCreated()->json();
        $url = self::URL.'/'.$data['id'];
        $path = $data['image_path'];
        $this->assertMatchesRegularExpression('~^uploads/events-blog/[a-f0-9-]+\.webp$~', $path);
        $info = getimagesizefromstring($disk->get(basename($path)));
        $this->assertSame([1920, 960, 'image/webp'], [$info[0], $info[1], $info['mime']]);
        $this->patchJson($url, ['title' => 'Edited'])->assertOk()->assertJsonPath('image_path', $path);
        $new = $this->post($url, ['_method' => 'PATCH', 'image' => UploadedFile::fake()->image('small.png', 60, 90)],
            ['Accept' => 'application/json'])->assertOk()->json('image_path');
        $disk->assertMissing(basename($path));
        $this->assertSame([60, 90], array_slice(getimagesizefromstring($disk->get(basename($new))), 0, 2));
        $this->deleteJson($url)->assertOk();
        $disk->assertExists(basename($new));
        $this->postJson($url.'/restore')->assertOk()->assertJsonPath('image_path', $new);
        $this->patchJson($url, ['remove_image' => '1'])->assertOk()->assertJsonPath('image_path', null);
        $disk->assertMissing(basename($new));
    }

    public function test_legacy_and_shared_images_are_preserved(): void
    {
        Sanctum::actingAs(new User);
        $post = EventsBlog::create(['title' => 'Legacy', 'post_type' => 'blog', 'image_path' => 'images/event1.jpg']);
        $url = self::URL.'/'.$post->id;
        $this->patchJson($url, ['description' => 'Updated'])->assertJsonPath('image_path', 'images/event1.jpg');
        $this->post($url, ['_method' => 'PATCH', 'image' => UploadedFile::fake()->image('new.webp')],
            ['Accept' => 'application/json'])->assertOk();
        $post->refresh();
        $copy = $post->replicate();
        $copy->save();
        $copy->delete();
        $this->patchJson($url, ['remove_image' => '1'])->assertOk();
        Storage::disk('post_images')->assertExists(basename($post->image_path));
    }

    public function test_phone_photo_is_rotated_scaled_and_stripped_of_metadata(): void
    {
        Sanctum::actingAs(new User);
        $limit = ini_get('memory_limit');
        $photo = UploadedFile::fake()->image('phone.jpg', 4032, 3024);
        $jpeg = file_get_contents($photo->getPathname());
        // Insert a JPEG EXIF orientation tag with value 6 (90 degrees clockwise).
        $exif = "Exif\0\0II".pack('vVvvvVVV', 42, 8, 1, 274, 3, 1, 6, 0);
        $jpeg = substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        file_put_contents($photo->getPathname(), $jpeg);
        $path = $this->post(self::URL, ['title' => 'Test', 'post_type' => 'blog', 'image' => $photo],
            ['Accept' => 'application/json'])->assertCreated()->json('image_path');
        $bytes = Storage::disk('post_images')->get(basename($path));
        $this->assertSame([1440, 1920], array_slice(getimagesizefromstring($bytes), 0, 2));
        $this->assertStringNotContainsString('EXIF', $bytes);
        $this->assertSame($limit, ini_get('memory_limit'));
    }

    public function test_invalid_files_and_arbitrary_paths_are_rejected(): void
    {
        Sanctum::actingAs(new User);
        $fields = ['title' => 'Test blog', 'post_type' => 'blog'];
        $this->postJson(self::URL, $fields + ['image_path' => 'other.jpg'])->assertUnprocessable();
        foreach ([
            UploadedFile::fake()->createWithContent('bad.jpg', 'invalid image'),
            UploadedFile::fake()->image('large.png')->size(5121),
            UploadedFile::fake()->image('wide.jpg', 8200, 10),
            UploadedFile::fake()->image('wrong.gif'),
        ] as $file) {
            $this->post(self::URL, $fields + ['image' => $file], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('image');
        }
        $this->assertSame([], Storage::disk('post_images')->allFiles());
        $this->assertSame(0, EventsBlog::count());
    }
}
