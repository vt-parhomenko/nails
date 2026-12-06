<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Clients\Actions\PublishConsentDocument;
use App\Modules\Clients\Enums\ConsentDocumentKind;
use App\Modules\Clients\Exceptions\ConsentVersionConflict;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\LegalTexts;

/**
 * consent:publish (арх. 14.7, 15.2): публікує текст згоди (pd_consent) або політики (privacy) як нову версію.
 *
 * Версія — аргумент, а не опція --version: її зайняла глобальна опція Artisan (версія застосунку).
 * Текст береться з resources/legal/{locale}/{kind}/{version}.md або з --file. Працює під nails_app, який має
 * на consent_documents лише SELECT і INSERT. Повтор із тим самим текстом нічого не змінює; з іншим — помилка.
 *
 *   docker compose run --rm ops consent:publish 2026-12-06
 */
final class ConsentPublishCommand extends OperatorCommand
{
    protected $signature = 'consent:publish
        {version : Версія тексту, наприклад 2026-12-06}
        {--kind=pd_consent : pd_consent або privacy}
        {--locale=uk : Мова тексту}
        {--file= : Шлях до Markdown-файлу замість текстів у resources/legal}';

    protected $description = 'Опублікувати нову версію тексту згоди або політики';

    public function handle(PublishConsentDocument $publish): int
    {
        $kind = ConsentDocumentKind::tryFrom((string) $this->option('kind'));
        $version = (string) $this->argument('version');
        $locale = (string) $this->option('locale');

        if ($kind === null || preg_match('/^[a-z]{2}$/D', $locale) !== 1) {
            $this->components->error(__('ops.consent_publish.invalid_kind'));

            return self::FAILURE;
        }

        if (preg_match(PublishConsentDocument::VERSION_PATTERN, $version) !== 1) {
            $this->components->error(__('ops.consent_publish.invalid_version', ['version' => $version]));

            return self::FAILURE;
        }

        $path = $this->option('file') !== null
            ? (string) $this->option('file')
            : LegalTexts::path($kind->value, $locale, $version);

        if (! is_file($path) || ! is_readable($path)) {
            $this->components->error(__('ops.consent_publish.file_missing', ['path' => $path]));

            return self::FAILURE;
        }

        $replace = ['kind' => $kind->value, 'version' => $version, 'locale' => $locale];

        try {
            $result = $publish->handle($kind, $locale, $version, (string) file_get_contents($path));
        } catch (ConsentVersionConflict) {
            $this->components->error(__('ops.consent_publish.conflict', $replace));

            return self::FAILURE;
        }

        $this->components->info($result['published']
            ? __('ops.consent_publish.published', $replace + ['sha' => $result['sha256']])
            : __('ops.consent_publish.already_published', $replace));

        return self::SUCCESS;
    }
}
