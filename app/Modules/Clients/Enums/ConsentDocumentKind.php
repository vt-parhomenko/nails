<?php

namespace App\Modules\Clients\Enums;

/**
 * Вид шаблону документа (consent_documents.kind, арх. 4.1, 15.2).
 */
enum ConsentDocumentKind: string
{
    /** Згода на обробку персональних даних для запису й нагадувань. */
    case PdConsent = 'pd_consent';

    /** Політика конфіденційності. */
    case Privacy = 'privacy';
}
