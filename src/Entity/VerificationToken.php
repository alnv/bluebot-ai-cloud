<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'verification_token')]
#[ORM\UniqueConstraint(name: 'uniq_verification_token_hash', columns: ['token_hash'])]
class VerificationToken
{
    public const PURPOSE_REGISTER = 'register';
    public const PURPOSE_RECOVER = 'recover';

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Customer $customer;

    #[ORM\Column(length: 20)]
    public string $purpose;

    #[ORM\Column(length: 64)]
    public string $tokenHash;

    #[ORM\Column]
    public \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct(Customer $customer, string $purpose, string $tokenHash, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->customer = $customer;
        $this->purpose = $purpose;
        $this->tokenHash = $tokenHash;
        $this->expiresAt = $expiresAt;
        $this->createdAt = $now;
    }
}
