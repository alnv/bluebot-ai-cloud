<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'api_key')]
#[ORM\UniqueConstraint(name: 'uniq_api_key_hash', columns: ['key_hash'])]
#[ORM\Index(name: 'idx_api_key_customer', columns: ['customer_id'])]
class ApiKey
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Customer $customer;

    #[ORM\Column(length: 100)]
    public string $name;

    #[ORM\Column(length: 16)]
    public string $prefix;

    #[ORM\Column(length: 64)]
    public string $keyHash;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    public array $scopes;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    /** @param list<string> $scopes */
    public function __construct(Customer $customer, string $name, string $prefix, string $keyHash, array $scopes, ?\DateTimeImmutable $expiresAt, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->customer = $customer;
        $this->name = $name;
        $this->prefix = $prefix;
        $this->keyHash = $keyHash;
        $this->scopes = $scopes;
        $this->expiresAt = $expiresAt;
        $this->createdAt = $now;
    }

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return null === $this->revokedAt && (null === $this->expiresAt || $this->expiresAt > $now);
    }
}
