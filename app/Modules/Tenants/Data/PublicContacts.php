<?php

namespace App\Modules\Tenants\Data;

/**
 * Публічні контакти тенанта з tenants.contacts (арх. 4.2, 7.4): телефон у E.164, ім'я в Instagram, посилання Viber.
 * Єдине джерело для лендінгу, «Поділитись» і відповіді contact_master. Незаповнене — null.
 */
final readonly class PublicContacts
{
    public function __construct(
        public ?string $phone = null,
        public ?string $instagramUsername = null,
        public ?string $viberUrl = null,
    ) {}

    /**
     * Із jsonb tenants.contacts: беруться лише непорожні рядки відомих ключів.
     *
     * @param  array<array-key, mixed>  $contacts
     */
    public static function fromArray(array $contacts): self
    {
        $value = static fn (string $key): ?string => isset($contacts[$key]) && is_string($contacts[$key]) && trim($contacts[$key]) !== ''
            ? trim($contacts[$key])
            : null;

        return new self($value('phone_public'), $value('instagram_username'), $value('viber_url'));
    }

    public function instagramUrl(): ?string
    {
        return $this->instagramUsername === null ? null : 'https://instagram.com/'.$this->instagramUsername;
    }
}
