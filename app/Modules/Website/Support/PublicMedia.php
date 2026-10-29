<?php

namespace App\Modules\Website\Support;

use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Public image payload: absolute URLs of the generated sizes only (no file
 * name, disk or internal id), falling back to the original when a
 * conversion has not been generated (photos uploaded before it existed).
 */
class PublicMedia
{
    public static function image(?Media $media, ?string $alt = null, array $sizes = ['thumb', 'medium', 'large']): ?array
    {
        if (! $media) {
            return null;
        }

        $original = $media->getFullUrl();
        $payload  = ['alt' => $media->getCustomProperty('alt') ?: $alt];

        foreach ($sizes as $size) {
            $payload[$size] = $media->hasGeneratedConversion($size) ? $media->getFullUrl($size) : $original;
        }

        return $payload;
    }
}
