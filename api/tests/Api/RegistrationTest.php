<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Payment\PaymentGateway;
use App\Tests\Payment\FakePaymentGateway;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\Response;

final class RegistrationTest extends ApiTestCase
{
    public function testAuthenticatedUserCanRegisterForUpcomingEvent(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('POST', '/api/events/'.$event->getId().'/registrations', [
                'headers' => ['Accept' => '*/*'],
            ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertJsonContains(['eventId' => $event->getId()]);
        self::assertCount(1, $this->em->getRepository(Registration::class)->findBy(['user' => $user, 'event' => $event]));
    }

    public function testFreeEventRegistrationDoesNotCreateCheckoutSession(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Événement gratuit')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->disableReboot();
        $gateway = new FakePaymentGateway();
        static::getContainer()->set(PaymentGateway::class, $gateway);
        $response = $client->request('POST', '/api/events/'.$event->getId().'/registrations', [
            'headers' => ['Accept' => '*/*'],
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('confirmed', $response->toArray()['status']);
        self::assertSame(0, $gateway->calls);
        self::assertCount(1, $this->em->getRepository(Registration::class)->findBy(['user' => $user, 'event' => $event]));
    }

    public function testPaidEventCreatesPendingRegistrationAndReservesCapacity(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert payant')
            ->setLocation('Salle 101')
            ->setCapacity(1)
            ->setPriceCents(2500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->disableReboot();
        $gateway = new FakePaymentGateway();
        static::getContainer()->set(PaymentGateway::class, $gateway);
        $response = $client->request('POST', '/api/events/'.$event->getId().'/registrations', [
            'headers' => ['Accept' => '*/*'],
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $created = $response->toArray();
        self::assertSame('pending_payment', $created['status']);
        self::assertSame('https://checkout.stripe.test/session', $created['checkoutUrl']);
        self::assertSame(1, $gateway->calls);

        $registration = $this->em->getRepository(Registration::class)->findOneBy(['user' => $user, 'event' => $event]);
        self::assertSame(RegistrationStatus::PENDING_PAYMENT, $registration->getStatus());
        self::assertSame('cs_test_eventflow', $registration->getStripeCheckoutSessionId());

        $client->request('GET', '/api/events/'.$event->getId());
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['priceCents' => 2500, 'remainingPlaces' => 0]);
    }

    public function testUserCanOnlyListTheirOwnRegistrations(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $bob = $this->createUser('bob@eventflow.test');
        $aliceEvent = (new Event())
            ->setTitle('Événement Alice')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $bobEvent = (new Event())
            ->setTitle('Événement Bob')
            ->setLocation('Salle 102')
            ->setStartsAt(new \DateTimeImmutable('+2 weeks'));
        $this->em->persist($aliceEvent);
        $this->em->persist($bobEvent);
        $aliceRegistration = (new Registration())->setUser($alice)->setEvent($aliceEvent);
        $this->em->persist($aliceRegistration);
        $this->em->persist((new Registration())->setUser($bob)->setEvent($bobEvent));
        $this->em->flush();

        $response = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations');

        $this->assertResponseIsSuccessful();
        $registrations = $response->toArray();
        self::assertCount(1, $registrations);
        self::assertSame($aliceRegistration->getId(), $registrations[0]['id']);
        self::assertSame($aliceEvent->getId(), $registrations[0]['eventId']);
        self::assertSame('Événement Alice', $registrations[0]['eventTitle']);
    }

    public function testAnonymousUserCannotListRegistrations(): void
    {
        static::createClient()->request('GET', '/api/me/registrations');

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testUserCanCancelTheirRegistrationAndFreeThePlace(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Atelier complet')
            ->setLocation('Salle 101')
            ->setCapacity(1)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $registration = (new Registration())->setUser($user)->setEvent($event);
        $this->em->persist($registration);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('DELETE', '/api/me/registrations/'.$registration->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertCount(0, $this->em->getRepository(Registration::class)->findBy(['event' => $event]));

        $client->request('GET', '/api/events/'.$event->getId());

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['remainingPlaces' => 1]);
    }

    public function testUserCannotCancelAnotherUsersRegistration(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $bob = $this->createUser('bob@eventflow.test');
        $event = (new Event())
            ->setTitle('Événement Bob')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $registration = (new Registration())->setUser($bob)->setEvent($event);
        $this->em->persist($registration);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('DELETE', '/api/me/registrations/'.$registration->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertCount(1, $this->em->getRepository(Registration::class)->findBy(['user' => $bob, 'event' => $event]));
    }

    public function testUserCannotRegisterTwiceForSameEvent(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->persist((new Registration())->setUser($user)->setEvent($event));
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('POST', '/api/events/'.$event->getId().'/registrations', [
                'headers' => ['Accept' => '*/*'],
            ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertJsonContains(['detail' => 'Vous êtes déjà inscrit à cet événement.']);
        self::assertCount(1, $this->em->getRepository(Registration::class)->findBy(['user' => $user, 'event' => $event]));
    }

    public function testDatabasePreventsDuplicateRegistrations(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->persist((new Registration())->setUser($user)->setEvent($event));
        $this->em->flush();

        $this->em->persist((new Registration())->setUser($user)->setEvent($event));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testRegistrationIsRejectedWhenEventCapacityIsReached(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $otherUser = $this->createUser('bob@eventflow.test');
        $event = (new Event())
            ->setTitle('Atelier complet')
            ->setLocation('Salle 101')
            ->setCapacity(1)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->persist((new Registration())->setUser($otherUser)->setEvent($event));
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('POST', '/api/events/'.$event->getId().'/registrations', [
                'headers' => ['Accept' => '*/*'],
            ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertJsonContains(['detail' => 'Cet événement est complet.']);
        self::assertCount(1, $this->em->getRepository(Registration::class)->findBy(['event' => $event]));
    }

    public function testAnonymousUserCannotRegisterForUpcomingEvent(): void
    {
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        static::createClient()->request('POST', '/api/events/'.$event->getId().'/registrations');

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testUserCannotRegisterForEventThatHasStarted(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Soirée passée')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('-1 hour'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('POST', '/api/events/'.$event->getId().'/registrations');

        $this->assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertCount(0, $this->em->getRepository(Registration::class)->findAll());
    }
}
