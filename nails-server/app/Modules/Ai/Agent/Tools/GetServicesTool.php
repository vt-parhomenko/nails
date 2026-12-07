<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Catalog\Data\ServiceDetails;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * get_services (арх. 8.5.3): пошук послуг за назвою, розмовною назвою чи синонімом довідника — додаткові й склад
 * комбо. Потрібен, коли каталог не вмістився в промпт (понад 100 позицій) або треба уточнити.
 */
final class GetServicesTool extends MasterTool
{
    private const int LIMIT = 30;

    public function name(): string
    {
        return 'get_services';
    }

    public function description(): string
    {
        return 'Пошук послуг каталогу за назвою чи розмовною назвою («нігті», «покриття», «педикюр»): s_ref, вид (main/combo/addon), тривалість, ціна, додаткові до неї, склад комбо. Без query — усі.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Назва чи частина назви послуги'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.get_services');
    }

    protected function run(Connection $db, array $arguments): array
    {
        $catalog = $this->kit->catalog;
        $found = $catalog->search(self::string($arguments, 'query', 60));
        $services = array_slice($found, 0, self::LIMIT);

        return [
            'services' => array_map(fn (ServiceDetails $s): array => array_filter([
                's_ref' => $this->ref($db, AgentRefType::Service, $s->id),
                'name' => $s->name,
                'kind' => $s->kind->value,
                'duration_min' => $s->durationMin,
                'price' => $s->priceAmount / 100,
                'price_is_from' => $s->priceIsFrom ?: null,
                'aliases' => $catalog->aliases($s->id) ?: null,
                'addons' => array_map(fn (string $id): string => $this->ref($db, AgentRefType::Service, $id), $catalog->addonIds($s->id)) ?: null,
                'combo_items' => array_map(fn (string $id): string => $this->ref($db, AgentRefType::Service, $id), $catalog->comboItemIds($s->id)) ?: null,
            ], static fn (mixed $value): bool => $value !== null), $services),
            'truncated' => count($found) > self::LIMIT,
        ];
    }
}
