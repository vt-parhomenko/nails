<?php

namespace App\Modules\Tenants\Http\Requests;

use App\Platform\Media\ImageProcessor;

/**
 * Перевірка завантаженого фото лендінгу й портфоліо (арх. 11.7): JPEG, PNG або WebP до MAX_KB, сторони від
 * ImageProcessor::MIN_SIDE до MAX_SIDE пікселів — розміри читаються із заголовка файлу, до декодування, тож «піксельна
 * бомба» до черги media не дійде. HEIC з iPhone не приймається (GD його не читає): застосунок надсилає JPEG.
 */
final class PhotoUploadRules
{
    /** Найбільший файл, КБ (upload_max_filesize = 8M, docker/php/app.ini). */
    public const int MAX_KB = 8192;

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return [
            'required',
            'file',
            'max:'.self::MAX_KB,
            'mimetypes:image/jpeg,image/png,image/webp',
            'dimensions:min_width='.ImageProcessor::MIN_SIDE.',min_height='.ImageProcessor::MIN_SIDE
                .',max_width='.ImageProcessor::MAX_SIDE.',max_height='.ImageProcessor::MAX_SIDE,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'photo.mimetypes' => (string) __('tenants.photo.format'),
            'photo.max' => (string) __('tenants.photo.size', ['max' => intdiv(self::MAX_KB, 1024)]),
            'photo.dimensions' => (string) __('tenants.photo.dimensions', ['min' => ImageProcessor::MIN_SIDE, 'max' => ImageProcessor::MAX_SIDE]),
        ];
    }
}
