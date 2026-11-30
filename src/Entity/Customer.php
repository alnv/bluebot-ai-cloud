<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'customer')]
#[ORM\UniqueConstraint(name: 'uniq_customer_email', columns: ['email'])]
#[ORM\Index(name: 'idx_customer_status_created', columns: ['status', 'created_at'])]
class Customer
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_DELETED = 'deleted';

    public const TYPE_CONSUMER = 'consumer';
    public const TYPE_BUSINESS = 'business';

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\Column(length: 254)]
    public string $email;

    #[ORM\Column(length: 20)]
    public string $status = self::STATUS_PENDING;

    #[ORM\Column(length: 20)]
    public string $customerType;

    #[ORM\Column(length: 200)]
    public string $name;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $companyName = null;

    #[ORM\Column(length: 32, nullable: true)]
    public ?string $vatId = null;

    /** @var array<string, string>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $billingAddress = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $paddleCustomerId = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $paddleBusinessId = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $paddleAddressId = null;

    #[ORM\Column(length: 20)]
    public string $termsVersion;

    #[ORM\Column]
    public \DateTimeImmutable $termsAcceptedAt;

    #[ORM\Column(length: 20)]
    public string $privacyVersion;

    #[ORM\Column]
    public \DateTimeImmutable $privacyAcceptedAt;

    #[ORM\Column(type: Types::SMALLINT)]
    public int $notificationThresholdPercent = 80;

    #[ORM\Column]
    public bool $notifyOnZero = true;

    #[ORM\Column(length: 254, nullable: true)]
    public ?string $notificationEmail = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $webhookUrl = null;

    /** Encrypted (sodium secretbox), see SecretBox. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $webhookSecretEncrypted = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $suspendedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $suspendedReason = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(string $email, string $customerType, string $name, string $termsVersion, string $privacyVersion, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->email = mb_strtolower(trim($email));
        $this->customerType = $customerType;
        $this->name = $name;
        $this->termsVersion = $termsVersion;
        $this->termsAcceptedAt = $now;
        $this->privacyVersion = $privacyVersion;
        $this->privacyAcceptedAt = $now;
        $this->createdAt = $now;
    }

    public function isActive(): bool
    {
        return self::STATUS_ACTIVE === $this->status;
    }

    public function isBusiness(): bool
    {
        return self::TYPE_BUSINESS === $this->customerType;
    }
}
