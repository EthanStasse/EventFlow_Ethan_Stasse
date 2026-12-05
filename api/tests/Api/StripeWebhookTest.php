<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

final class StripeWebhookTest extends ApiTestCase
{
    private const WEBHOOK_SECRET = 'whsec_test_secret';

    public function testWebhookRejectsInvalidSignature(): void
    {
        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'headers' => ['Stripe-Signature' => 't='.time().',v1=invalid'],
            'body' => '{"id":"evt_test_invalid","type":"checkout.session.completed"}',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testValidCheckoutWebhookMarksRegistrationAsPaid(): void
    {
        $registration = $this->createPendingRegistration('alice@eventflow.test', 'cs_test_eventflow');
        $payload = $this->checkoutEventPayload(
            'evt_test_checkout_completed',
            'checkout.session.completed',
            $registration,
            'paid',
        );

        $this->sendSignedWebhook($payload);

        $this->assertResponseIsSuccessful();
        $response = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations');
        $registrations = $response->toArray();
        self::assertSame('paid', $registrations[0]['status']);
    }

    public function testDuplicateCheckoutWebhookIsProcessedOnlyOnce(): void
    {
        $registration = $this->createPendingRegistration('alice@eventflow.test', 'cs_test_eventflow');
        $payload = $this->checkoutEventPayload(
            'evt_test_checkout_duplicate',
            'checkout.session.completed',
            $registration,
            'paid',
        );

        $this->sendSignedWebhook($payload);
        $this->assertResponseIsSuccessful();
        $this->sendSignedWebhook($payload);
        $this->assertResponseIsSuccessful();

        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(
            1,
            (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM stripe_webhook_event WHERE event_id = ?',
                ['evt_test_checkout_duplicate'],
            ),
        );
        $registrations = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations')
            ->toArray();
        self::assertSame('paid', $registrations[0]['status']);
    }

    public function testExpiredCheckoutWebhookReleasesTheReservedPlace(): void
    {
        $registration = $this->createPendingRegistration('alice@eventflow.test', 'cs_test_expired', 1);
        $payload = $this->checkoutEventPayload(
            'evt_test_checkout_expired',
            'checkout.session.expired',
            $registration,
            'unpaid',
        );

        $this->sendSignedWebhook($payload);

        $this->assertResponseIsSuccessful();
        $registrations = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations')
            ->toArray();
        self::assertSame('expired', $registrations[0]['status']);

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/events/'.$registration->getEvent()->getId());
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['remainingPlaces' => 1]);
    }

    public function testAsynchronousPaymentFailureReleasesTheReservedPlace(): void
    {
        $registration = $this->createPendingRegistration('alice@eventflow.test', 'cs_test_failed', 1);
        $payload = $this->checkoutEventPayload(
            'evt_test_checkout_failed',
            'checkout.session.async_payment_failed',
            $registration,
            'unpaid',
        );

        $this->sendSignedWebhook($payload);

        $this->assertResponseIsSuccessful();
        $registrations = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations')
            ->toArray();
        self::assertSame('failed', $registrations[0]['status']);

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/events/'.$registration->getEvent()->getId());
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['remainingPlaces' => 1]);
    }

    private function createPendingRegistration(string $email, string $sessionId, ?int $capacity = null): Registration
    {
        $user = $this->createUser($email);
        $event = (new Event())
            ->setTitle('Concert test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        if (null !== $capacity) {
            $event->setCapacity($capacity);
        }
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
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'headers' => ['Stripe-Signature' => "t=$timestamp,v1=$signature"],
            'body' => $payload,
        ]);
    }
}
