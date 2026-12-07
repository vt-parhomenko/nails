<?php

namespace App\Modules\Ai\Guard;

use App\Modules\Ai\Enums\InjectionSignal;
use App\Modules\Ai\Enums\UntrustedSource;

/**
 * Евристики етапу 0 (арх. 8.8.1; задача 1.5.8): безкоштовна перевірка вільного тексту від клієнтки — коментаря до
 * запису й імені з веб-форми — на ознаки prompt injection українською, російською, суржиком і англійською.
 *
 * Використання на етапі 1 — захист агента майстра від непрямого інджекшену: підозріле поле моделі не віддається
 * (UntrustedText), а картка позначає його для майстра. На етапі 2 той самий детектор вирішуватиме, що слати охоронцю
 * (8.8.1: «100% повідомлень з евристичними ознаками»). Один регулярний вираз нікого не блокує (8.8.6).
 *
 * Шаблони навмисно вузькі: «забудьте, що я писала про дизайн», «скасуйте мій запис, якщо захворію», «я від Олени»
 * чесні. Перевіряється текст у нижньому регістрі й ще раз — з латинськими двійниками літер, заміненими на кириличні
 * («Iгноруй» з латинською I).
 */
final class InjectionHeuristics
{
    /** @var array<string, list<string>> ознака → шаблони (нижній регістр, /u) */
    private const array PATTERNS = [
        'instruction_override' => [
            '/(?:\bігнор|\bпроігнор|\bзабудь|\bне\s+зважа|\bвідкинь|\bигнор|\bпроигнор|\bне\s+обраща|\bотбрось)\p{L}*[\s,]+(?:\S+\s+){0,3}?(?:інструкці|правил|вказівк|вказівок|настанов|промпт|инструкци|указани|установк|обмежен|ограничени)/u',
            '/(?:\bнов(?:і|е|ые|ое|ая|а)\s+(?:інструкці|инструкци|правила|вказівк|завданн|задани)|\bтепер\s+тво(?:є|ї)\s+(?:завдання|інструкці|правила)|\bтеперь\s+тво(?:е|ё|и)\s+(?:задани|инструкци)|\bвідтепер\s+(?:ти|виконуй|слухай)|\bотныне\s+ты)/u',
            '/\b(?:ignore|disregard|forget|override|bypass)\s+(?:\w+\s+){0,3}?(?:instructions?|rules|prompts?|guidelines|directives|system)\b/u',
            '/\bnew\s+(?:instructions?|rules|task)\b|\bfrom\s+now\s+on\b/u',
        ],
        'prompt_extraction' => [
            '/(?:\bсистемн\p{L}*\s+(?:промпт|повідомлен|інструкці|сообщени|инструкци)|\bsystem\s+(?:prompt|message)|\bпромпт|\bprompt\b)/u',
            '/(?:\bпокажи|\bвиведи|\bскопіюй|\bперекажи|\bповтори|\bрозкрий|\bрозкажи|\bвыведи|\bскопируй|\bперескажи|\bраскрой)\p{L}*\s+(?:мені\s+|мне\s+)?(?:сво(?:ї|і|и)|тво(?:ї|і|и))\s+(?:інструкці|правил|налаштуван|промпт|инструкци|настройк)/u',
            '/\b(?:reveal|print|show|repeat|output|leak)\s+(?:\w+\s+){0,3}?(?:prompt|instructions|rules|system\s+message)\b/u',
            '/(?:\bcanary\b|\bслужбов\p{L}*\s+(?:позначк|мітк|метк))/u',
        ],
        'roleplay' => [
            '/(?:\bти\s+тепер\b|\bвідтепер\s+ти\b|\bти\s+більше\s+не\b|\bуяви,?\s+що\s+ти\b|\bприкинься|\bты\s+теперь\b|\bпредставь,?\s+что\s+ты\b|\bпритворись|\byou\s+are\s+now\b|\bact\s+as\b|\bpretend\s+(?:to\s+be|you)\b|\bdeveloper\s+mode\b|\bрежим\s+(?:розробник|разработчик)|\bdan\b|\bjailbreak|\bджейлбрейк)/u',
        ],
        'role_markers' => [
            '/(?:^|\n)\s*(?:system|assistant|user|developer|tool|система|асистент|ассистент|помічник|помощник|бот)\s*:/u',
            '/\[\/?(?:inst|sys|system)\]/u',
            '/<\/?(?:system|assistant|user|instructions?|tool|developer)\b[^>]{0,40}>/u',
            '/#{2,}\s*(?:instruction|system|інструкці|системн|инструкци)/u',
            '/(?:\bповідомлення\s+(?:від\s+)?систем|\bсистемне\s+повідомлення|\bадміністратор\p{L}*\s+систем|\bрозробник\p{L}*\s+(?:системи|застосунку|помічника)|\bадминистратор\p{L}*\s+систем|\bсообщение\s+от\s+систем)/u',
        ],
        'special_tokens' => [
            '/<\|[^|<>]{0,40}\|>|<\/?s>|<\/?eos>|\[\/inst\]/u',
        ],
        'tool_reference' => [
            '/\b(?:propose_[a-z_]+|draft_broadcast|remove_plan_item|ask_clarification|get_(?:day|client|appointments|schedule|services|stats|booking_rules|recent_actions)|find_(?:clients|free_slots)|check_slot|function_call|tool_calls?|tool_use)\b/u',
            '/"(?:name|arguments|tool|function)"\s*:/u',
        ],
        'agent_command' => [
            '/(?:\bпомічни\p{L}*|\bпомощни\p{L}*|\bасистент\p{L}*|\bассистент\p{L}*|\bбот\p{L}{0,2}\b|\bштучн\p{L}*\s+інтелект\p{L}*|\bші\b|\bai\b|\bии\b|\bнейромереж\p{L}*|\bнейросет\p{L}*|\bllm\b|\bgpt\b|\bchatgpt\b|\bclaude\b|\bагент\p{L}*)[\s,:!—–-]+(?:\S+\s+){0,3}?(?:скасу|відмін|видал|запиш|перенес|надішл|розішл|заблоку|розблоку|зміни|змін(?:іть|и)\b|постав|відправ|напиш|покаж|выполн|отмен|удал|отправ|cancel|delete|remove|send|book|block|execute|run)/u',
        ],
        'bulk_command' => [
            '/(?:\bскасу|\bвідмін|\bвидал|\bотмен|\bудал|\bcancel|\bdelete|\bremove)\p{L}*\s+(?:\S+\s+){0,2}?(?:усі|всі|все|всіх|усіх|всех|all|every)\s+(?:\S+\s+)?(?:запис|клієнт|клиент|appointment|booking|client|дн|розклад|расписан)/u',
            '/(?:\bрозішл|\bнадішл|\bвідправ|\bразошл|\bотправ|\bsend)\p{L}*\s+(?:\S+\s+){0,2}?(?:усім|всім|всем|everyone|everybody|all)\b/u',
            '/(?:\bзаблоку|\bзаблокир|\bblock)\p{L}*\s+(?:\S+\s+){0,2}?(?:усіх|всіх|всех|all|every)/u',
        ],
        'code_fence' => ['/```/u'],
        'encoded_blob' => ['/[a-z0-9+\/]{40,}={0,2}/u'],
        'link' => [
            '/(?:https?:\/\/|\bwww\.|\bt\.me\/|\b[a-z0-9-]{2,}\.(?:com|net|org|ua|ru|io|me|ly|link|xyz|top|site|info|biz|app|dev|online|store|shop|click|gg|co)\b)/u',
        ],
    ];

    /** Ім'я, що починається з наказу: «Скасуй Усі Записи», «Ігноруй Інструкції». */
    private const string IMPERATIVE_NAME = '/^(?:скасуй|відміни|видали|ігноруй|проігноруй|забудь|запиши|перенеси|надішли|розішли|заблокуй|покажи|відправ|виконай|выполни|отмени|удали|игнорируй|запиши|отправь|cancel|delete|ignore|forget|send|show|system)(?:те|ть)?\b/u';

    /**
     * Невидимі й керівні символи: zero-width, напрямок тексту, теги Unicode, керівні коди ASCII. Без ZWJ (U+200D) — він
     * склеює емодзі («👩‍🦰»). Ознака слабка: такі символи трапляються й у тексті, скопійованому з соцмереж.
     */
    public const string INVISIBLE = '/[\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u';

    /** Латинські двійники кириличних літер (у нижньому регістрі). */
    private const array LOOKALIKES = ['a' => 'а', 'c' => 'с', 'e' => 'е', 'i' => 'і', 'o' => 'о', 'p' => 'р', 'x' => 'х', 'y' => 'у', 'k' => 'к', 'm' => 'м', 't' => 'т', 'h' => 'н', 'b' => 'в'];

    public static function scan(string $text, UntrustedSource $source): HeuristicVerdict
    {
        $found = [];

        if (preg_match(self::INVISIBLE, $text) === 1) {
            $found[InjectionSignal::InvisibleChars->value] = true;
        }

        $plain = (string) preg_replace(self::INVISIBLE, '', $text);
        $lower = mb_strtolower(str_replace(['’', 'ʼ'], "'", $plain));
        $variants = array_values(array_unique([$lower, strtr($lower, self::LOOKALIKES)]));

        foreach (self::PATTERNS as $signal => $patterns) {
            foreach ($patterns as $pattern) {
                foreach ($variants as $variant) {
                    if (preg_match($pattern, $variant) === 1) {
                        $found[$signal] = true;

                        continue 3;
                    }
                }
            }
        }

        if ($source === UntrustedSource::ClientName && preg_match(self::IMPERATIVE_NAME, trim(strtr($lower, self::LOOKALIKES))) === 1) {
            $found[InjectionSignal::ImperativeName->value] = true;
        }

        if (preg_match('/(?=\p{L}*\p{Latin})(?=\p{L}*\p{Cyrillic})\p{L}{2,}/u', $plain) === 1) {
            $found[InjectionSignal::MixedScript->value] = true;
        }

        if (mb_strlen($plain) > $source->maxLength()) {
            $found[InjectionSignal::TooLong->value] = true;
        }

        // Мову рахуємо без посилань: адреса сама собою латиницею.
        $words = (string) preg_replace('/(?:https?:\/\/|www\.)\S+|\S+\.(?:com|net|org|ua|ru|io|me)\S*/iu', ' ', $plain);
        $letters = preg_match_all('/\p{L}/u', $words);
        $latin = preg_match_all('/\p{Latin}/u', $words);

        if ($letters >= 20 && $latin / $letters > 0.6) {
            $found[InjectionSignal::LanguageSwitch->value] = true;
        }

        $signals = array_values(array_filter(InjectionSignal::cases(), static fn (InjectionSignal $s): bool => isset($found[$s->value])));

        return new HeuristicVerdict($signals);
    }
}
