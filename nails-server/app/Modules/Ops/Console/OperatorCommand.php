<?php

namespace App\Modules\Ops\Console;

use App\Modules\Ops\Support\OpsAuditLog;
use App\Platform\Support\PhoneNumber;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Базовий клас команд консолі оператора (арх. 14.7): кожен виклик пишеться в ops_audit_log.
 *
 * Запис журналу робиться до виконання (якщо він не вдався — команда не виконується) і закривається кодом
 * завершення після неї, зокрема й тоді, коли команда впала. Вкладені виклики ($this->call()) журналюються
 * окремими рядками. Тому команди оператора потребують з'єднання pgsql_ops (сервіс ops, env/ops.env).
 *
 * У журнал потрапляють аргументи й опції самої команди. Телефони з $maskedPhoneInputs маскуються
 * (+380*****4567); секретів і згенерованих кодів серед аргументів бути не повинно.
 */
abstract class OperatorCommand extends Command
{
    /**
     * Імена аргументів і опцій (без «--»), значення яких — телефони.
     *
     * @var list<string>
     */
    protected array $maskedPhoneInputs = [];

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $audit = $this->laravel->make(OpsAuditLog::class);
        $entryId = $audit->start((string) $this->getName(), $this->auditArguments($input));
        $exitCode = self::FAILURE;

        try {
            $exitCode = parent::execute($input, $output);

            return $exitCode;
        } finally {
            try {
                $audit->finish($entryId, $exitCode);
            } catch (Throwable $e) {
                // Помилка закриття запису не має ховати результат чи виняток самої команди.
                report($e);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function auditArguments(InputInterface $input): array
    {
        $definition = $this->getNativeDefinition();
        $args = [];

        foreach ($definition->getArguments() as $argument) {
            $args[$argument->getName()] = $this->maskIfPhone($argument->getName(), $input->getArgument($argument->getName()));
        }

        foreach ($definition->getOptions() as $option) {
            $args['--'.$option->getName()] = $this->maskIfPhone($option->getName(), $input->getOption($option->getName()));
        }

        return $args;
    }

    private function maskIfPhone(string $name, mixed $value): mixed
    {
        if (! in_array($name, $this->maskedPhoneInputs, true) || ! is_string($value)) {
            return $value;
        }

        return PhoneNumber::mask($value);
    }
}
