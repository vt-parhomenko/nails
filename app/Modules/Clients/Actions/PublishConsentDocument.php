<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Enums\ConsentDocumentKind;
use App\Modules\Clients\Exceptions\ConsentVersionConflict;
use App\Modules\Clients\Models\ConsentDocument;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * Публікація тексту згоди або політики (consent:publish, арх. 4.1, 14.7, 15.2).
 *
 * Глобальна таблиця consent_documents, роль nails_app (лише SELECT і INSERT: опублікований текст незмінний).
 * Ідемпотентно: та сама версія з тим самим текстом — нічого не робить (false), з іншим — ConsentVersionConflict.
 * Реквізити тенанта в тексті — плейсхолдери, їх підставляє рендер на сторінці запису (1.1.6–1.1.7).
 */
final class PublishConsentDocument
{
    public const string VERSION_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z._-]{0,31}$/D';

    /**
     * @return array{id: string, sha256: string, published: bool} published = false, якщо версія вже була
     *
     * @throws ConsentVersionConflict
     */
    public function handle(ConsentDocumentKind $kind, string $locale, string $version, string $body): array
    {
        if (preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException("Invalid consent document version [{$version}].");
        }

        // Один і той самий текст має однаковий хеш незалежно від кінців рядків і хвостових порожніх рядків.
        $body = rtrim(str_replace(["\r\n", "\r"], "\n", $body))."\n";

        if (trim($body) === '') {
            throw new InvalidArgumentException('Consent document text is empty.');
        }

        $sha256 = hash('sha256', $body);

        $existing = $this->find($kind, $locale, $version);

        if ($existing === null) {
            try {
                $existing = ConsentDocument::query()->create([
                    'kind' => $kind,
                    'locale' => $locale,
                    'version' => $version,
                    'body_md' => $body,
                    'sha256' => $sha256,
                ]);

                return ['id' => $existing->id, 'sha256' => $sha256, 'published' => true];
            } catch (UniqueConstraintViolationException) {
                // Паралельна публікація тієї самої версії: далі порівнюємо з тим, що вона записала.
                $existing = $this->find($kind, $locale, $version) ?? throw new InvalidArgumentException('Consent document disappeared.');
            }
        }

        if (! hash_equals($existing->sha256, $sha256)) {
            throw ConsentVersionConflict::version($version);
        }

        return ['id' => $existing->id, 'sha256' => $sha256, 'published' => false];
    }

    private function find(ConsentDocumentKind $kind, string $locale, string $version): ?ConsentDocument
    {
        return ConsentDocument::query()
            ->where('kind', $kind->value)
            ->where('locale', $locale)
            ->where('version', $version)
            ->first();
    }
}
