<?php

namespace App\Platform\Tenancy;

/**
 * Незмінний опис того, хто діє: тип і ідентифікатор (membership_id, channel_identity_id).
 */
final readonly class Actor
{
    private function __construct(
        public ActorType $type,
        public ?string $id,
    ) {}

    public static function membership(string $membershipId): self
    {
        return new self(ActorType::Membership, $membershipId);
    }

    public static function identity(string $identityId): self
    {
        return new self(ActorType::Identity, $identityId);
    }

    public static function system(): self
    {
        return new self(ActorType::System, null);
    }
}
