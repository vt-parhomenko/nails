<?php

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\MissingTenantContext;
use App\Platform\Tenancy\Exceptions\TenantMismatch;
use Closure;
use Illuminate\Container\Attributes\Scoped;

/**
 * Поточний тенант і актор (арх. 5.4).
 *
 * Scoped: контейнер створює новий екземпляр на кожен запит Octane і на кожну задачу черги,
 * тож на старті будь-якої операції контекст порожній. Тенант для доступу до даних береться
 * лише звідси (і з явного tenantId задачі), а не з Laravel Context — той лише для логів.
 */
#[Scoped]
final class TenantContext
{
    private ?string $tenantId = null;

    private ?Actor $actor = null;

    /**
     * Прив'язує контекст до тенанта. Повторний виклик з тим самим тенантом лише оновлює актора;
     * інший тенант — помилка: щоб перемкнутися, контекст треба явно очистити.
     */
    public function set(string $tenantId, ?Actor $actor = null): void
    {
        self::assertValidId($tenantId);

        if ($this->tenantId !== null && $this->tenantId !== $tenantId) {
            throw TenantMismatch::context();
        }

        $this->tenantId = $tenantId;
        $this->actor = $actor ?? $this->actor;
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->actor = null;
    }

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }

    public function requireTenantId(): string
    {
        return $this->tenantId ?? throw MissingTenantContext::make();
    }

    public function hasTenant(): bool
    {
        return $this->tenantId !== null;
    }

    public function actor(): ?Actor
    {
        return $this->actor;
    }

    /**
     * Прив'язує порожній контекст до тенанта на час $fn (запит, задача) і після нього знову очищає —
     * навіть якщо контейнер з якоїсь причини не скине scoped-екземпляр. Якщо контекст уже належить
     * тому самому тенанту — лише виконує $fn; іншому — помилка.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $fn
     * @return TResult
     */
    public function scope(string $tenantId, Closure $fn, ?Actor $actor = null): mixed
    {
        self::assertValidId($tenantId);

        if ($this->tenantId === $tenantId) {
            return $fn();
        }

        if ($this->tenantId !== null) {
            throw TenantMismatch::context();
        }

        $this->tenantId = $tenantId;
        $this->actor = $actor;

        try {
            return $fn();
        } finally {
            $this->clear();
        }
    }

    /**
     * Те саме для системного коду (задачі, консоль): якщо контекст порожній, актор — system.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $fn
     * @return TResult
     */
    public function within(string $tenantId, Closure $fn): mixed
    {
        return $this->scope($tenantId, $fn, Actor::system());
    }

    /**
     * Лише канонічний UUID у нижньому регістрі — так його повертає PostgreSQL. Інакше рядкове
     * порівняння з current_setting() і з tenant_id моделей давало б хибні розбіжності.
     */
    public static function isValidId(mixed $tenantId): bool
    {
        return is_string($tenantId)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $tenantId) === 1;
    }

    public static function assertValidId(mixed $tenantId): void
    {
        if (! self::isValidId($tenantId)) {
            throw MissingTenantContext::invalidId();
        }
    }
}
