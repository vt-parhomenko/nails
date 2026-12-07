<?php

namespace App\Platform\Realtime;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\Base64UrlSafe;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use LogicException;
use SensitiveParameter;

/**
 * JWT для хаба Mercure 1.x (арх. 7.7, спайк 1.1.S1): OAuth 2.0 access token за RFC 9068 — заголовок typ: at+jwt,
 * iss (ідентифікатор блоку issuer хаба), aud (resource_identifier хаба), sub, client_id, iat, exp, jti — і права
 * в authorization_details (RFC 9396) записами типу https://mercure.rocks/authorization-detail. Стара схема 0.x
 * (claim mercure.subscribe/publish) хабом 1.x без режиму сумісності не приймається.
 *
 * Підпис — HS256 (web-token/jwt-library), окремі ключі видавця й підписника: хаб перевіряє токен публікації лише
 * ключем видавця, а токен підписки — лише ключем підписника.
 */
final readonly class MercureTokens
{
    public const string AUTHORIZATION_DETAIL_TYPE = 'https://mercure.rocks/authorization-detail';

    public function __construct(
        private string $issuer,
        private string $audience,
        private string $publicUrl,
        #[SensitiveParameter] private ?string $publisherKey,
        #[SensitiveParameter] private ?string $subscriberKey,
        private int $subscriberTtl,
        private int $publisherTtl,
    ) {}

    /**
     * Токен підписника: лише subscribe і лише на передані матчери.
     *
     * @param  non-empty-list<TopicMatcher>  $topics
     */
    public function subscriber(string $subject, array $topics, ?CarbonImmutable $now = null): SubscriberToken
    {
        $now ??= CarbonImmutable::now();
        $expiresAt = $now->addSeconds($this->subscriberTtl);

        $token = $this->sign($this->key($this->subscriberKey, 'MERCURE_SUBSCRIBER_JWT_KEY'), $this->claims(
            subject: $subject,
            now: $now,
            expiresAt: $expiresAt,
            action: 'subscribe',
            topics: array_map(static fn (TopicMatcher $topic): array => $topic->toClaim(), $topics),
        ));

        return new SubscriberToken($token, $expiresAt, $this->publicUrl, $topics);
    }

    /**
     * Токен видавця (сервер): publish на будь-який топік. Живе кілька хвилин і створюється на кожну публікацію.
     */
    public function publisher(?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();

        return $this->sign($this->key($this->publisherKey, 'MERCURE_PUBLISHER_JWT_KEY'), $this->claims(
            subject: $this->issuer,
            now: $now,
            expiresAt: $now->addSeconds($this->publisherTtl),
            action: 'publish',
            topics: [['match' => '*', 'match_type' => TopicMatcher::EXACT]],
        ));
    }

    /**
     * @param  list<array{match: string, match_type: string}>  $topics
     * @return array<string, mixed>
     */
    private function claims(string $subject, CarbonImmutable $now, CarbonImmutable $expiresAt, string $action, array $topics): array
    {
        return [
            'iss' => $this->issuer,
            'sub' => $subject,
            'client_id' => $this->issuer,
            'aud' => $this->audience,
            'iat' => $now->getTimestamp(),
            'exp' => $expiresAt->getTimestamp(),
            'jti' => 'urn:uuid:'.Str::uuid(),
            'authorization_details' => [[
                'type' => self::AUTHORIZATION_DETAIL_TYPE,
                'actions' => [$action],
                'topics' => $topics,
            ]],
        ];
    }

    private function key(#[SensitiveParameter] ?string $key, string $variable): string
    {
        if ($key === null || $key === '') {
            throw new LogicException("Realtime is not configured: {$variable} is empty.");
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function sign(#[SensitiveParameter] string $key, array $claims): string
    {
        $jws = (new JWSBuilder(new AlgorithmManager([new HS256])))
            ->withPayload(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->addSignature(new JWK(['kty' => 'oct', 'k' => Base64UrlSafe::encodeUnpadded($key)]), ['alg' => 'HS256', 'typ' => 'at+jwt'])
            ->build();

        return (new CompactSerializer)->serialize($jws, 0);
    }
}
