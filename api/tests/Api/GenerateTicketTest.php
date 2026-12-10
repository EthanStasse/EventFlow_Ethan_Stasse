<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;

final class GenerateTicketTest extends ApiTestCase
{
    public function testFreeRegistrationDispatchesGenerateTicketMessage(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Atelier réparation vélo')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('POST', '/api/events/'.$event->getId().'/registrations');

        $this->assertResponseStatusCodeSame(201);
        $registration = $this->em->getRepository(Registration::class)->findOneBy(['user' => $user]);
        self::assertNotNull($registration);
        self::assertSame(RegistrationStatus::CONFIRMED, $registration->getStatus());

        $envelopes = $this->asyncMessages();
        self::assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        self::assertInstanceOf(GenerateTicket::class, $message);
        self::assertSame($registration->getId(), $message->getRegistrationId());
    }

    public function testPaidWebhookDispatchesGenerateTicketMessage(): void
    {
        $registration = $this->createPendingRegistration('bob@eventflow.test', 'cs_test_ticket_paid');
        $payload = $this->checkoutEventPayload(
            'evt_test_ticket_paid',
            'checkout.session.completed',
            $registration,
            'paid',
        );

        $this->sendSignedWebhook($payload);

        $this->assertResponseIsSuccessful();

        $envelopes = $this->asyncMessages();
        self::assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        self::assertInstanceOf(GenerateTicket::class, $message);
        self::assertSame($registration->getId(), $message->getRegistrationId());
    }

    public function testDuplicateWebhookDispatchesOnlyOneGenerateTicketMessage(): void
    {
        $registration = $this->createPendingRegistration('carol@eventflow.test', 'cs_test_ticket_dup');
        $payload = $this->checkoutEventPayload(
            'evt_test_ticket_duplicate',
            'checkout.session.completed',
            $registration,
            'paid',
        );

        // Les services (dont le transport in-memory) sont réinitialisés après chaque
        // requête de test : on inspecte la file après chaque envoi.
        $this->sendSignedWebhook($payload);
        self::assertCount(1, $this->asyncMessages());

        $this->sendSignedWebhook($payload);
        self::assertCount(0, $this->asyncMessages());
    }

    public function testExpiredWebhookDoesNotDispatchGenerateTicketMessage(): void
    {
        $registration = $this->createPendingRegistration('dave@eventflow.test', 'cs_test_ticket_expired');
        $payload = $this->checkoutEventPayload(
            'evt_test_ticket_expired',
            'checkout.session.expired',
            $registration,
            'unpaid',
        );

        $this->sendSignedWebhook($payload);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $this->asyncMessages());
    }

    /**
     * En test, le transport `async` est `in-memory://` : les messages déposés
     * pendant les requêtes restent en file, on peut donc les inspecter.
     */
    private function asyncMessages(): array
    {
        return self::getContainer()->get('messenger.transport.async')->get();
    }

    private function createPendingRegistration(string $email, string $sessionId): Registration
    {
        $user = $this->createUser($email);
        $event = (new Event())
            ->setTitle('Concert test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'))
            ->setPriceCents(1500);
        $this->em->persist($event);

        $registration = (new Registration())
            ->setUser($user)
            ->setEvent($event)
            ->setStatus(RegistrationStatus::PENDING_PAYMENT)
            ->setExpiresAt(new \DateTimeImmutable('+30 minutes'))
            ->setStripeCheckoutSessionId($sessionId);
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }

    private function checkoutEventPayload(
        string $eventId,
        string $eventType,
        Registration $registration,
        string $paymentStatus,
    ): string {
        return json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => $eventType,
            'data' => [
                'object' => [
                    'id' => $registration->getStripeCheckoutSessionId(),
                    'object' => 'checkout.session',
                    'client_reference_id' => (string) $registration->getId(),
                    'metadata' => ['registration_id' => (string) $registration->getId()],
                    'payment_status' => $paymentStatus,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function sendSignedWebhook(string $payload): void
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_secret');

        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'headers' => ['Stripe-Signature' => "t=$timestamp,v1=$signature"],
            'body' => $payload,
        ]);
    }
}
