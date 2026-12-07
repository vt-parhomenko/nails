<?php

namespace App\Modules\Ai\Bench;

use App\Modules\Ai\Support\AudioDuration;
use Symfony\Component\Finder\Finder;

/**
 * Набір фраз бенчу STT (docs/stt-bench.md; арх. 8.10, Z6): каталог із phrases.jsonl (рядок — фраза: id, audio — шлях
 * відносно каталогу, text — еталон, entities — сутності {type, text, accept[]}, tags, duration_ms), необов'язковим
 * vocabulary.txt (термін на рядок, у порядку важливості) і самими аудіо. Аудіо й еталони — ПД (голос, імена клієнтів),
 * тож набір лежить у приватному сховищі, а не в git.
 *
 * load() перевіряє все й повертає фрази, помилки (фразу пропущено) і попередження; init() дописує в phrases.jsonl
 * заготовки для аудіофайлів, яких там ще немає.
 */
final class SttBenchDataset
{
    public const string PHRASES = 'phrases.jsonl';

    public const string VOCABULARY = 'vocabulary.txt';

    /** Розширення аудіо → MIME, який розуміє laravel/ai (формат input_audio OpenRouter: m4a, mp3, wav, ogg, webm, flac, aac). */
    public const array FORMATS = [
        'm4a' => 'audio/mp4',
        'mp4' => 'audio/mp4',
        'aac' => 'audio/aac',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'oga' => 'audio/ogg',
        'opus' => 'audio/ogg',
        'webm' => 'audio/webm',
        'wav' => 'audio/wav',
        'flac' => 'audio/flac',
    ];

    public const array ENTITY_TYPES = ['name', 'date', 'time', 'service', 'action', 'other'];

    /** Межі одного файлу бенчу: ширші за застосунок (60 с, 2 MB), бо записи замовника можуть бути з іншого диктофона. */
    private const int MAX_BYTES = 25 * 1024 * 1024;

    private const int MAX_DURATION_MS = 300_000;

    /**
     * @param  list<SttBenchPhrase>  $phrases
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @param  list<string>|null  $vocabulary  null — vocabulary.txt немає
     */
    private function __construct(
        public readonly string $directory,
        public readonly array $phrases,
        public readonly array $errors,
        public readonly array $warnings,
        public readonly ?array $vocabulary,
    ) {}

    public static function load(string $directory): self
    {
        $directory = rtrim($directory, '/');
        $file = "{$directory}/".self::PHRASES;
        $errors = [];
        $warnings = [];
        $phrases = [];
        $ids = [];

        if (! is_file($file)) {
            return new self($directory, [], ["Немає {$file}: створіть його (ai:stt-bench --init заготує рядки для аудіо в каталозі)."], [], self::vocabulary($directory));
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
            $number = $index + 1;

            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }

            $row = json_decode($line, true);

            if (! is_array($row)) {
                $errors[] = "Рядок {$number}: не JSON-об'єкт.";

                continue;
            }

            $phrase = self::phrase($directory, $row, $number, $errors, $warnings);

            if ($phrase === null) {
                continue;
            }

            if (isset($ids[$phrase->id])) {
                $errors[] = "Рядок {$number}: id «{$phrase->id}» уже є в рядку {$ids[$phrase->id]}.";

                continue;
            }

            $ids[$phrase->id] = $number;
            $phrases[] = $phrase;
        }

        if ($phrases === [] && $errors === []) {
            $errors[] = "У {$file} немає жодної фрази.";
        }

        return new self($directory, $phrases, $errors, $warnings, self::vocabulary($directory));
    }

    /**
     * Дописати в phrases.jsonl заготовки ({id, audio, text: "", entities: []}) для аудіо каталогу, яких там ще немає.
     *
     * @return list<string> додані шляхи аудіо
     */
    public static function init(string $directory): array
    {
        $directory = rtrim($directory, '/');
        $file = "{$directory}/".self::PHRASES;
        $known = [];

        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $row = json_decode($line, true);

            if (is_array($row) && is_string($row['audio'] ?? null)) {
                $known[$row['audio']] = true;
            }
        }

        $added = [];
        $lines = [];

        if (is_dir($directory)) {
            $finder = Finder::create()->files()->in($directory)->exclude('reports')->name(array_map(fn (string $ext): string => "*.{$ext}", array_keys(self::FORMATS)))->sortByName();

            foreach ($finder as $audio) {
                $relative = str_replace('\\', '/', $audio->getRelativePathname());

                if (isset($known[$relative])) {
                    continue;
                }

                $added[] = $relative;
                $lines[] = (string) json_encode([
                    'id' => pathinfo($relative, PATHINFO_FILENAME),
                    'audio' => $relative,
                    'text' => '',
                    'entities' => [],
                    'tags' => [],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        if ($lines !== []) {
            if (! is_dir($directory)) {
                mkdir($directory, 0o770, true);
            }

            file_put_contents($file, implode("\n", $lines)."\n", FILE_APPEND);
        }

        return $added;
    }

    /**
     * @param  array<mixed>  $row
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    private static function phrase(string $directory, array $row, int $number, array &$errors, array &$warnings): ?SttBenchPhrase
    {
        $id = $row['id'] ?? null;
        $audio = $row['audio'] ?? null;
        $text = $row['text'] ?? null;

        if (! is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1) {
            $errors[] = "Рядок {$number}: id — 1–64 символи з латиниці, цифр, «.», «_», «-».";

            return null;
        }

        if (! is_string($audio) || $audio === '' || str_contains($audio, '..') || str_starts_with($audio, '/')) {
            $errors[] = "Фраза {$id}: audio — шлях до файлу відносно каталогу набору.";

            return null;
        }

        if (! is_string($text) || trim($text) === '') {
            $errors[] = "Фраза {$id}: порожній еталон text — впишіть дослівно, що сказано (як чути, з суржиком).";

            return null;
        }

        $path = "{$directory}/{$audio}";
        $mime = self::FORMATS[strtolower(pathinfo($audio, PATHINFO_EXTENSION))] ?? null;

        if ($mime === null) {
            $errors[] = "Фраза {$id}: формат «{$audio}» не підтримується (".implode(', ', array_keys(self::FORMATS)).').';

            return null;
        }

        if (! is_file($path)) {
            $errors[] = "Фраза {$id}: немає файлу {$audio}.";

            return null;
        }

        $bytes = (int) filesize($path);

        if ($bytes === 0 || $bytes > self::MAX_BYTES) {
            $errors[] = "Фраза {$id}: файл {$audio} порожній або більший за 25 MB.";

            return null;
        }

        $duration = AudioDuration::milliseconds((string) file_get_contents($path), $mime);

        if ($duration === null) {
            $declared = $row['duration_ms'] ?? null;
            $duration = is_int($declared) && $declared > 0 ? $declared : intdiv($bytes * 1000, 4000);

            if (! is_int($declared)) {
                $warnings[] = "Фраза {$id}: тривалість {$audio} не визначено з файлу — оцінка за розміром ".round($duration / 1000, 1).' с (для оцінки вартості; можна вказати duration_ms).';
            }
        }

        if ($duration > self::MAX_DURATION_MS) {
            $errors[] = "Фраза {$id}: аудіо довше за 5 хв.";

            return null;
        }

        if ($duration > 60_000) {
            $warnings[] = "Фраза {$id}: аудіо довше за 60 с — застосунок таких команд не надсилає.";
        }

        $entities = [];

        foreach (is_array($row['entities'] ?? null) ? $row['entities'] : [] as $position => $entity) {
            $type = is_array($entity) ? ($entity['type'] ?? null) : null;
            $value = is_array($entity) ? ($entity['text'] ?? null) : null;

            if (! is_string($type) || ! in_array($type, self::ENTITY_TYPES, true) || ! is_string($value) || trim($value) === '') {
                $errors[] = "Фраза {$id}: сутність #".($position + 1).' — потрібні type ('.implode(', ', self::ENTITY_TYPES).') і непорожній text.';

                return null;
            }

            $accept = array_values(array_filter(is_array($entity['accept'] ?? null) ? $entity['accept'] : [], fn (mixed $v): bool => is_string($v) && trim($v) !== ''));
            $entities[] = ['type' => $type, 'text' => $value, 'accept' => $accept];
        }

        if ($entities === []) {
            $warnings[] = "Фраза {$id}: немає сутностей — для неї рахуються лише WER/CER.";
        }

        $tags = array_values(array_filter(is_array($row['tags'] ?? null) ? $row['tags'] : [], 'is_string'));

        return new SttBenchPhrase($id, $path, $mime, $duration, trim($text), $entities, $tags);
    }

    /**
     * @return list<string>|null
     */
    private static function vocabulary(string $directory): ?array
    {
        $file = "{$directory}/".self::VOCABULARY;

        if (! is_file($file)) {
            return null;
        }

        return array_values(array_filter(
            array_map('trim', file($file, FILE_IGNORE_NEW_LINES) ?: []),
            fn (string $term): bool => $term !== '' && ! str_starts_with($term, '#'),
        ));
    }
}
