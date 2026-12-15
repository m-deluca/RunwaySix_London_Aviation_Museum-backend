<?php

namespace App\Services;

use App\Models\EventsBlog;
use Illuminate\Http\UploadedFile;
use Illuminate\Image\ImageException;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PostImage
{
    private const PREFIX = 'uploads/events-blog/';

    public function store(UploadedFile $file): string
    {
        $dimensions = @getimagesize($file->getPathname());
        // Reject large compressed images before GD allocates a full pixel buffer.
        if (! $dimensions || $dimensions[0] * $dimensions[1] > 16000000
            || max($dimensions[0], $dimensions[1]) > 8192) {
            throw ValidationException::withMessages([
                'image' => 'Choose an image up to 16 megapixels and 8192 pixels per side.',
            ]);
        }

        // GD may need three full pixel buffers for EXIF rotation. Only raise the
        // local request's budget while processing, never the global PHP setting.
        $limit = ini_get('memory_limit');
        $bytesLimit = ini_parse_quantity($limit);
        $required = memory_get_usage(true) + 12 * $dimensions[0] * $dimensions[1] + 24 * 1024 * 1024;
        $raised = false;
        if ($bytesLimit > 0 && $required > $bytesLimit) {
            $raised = app()->environment('local', 'testing') && $required <= 256 * 1024 * 1024
                && @ini_set('memory_limit', '256M') !== false;
            if (! $raised) {
                throw ValidationException::withMessages(['image' => 'This photo needs more processing memory. Choose a smaller image.']);
            }
        }

        try {
            // Intervention auto-orients on decode. GD re-encodes without the original EXIF.
            $bytes = Image::fromUpload($file)->usingGd()->scale(1920, 1920)
                ->toWebp()->quality(82)->toBytes();
        } catch (ImageException $e) {
            throw ValidationException::withMessages([
                'image' => 'This image could not be processed. Try another JPEG, PNG or WebP.',
            ]);
        } finally {
            if ($raised) {
                ini_set('memory_limit', $limit);
            }
        }

        $name = Str::uuid().'.webp';
        $disk = Storage::disk('post_images');
        try {
            if (! $bytes || ! $disk->put($name, $bytes)) {
                throw new \RuntimeException('Unable to write post image.');
            }
        } catch (Throwable $e) {
            report($e);
            $this->discard(self::PREFIX.$name);
            throw ValidationException::withMessages(['image' => 'Unable to save the image. Please try again.']);
        }

        return self::PREFIX.$name;
    }

    public function discard(?string $path): void
    {
        // Never remove legacy images, arbitrary paths, or files needed by restorable posts.
        if (! $path || ! str_starts_with($path, self::PREFIX)) {
            return;
        }
        $name = substr($path, strlen(self::PREFIX));
        if (! preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\.webp\z/', $name)) {
            return;
        }

        try {
            if (! EventsBlog::withTrashed()->where('image_path', $path)->exists()) {
                Storage::disk('post_images')->delete($name);
            }
        } catch (Throwable $e) {
            // A cleanup failure must not make a committed update appear to have failed.
            report($e);
        }
    }
}
