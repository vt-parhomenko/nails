<?php

namespace App\Modules\Messaging\Support;

use App\Modules\Messaging\Contracts\ChannelDriver;
use App\Modules\Messaging\Enums\ChannelKind;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Реєстр драйверів каналів (арх. 13.1): вид каналу → клас з config/channels.php (drivers). Драйвер створюється з
 * контейнера на кожен виклик — без стану між запитами Octane. Канал без драйвера вимкнено.
 */
final readonly class ChannelDrivers
{
    public function __construct(
        private Container $container,
        private Repository $config,
    ) {}

    public function for(ChannelKind $channel): ?ChannelDriver
    {
        $class = $this->config->get("channels.drivers.{$channel->value}");

        if ($class === null || $class === '') {
            return null;
        }

        $driver = is_string($class) ? $this->container->make($class) : null;

        if (! $driver instanceof ChannelDriver || $driver->kind() !== $channel) {
            throw new LogicException("The driver configured for the {$channel->value} channel is not its ChannelDriver.");
        }

        return $driver;
    }
}
