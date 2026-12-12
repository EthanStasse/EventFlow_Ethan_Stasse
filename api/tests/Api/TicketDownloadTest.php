<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Ticket;

final class TicketDownloadTest extends ApiTestCase
{
    public function testOwnerDownloadsHisTicketAsPdf(): void
    {
        $registration = $this->createConfirmedRegistrationWithTicket('alice@eventflow.test');

        $response = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations/'.$registration->getId().'/ticket');

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $content = $response->getContent();
        self::assertNotEmpty($content);
        self::assertStringStartsWith('%PDF', $content);
    }

    public function testAnotherUserGetsForbidden(): void
    {
        $registration = $this->createConfirmedRegistrationWithTicket('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');

        $this->createAuthenticatedClient('bob@eventflow.test')
            ->request('GET', '/api/me/registrations/'.$registration->getId().'/ticket');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDownloadReturnsNotFoundWhenTicketIsNotGeneratedYet(): void
    {
        $registration = $this->createConfirmedRegistration('carol@eventflow.test');

        $this->createAuthenticatedClient('carol@eventflow.test')
            ->request('GET', '/api/me/registrations/'.$registration->getId().'/ticket');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDownloadReturnsNotFoundForUnknownRegistration(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/me/registrations/99999/ticket');

        $this->assertResponseStatusCodeSame(404);
    }

    private function createConfirmedRegistration(string $email): Registration
    {
        $user = $this->createUser($email);
        $event = (new Event())
            ->setTitle('Atelier réparation vélo')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);

        $registration = (new Registration())
            ->setUser($user)
            ->setEvent($event)
            ->setStatus(\App\Enum\RegistrationStatus::CONFIRMED);
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }

    private function createConfirmedRegistrationWithTicket(string $email): Registration
    {
        $registration = $this->createConfirmedRegistration($email);
        $this->em->persist(new Ticket($registration));
        $this->em->flush();

        return $registration;
    }
}
