<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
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
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $registration = (new Registration())
            ->setUser($user)
            ->setEvent($event);
        $this->em->persist($registration);
        $this->em->flush();

        $payload = json_encode([
            'id' => 'evt_test_checkout_completed',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_eventflow',
                    'object' => 'checkout.session',
                    'client_reference_id' => (string) $registration->getId(),
                    'metadata' => ['registration_id' => (string) $registration->getId()],
                    'payment_status' => 'paid',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'headers' => ['Stripe-Signature' => "t=$timestamp,v1=$signature"],
            'body' => $payload,
        ]);

        $this->assertResponseIsSuccessful();
        $response = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations');
        $registrations = $response->toArray();
        self::assertSame('paid', $registrations[0]['status']);
    }
}
