<?php

use Tests\Support\Schema\Seed;

/*
 * consent:publish (задача 1.1.4, арх. 14.7, 15.2): нова версія тексту згоди під nails_app; опублікований текст
 * незмінний, тож повтор із тим самим текстом нічого не робить, а з іншим — відмова.
 */

function consentFile(string $body): string
{
    $path = tempnam(sys_get_temp_dir(), 'consent');
    file_put_contents($path, $body);

    return $path;
}

it('publishes the bundled consent text of the given version', function () {
    $this->artisan('consent:publish', ['version' => '2026-12-06'])
        ->expectsOutputToContain('Опубліковано pd_consent версії 2026-12-06 (uk)')
        ->assertSuccessful();

    $document = Seed::db()->table('consent_documents')->first();
    $source = (string) file_get_contents(resource_path('legal/uk/pd_consent/2026-12-06.md'));

    expect([$document->kind, $document->locale, $document->version])->toBe(['pd_consent', 'uk', '2026-12-06'])
        ->and($document->body_md)->toBe(rtrim($source)."\n")
        ->and($document->sha256)->toBe(hash('sha256', $document->body_md))
        ->and($document->body_md)->toContain('{{tenant_legal_name}}')
        ->and($document->published_at)->not->toBeNull();
});

it('does nothing when the same version is published again with the same text', function () {
    $this->artisan('consent:publish', ['version' => '2026-12-06'])->assertSuccessful();

    // Інші кінці рядків і хвостові порожні рядки — той самий текст.
    $file = consentFile(str_replace("\n", "\r\n", (string) file_get_contents(resource_path('legal/uk/pd_consent/2026-12-06.md')))."\r\n\r\n");

    $this->artisan('consent:publish', ['version' => '2026-12-06', '--file' => $file])
        ->expectsOutputToContain('уже опубліковано з тим самим текстом')
        ->assertSuccessful();

    expect(Seed::db()->table('consent_documents')->count())->toBe(1);
});

it('refuses to change a published version and publishes a changed text as a new version', function () {
    $this->artisan('consent:publish', ['version' => '1', '--file' => consentFile("Текст згоди v1\n")])->assertSuccessful();

    $this->artisan('consent:publish', ['version' => '1', '--file' => consentFile("Текст згоди, змінений\n")])
        ->expectsOutputToContain('уже опубліковано з іншим текстом')
        ->assertFailed();

    $this->artisan('consent:publish', ['version' => '2', '--file' => consentFile("Текст згоди, змінений\n")])->assertSuccessful();

    expect(Seed::db()->table('consent_documents')->orderBy('version')->pluck('body_md', 'version')->all())->toBe([
        '1' => "Текст згоди v1\n",
        '2' => "Текст згоди, змінений\n",
    ]);
});

it('publishes the privacy policy kind and other locales separately', function () {
    $file = consentFile("Політика\n");

    $this->artisan('consent:publish', ['version' => '1', '--kind' => 'privacy', '--file' => $file])->assertSuccessful();
    $this->artisan('consent:publish', ['version' => '1', '--kind' => 'pd_consent', '--file' => $file])->assertSuccessful();
    $this->artisan('consent:publish', ['version' => '1', '--kind' => 'pd_consent', '--locale' => 'en', '--file' => $file])->assertSuccessful();

    expect(Seed::db()->table('consent_documents')->count())->toBe(3);
});

it('rejects an unknown kind, a malformed version, an empty text or a missing file', function (array $arguments, string $message) {
    $this->artisan('consent:publish', $arguments)
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(Seed::db()->table('consent_documents')->count())->toBe(0);
})->with([
    'unknown kind' => [['version' => '1', '--kind' => 'terms'], 'pd_consent або privacy'],
    'malformed version' => [['version' => '../etc/passwd'], 'Неприпустима версія'],
    'missing bundled file' => [['version' => '1999-01-01'], 'Файл тексту не знайдено'],
    'missing file' => [['version' => '1', '--file' => '/nonexistent/consent.md'], 'Файл тексту не знайдено'],
]);

it('logs every publication attempt', function () {
    $this->artisan('consent:publish', ['version' => '2026-12-06'])->assertSuccessful();
    $this->artisan('consent:publish', ['version' => 'bad version'])->assertFailed();

    $entries = Seed::db()->table('ops_audit_log')->orderBy('id')->get();

    expect($entries->map(fn (object $e) => [$e->command, json_decode($e->args, true)['version'], $e->exit_code])->all())->toBe([
        ['consent:publish', '2026-12-06', 0],
        ['consent:publish', 'bad version', 1],
    ]);
});
