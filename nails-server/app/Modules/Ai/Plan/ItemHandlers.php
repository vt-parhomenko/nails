<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\Items\BlockClientHandler;
use App\Modules\Ai\Plan\Items\BroadcastHandler;
use App\Modules\Ai\Plan\Items\CancelAppointmentHandler;
use App\Modules\Ai\Plan\Items\CreateAppointmentHandler;
use App\Modules\Ai\Plan\Items\CreateClientHandler;
use App\Modules\Ai\Plan\Items\ItemHandler;
use App\Modules\Ai\Plan\Items\RescheduleAppointmentHandler;
use App\Modules\Ai\Plan\Items\ScheduleDayHandler;
use App\Modules\Ai\Plan\Items\UndoHandler;
use App\Modules\Ai\Plan\Items\WeeklyTemplateHandler;
use Illuminate\Contracts\Container\Container;

/**
 * Тип пункту плану → його обробник (задача 1.5.6). Обробники беруться з контейнера (залежності — Actions і контракти
 * модулів).
 */
final readonly class ItemHandlers
{
    public function __construct(private Container $container) {}

    public function for(PlanItemType $type): ItemHandler
    {
        /** @var ItemHandler */
        return $this->container->make(match ($type) {
            PlanItemType::CreateAppointment => CreateAppointmentHandler::class,
            PlanItemType::CancelAppointment => CancelAppointmentHandler::class,
            PlanItemType::RescheduleAppointment => RescheduleAppointmentHandler::class,
            PlanItemType::SetScheduleOverride, PlanItemType::SetDayOff, PlanItemType::BlockTime => ScheduleDayHandler::class,
            PlanItemType::SetWeeklyTemplate => WeeklyTemplateHandler::class,
            PlanItemType::CreateClient => CreateClientHandler::class,
            PlanItemType::BlockClient => BlockClientHandler::class,
            PlanItemType::SendBroadcast => BroadcastHandler::class,
            PlanItemType::Undo => UndoHandler::class,
        });
    }
}
