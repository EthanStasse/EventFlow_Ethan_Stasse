<?php

namespace App\Entity;

use App\Enum\RegistrationStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'UNIQ_REGISTRATION_USER_EVENT', columns: ['user_id', 'event_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_REGISTRATION_STRIPE_CHECKOUT_SESSION', columns: ['stripe_checkout_session_id'])]
class Registration
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Event::class, inversedBy: 'registrations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 32, enumType: RegistrationStatus::class, options: ['default' => 'confirmed'])]
    private RegistrationStatus $status = RegistrationStatus::CONFIRMED;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $stripeCheckoutSessionId = null;

    #[ORM\OneToOne(mappedBy: 'registration', targetEntity: Ticket::class)]
    private ?Ticket $ticket = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function setEvent(Event $event): static
    {
        if (isset($this->event) && $this->event !== $event) {
            $this->event->removeRegistration($this);
        }

        $this->event = $event;
        $event->addRegistration($this);

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStatus(): RegistrationStatus
    {
        return $this->status;
    }

    public function setStatus(RegistrationStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getStripeCheckoutSessionId(): ?string
    {
        return $this->stripeCheckoutSessionId;
    }

    public function getTicket(): ?Ticket
    {
        return $this->ticket;
    }

    public function setStripeCheckoutSessionId(?string $stripeCheckoutSessionId): static
    {
        $this->stripeCheckoutSessionId = $stripeCheckoutSessionId;

        return $this;
    }

    public function holdsPlaceAt(\DateTimeImmutable $now): bool
    {
        return match ($this->status) {
            RegistrationStatus::CONFIRMED, RegistrationStatus::PAID => true,
            RegistrationStatus::PENDING_PAYMENT => null !== $this->expiresAt && $this->expiresAt > $now,
            RegistrationStatus::EXPIRED, RegistrationStatus::FAILED => false,
        };
    }
}
