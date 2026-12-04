<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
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
