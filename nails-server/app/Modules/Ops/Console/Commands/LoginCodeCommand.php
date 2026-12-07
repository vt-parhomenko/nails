<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Identity\Actions\IssueLoginCode;
use App\Modules\Identity\Exceptions\LoginNotAllowed;
use App\Modules\Ops\Console\OperatorCommand;
use App\Platform\Support\PhoneNumber;

/**
 * auth:login-code (арх. 7.3, 14.7): одноразовий код входу майстра на 15 хв, поки SMS (TurboSMS) не налаштовано.
 * Код вводиться в застосунку на тому самому екрані, що й SMS-код. Працює під nails_app: users — глобальна таблиця.
 *
 * Код друкується лише в термінал: у журнал (ops_audit_log, логи) він не потрапляє, телефон там замасковано.
 *
 *   docker compose run --rm ops auth:login-code +380671234567
 */
final class LoginCodeCommand extends OperatorCommand
{
    protected $signature = 'auth:login-code {phone : Телефон майстра}';

    protected $description = 'Видати одноразовий код входу майстра (пілот без SMS)';

    protected array $maskedPhoneInputs = ['phone'];

    public function handle(IssueLoginCode $issueLoginCode): int
    {
        $phone = PhoneNumber::normalizeUaMobile((string) $this->argument('phone'));

        if ($phone === null) {
            $this->components->error(__('ops.login_code.invalid_phone'));

            return self::FAILURE;
        }

        try {
            $issued = $issueLoginCode->handle($phone);
        } catch (LoginNotAllowed $e) {
            $this->components->error(__($e->reason === LoginNotAllowed::USER_DISABLED
                ? 'ops.login_code.user_disabled'
                : 'ops.login_code.unknown_phone'));

            return self::FAILURE;
        }

        $this->components->info(__('ops.login_code.issued', [
            'phone' => $phone,
            'code' => $issued['code'],
            'minutes' => $issued['ttl_minutes'],
        ]));

        return self::SUCCESS;
    }
}
