<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Tenants\Actions\CreateTenant;
use App\Modules\Tenants\Data\CreatedTenant;
use App\Modules\Tenants\Data\NewTenant;
use App\Modules\Tenants\Enums\TenantMode;
use App\Modules\Tenants\Exceptions\TenantAlreadyExists;
use App\Modules\Tenants\Support\TenantSlug;
use App\Platform\Support\PhoneNumber;
use App\Platform\Tenancy\OpsDb;
use DateTimeZone;
use Illuminate\Database\Connection;

/**
 * tenant:create (арх. 14.7): тенант, власник, членство, запис staff, дефолтні правила запису й тижневий
 * шаблон-заглушка — атомарно в одній транзакції pgsql_ops (nails_app не може вставити тенанта, арх. 5.5).
 *
 *   docker compose run --rm ops tenant:create --name="Олена Манікюр" --slug=olena-nails --owner-phone=+380671234567
 */
final class TenantCreateCommand extends OperatorCommand
{
    protected $signature = 'tenant:create
        {--name= : Назва тенанта (майстра або студії)}
        {--slug= : Адреса сторінки запису: 3–40 символів a-z, 0-9 і дефіс}
        {--owner-phone= : Телефон власника — за ним він входить у застосунок}
        {--owner-name= : Ім\'я власника (за замовчуванням — назва тенанта)}
        {--mode=solo : solo або studio}
        {--timezone=Europe/Kyiv : Часовий пояс IANA}';

    protected $description = 'Створити тенант із власником, правилами запису й тижневим шаблоном';

    protected array $maskedPhoneInputs = ['owner-phone'];

    public function handle(OpsDb $opsDb, CreateTenant $createTenant): int
    {
        $data = $this->validated();

        if ($data === null) {
            return self::FAILURE;
        }

        try {
            /** @var CreatedTenant $created */
            $created = $opsDb->run(fn (Connection $db): CreatedTenant => $createTenant->handle($db, $data));
        } catch (TenantAlreadyExists) {
            $this->components->error(__('ops.tenant_create.slug_taken', ['slug' => $data->slug]));

            return self::FAILURE;
        }

        $this->components->info(__('ops.tenant_create.created', ['name' => $data->name]));
        $this->components->twoColumnDetail('tenant_id', $created->tenantId);
        $this->components->twoColumnDetail('slug', $data->slug);
        $this->components->twoColumnDetail('owner user_id', $created->ownerUserId.' ('.__(
            $created->ownerCreated ? 'ops.tenant_create.owner_created' : 'ops.tenant_create.owner_existing',
        ).')');
        $this->components->twoColumnDetail('staff_id', $created->staffId);
        $this->components->twoColumnDetail('membership_id', $created->membershipId);
        $this->components->twoColumnDetail('schedule valid_from', $created->scheduleValidFrom);
        $this->newLine();
        $this->line(__('ops.tenant_create.next_steps', [
            'url' => config()->string('app.public_url').'/'.$data->slug.'/book',
            'phone' => $data->ownerPhoneE164,
        ]));

        return self::SUCCESS;
    }

    private function validated(): ?NewTenant
    {
        $name = trim((string) $this->option('name'));
        $slug = trim((string) $this->option('slug'));
        $ownerName = $this->option('owner-name') === null ? null : trim((string) $this->option('owner-name'));
        $timezone = (string) $this->option('timezone');

        $errors = [];

        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = __('ops.tenant_create.invalid_name');
        }

        if (! TenantSlug::isValid($slug)) {
            $errors[] = __('ops.tenant_create.invalid_slug', ['slug' => $slug]);
        }

        $phone = PhoneNumber::normalizeUaMobile((string) $this->option('owner-phone'));

        if ($phone === null) {
            $errors[] = __('ops.tenant_create.invalid_phone');
        }

        if ($ownerName !== null && ($ownerName === '' || mb_strlen($ownerName) > 100)) {
            $errors[] = __('ops.tenant_create.invalid_owner_name');
        }

        $mode = TenantMode::tryFrom((string) $this->option('mode'));

        if ($mode === null) {
            $errors[] = __('ops.tenant_create.invalid_mode');
        }

        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            $errors[] = __('ops.tenant_create.invalid_timezone', ['timezone' => $timezone]);
        }

        foreach ($errors as $error) {
            $this->components->error($error);
        }

        if ($errors !== []) {
            return null;
        }

        return new NewTenant(
            name: $name,
            slug: $slug,
            mode: $mode,
            timezone: $timezone,
            ownerPhoneE164: $phone,
            ownerName: $ownerName,
        );
    }
}
