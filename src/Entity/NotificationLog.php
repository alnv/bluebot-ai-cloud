<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'notification_log')]
#[ORM\Index(name: 'idx_notification_customer', columns: ['customer_id', 'created_at'])]
class NotificationLog
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\Column(type: Types::GUID)]
    public string $customerId;

    #[ORM\Column(length: 40)]
    public string $kind;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $subjectId = null;

    #[ORM\Column(length: 20)]
    public string $channel;

    #[ORM\Column(length: 20)]
    public string $status;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $error = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    private function __construct()
    {
    }
}
