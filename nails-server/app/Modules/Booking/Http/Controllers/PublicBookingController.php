<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Actions\CreatePublicBooking;
use App\Modules\Booking\Exceptions\ClientBlocked;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Exceptions\TimeNotOffered;
use App\Modules\Booking\Http\Problems\ContactMaster;
use App\Modules\Booking\Http\Problems\SlotNotOffered;
use App\Modules\Booking\Http\Problems\SlotTaken;
use App\Modules\Booking\Http\Requests\CreatePublicBookingRequest;
use App\Modules\Booking\Http\Resources\PublicBookingResource;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Http\Middleware\EnsureIdempotency;
use App\Platform\Security\Turnstile\TurnstileVerdict;
use App\Platform\Security\Turnstile\TurnstileVerifier;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * POST /api/public/v1/{slug}/bookings (арх. 6.5, 7.5, 11.4).
 */
#[Group('Public booking')]
final class PublicBookingController
{
    /** Дія віджета Turnstile на сторінці запису (арх. 7.9). */
    public const string TURNSTILE_ACTION = 'booking';

    /**
     * Запис на послугу.
     *
     * Створює запис на обране вікно. Заголовок `Idempotency-Key` (UUID) обов'язковий: повтор із тим самим ключем і тим
     * самим тілом повертає збережену відповідь (заголовок `Idempotent-Replayed: true`), з іншим тілом — 422
     * `idempotency_key_reuse`. Невдалий запит (409, 422) ключ не займає. Перед записом сервер ще раз перевіряє вікно
     * під блокуванням: якщо його щойно зайняли — 409 `slot_taken` з `alternatives` (до трьох найближчих вікон); якщо
     * час вільний, але серед вікон, які пропонуються клієнту, його немає (ущільнення, мінімальний час, горизонт,
     * графік) — 409 `slot_not_offered` з тими самими `alternatives`. `contact_master` — запис онлайн неможливий, у
     * `contacts` — публічні контакти майстра. 503 — не вдалося перевірити Turnstile. Обмеження: 5 запитів за 10 хв з
     * однієї IP-адреси.
     *
     * @unauthenticated
     *
     * @throws SlotTaken
     * @throws SlotNotOffered
     * @throws ContactMaster
     * @throws ServiceUnavailableHttpException
     */
    public function store(
        CreatePublicBookingRequest $request,
        TurnstileVerifier $turnstile,
        CreatePublicBooking $book,
        TenantContext $context,
        TenantDirectory $tenants,
        DatabaseManager $db,
    ): JsonResponse {
        $tenantId = $context->requireTenantId();
        $idempotencyKey = $request->header(EnsureIdempotency::HEADER);

        // Після перевірки ідемпотентності (middleware) і до запису: повтор із тим самим ключем сюди вже не доходить,
        // а той самий ключ у siteverify робить повторну перевірку того самого токена безпечною (арх. 6.5, 7.8).
        $verdict = $turnstile->verify(
            $request->turnstileToken(),
            self::TURNSTILE_ACTION,
            $request->ip(),
            is_string($idempotencyKey) ? $idempotencyKey : null,
        );

        if ($verdict === TurnstileVerdict::Rejected) {
            throw ValidationException::withMessages(['turnstile_token' => __('booking.turnstile_failed')]);
        }

        if ($verdict === TurnstileVerdict::Unavailable) {
            throw new ServiceUnavailableHttpException(30);
        }

        try {
            $booked = $book->handle($db->connection(TenantDb::CONNECTION), $tenantId, $request->booking());
        } catch (SlotUnavailable $e) {
            throw new SlotTaken($e->alternatives, $tenants->timezone($tenantId) ?? 'UTC');
        } catch (TimeNotOffered $e) {
            throw new SlotNotOffered($e->alternatives, $tenants->timezone($tenantId) ?? 'UTC');
        } catch (ClientBlocked $e) {
            throw new ContactMaster($e->contacts);
        }

        return (new PublicBookingResource($booked))->response()->setStatusCode(201);
    }
}
