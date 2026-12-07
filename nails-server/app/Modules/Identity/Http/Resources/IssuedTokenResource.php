<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Data\IssuedToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Відповідь POST /api/v1/auth/token (арх. 7.3): токен показується лише тут, один раз.
 *
 * @property-read IssuedToken $resource
 */
final class IssuedTokenResource extends JsonResource
{
    public function __construct(private readonly IssuedToken $token, private readonly string $timezone)
    {
        parent::__construct($token);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Bearer-токен для заголовка `Authorization: Bearer <token>`. */
            'token' => $this->token->plainTextToken,
            'token_type' => 'Bearer',
            /**
             * Кінець строку дії (ковзний: сервер продовжує його, поки токеном користуються).
             *
             * @format date-time
             */
            'expires_at' => $this->token->expiresAt->setTimezone($this->timezone)->toIso8601String(),
            'tenant_id' => $this->token->tenantId,
        ];
    }
}
