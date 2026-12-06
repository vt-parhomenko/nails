<?php

namespace App\Modules\Booking\Http\Resources;

use App\Modules\Booking\Data\ManagedAppointment;
use Illuminate\Http\Request;

/**
 * Bootstrap-JSON острівця керування записом (сторінка /b/{code}, арх. 11.5; задача 1.3.3): вбудовується в HTML
 * елементом <script type="application/json" id="manage-bootstrap">. Форму розбирає resources/js/booking/manage/bootstrap.ts —
 * поля міняються разом.
 *
 * Сторінка не кешується (secret.url: no-store), тож тут є сам запис. Вікна для перенесення острівець бере з
 * /api/public/v1/b/{code}/days|slots — вони живі.
 */
final class ManagePageBootstrap
{
    /** id елемента з JSON у HTML. */
    public const string ELEMENT_ID = 'manage-bootstrap';

    /** Безпечне вбудовування в <script>, як у BookingPageBootstrap. */
    private const int JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @param  int  $horizonDays  горизонт запису із загальних правил (календар перенесення); 0 — правил немає
     */
    public static function json(ManagedAppointment $appointment, string $code, int $horizonDays, Request $request): string
    {
        return json_encode([
            // Відносний шлях: сторінка й публічний API на одному origin (арх. 7.2).
            'api_url' => '/api/public/v1/b/'.$code,
            'rules' => ['horizon_days' => $horizonDays],
            'appointment' => (new ManagedAppointmentResource($appointment))->toArray($request),
        ], self::JSON_FLAGS);
    }
}
