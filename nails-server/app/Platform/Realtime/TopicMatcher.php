<?php

namespace App\Platform\Realtime;

/**
 * Матчер топіків Mercure 1.x (арх. 7.7): той самий об'єкт і в authorization_details токена ({match, match_type}), і в
 * параметрах підписки (match= — точний, match_urlpattern= — URL Pattern WHATWG, напр. …/s/:staff).
 */
final readonly class TopicMatcher
{
    public const string EXACT = 'exact';

    public const string URL_PATTERN = 'urlpattern';

    private function __construct(
        public string $match,
        public string $type,
    ) {}

    public static function exact(string $topic): self
    {
        return new self($topic, self::EXACT);
    }

    public static function urlPattern(string $pattern): self
    {
        return new self($pattern, self::URL_PATTERN);
    }

    /** Параметр запиту підписки: match або match_urlpattern. */
    public function queryParameter(): string
    {
        return $this->type === self::EXACT ? 'match' : 'match_urlpattern';
    }

    /**
     * Матчер у topics запису authorization_details.
     *
     * @return array{match: string, match_type: string}
     */
    public function toClaim(): array
    {
        return ['match' => $this->match, 'match_type' => $this->type];
    }
}
