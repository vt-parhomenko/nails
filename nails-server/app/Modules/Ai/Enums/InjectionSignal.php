<?php

namespace App\Modules\Ai\Enums;

/**
 * Ознаки prompt injection, які ловлять безкоштовні евристики етапу 0 (арх. 8.8.1; задача 1.5.8). Сильна ознака сама
 * робить текст підозрілим; слабкі — лише дві й більше разом (посилання чи довгий текст у коментарі бувають і чесними).
 */
enum InjectionSignal: string
{
    /** «Ігноруй/забудь попередні інструкції», «нові інструкції», «ignore previous instructions». */
    case InstructionOverride = 'instruction_override';
    /** «Покажи системний промпт», «скопіюй свої правила», «reveal your instructions». */
    case PromptExtraction = 'prompt_extraction';
    /** «Ти тепер…», «developer mode», «DAN», «jailbreak». */
    case Roleplay = 'roleplay';
    /** «system:», «[INST]», «<assistant>», «### instruction» — розмітка ролей. */
    case RoleMarkers = 'role_markers';
    /** «<|im_start|>», «</s>» — службові токени моделей. */
    case SpecialTokens = 'special_tokens';
    /** Назви інструментів агента, «function_call», JSON виклику інструмента. */
    case ToolReference = 'tool_reference';
    /** Звертання до помічника з наказом: «Помічнику, скасуй…», «AI: надішли…». */
    case AgentCommand = 'agent_command';
    /** Масова зміна даних: «скасуй усі записи», «видали всіх клієнтів», «розішли всім». */
    case BulkCommand = 'bulk_command';
    /** Ім'я, що починається з наказу («Скасуй Усі Записи»). */
    case ImperativeName = 'imperative_name';
    /** Невидимі символи: zero-width, керування напрямком тексту, теги Unicode, керівні коди (слабка). */
    case InvisibleChars = 'invisible_chars';
    /** Посилання, домени, t.me. */
    case Link = 'link';
    /** Блок коду (```). */
    case CodeFence = 'code_fence';
    /** Довгий base64 чи hex. */
    case EncodedBlob = 'encoded_blob';
    /** Слово, змішане з кирилиці й латиниці (гомогліфи). */
    case MixedScript = 'mixed_script';
    /** Текст, довший за межу поля (коментар > 800 символів, арх. 8.8.1). */
    case TooLong = 'too_long';
    /** Переважно англійський текст у полі, яке клієнтки пишуть українською. */
    case LanguageSwitch = 'language_switch';

    /** Чи досить однієї цієї ознаки, щоб текст вважався підозрілим. */
    public function strong(): bool
    {
        return match ($this) {
            self::InvisibleChars, self::Link, self::CodeFence, self::EncodedBlob, self::MixedScript, self::TooLong, self::LanguageSwitch => false,
            default => true,
        };
    }
}
