<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'stripe_webhook_event')]
class StripeWebhookEvent
{
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $eventId;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $receivedAt;

    public function __construct(string $eventId, ?\DateTimeImmutable $receivedAt = null)
    {
        $this->eventId = $eventId;
        $this->receivedAt = $receivedAt ?? new \DateTimeImmutable();
    }
}
