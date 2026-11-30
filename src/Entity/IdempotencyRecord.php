<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'idempotency_record')]
#[ORM\UniqueConstraint(name: 'uniq_idempotency_scope_key', columns: ['scope', 'idempotency_key'])]
#[ORM\Index(name: 'idx_idempotency_created', columns: ['created_at'])]
class IdempotencyRecord
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\Column(length: 64)]
    public string $scope;

    #[ORM\Column(length: 255)]
    public string $idempotencyKey;

    #[ORM\Column(length: 64)]
    public string $requestHash;

    #[ORM\Column(nullable: true)]
    public ?int $responseStatus = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $responseBody = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    private function __construct()
    {
    }
}
