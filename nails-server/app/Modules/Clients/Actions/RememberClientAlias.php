<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Enums\ClientAliasSource;
use App\Modules\Clients\Events\ClientsChanged;
use App\Modules\Clients\Support\NameNormalizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Запам'ятати розмовну назву клієнта (арх. 4.5, 8.5.5, п. 7): майстер у картці агента обрав, що «Лена» — це Олена П.
 * Наступного разу пошук ставить цього клієнта першим (збіг назви важить найбільше). Повтор лише рахує вживання.
 * Нова назва дає ClientsChanged (після коміту): назва потрапляє в словник розпізнавання мовлення (арх. 8.3, 1.5.3).
 * Викликатиме PlanExecutor агента (1.5); пошук клієнтів у API вже враховує назви.
 */
final readonly class RememberClientAlias
{
    public function __construct(private Dispatcher $events) {}

    public function handle(Connection $db, string $tenantId, string $clientId, string $alias, ClientAliasSource $source = ClientAliasSource::StaffChoice): void
    {
        $normalized = NameNormalizer::normalize($alias);

        if ($normalized === '' || mb_strlen($normalized) > 60) {
            throw new InvalidArgumentException('A client alias must be 1–60 characters long.');
        }

        $row = $db->selectOne(<<<'SQL'
            insert into client_aliases as a (tenant_id, client_id, alias_normalized, source, uses, last_used_at, created_at)
            values (?, ?, ?, ?, 1, now(), now())
            on conflict (tenant_id, client_id, alias_normalized)
            do update set uses = a.uses + 1, last_used_at = now()
            returning (xmax = 0) as inserted
            SQL, [$tenantId, $clientId, $normalized, $source->value]);

        if ($row !== null && $row->inserted === true) {
            $this->events->dispatch(new ClientsChanged($tenantId, [$clientId]));
        }
    }
}
