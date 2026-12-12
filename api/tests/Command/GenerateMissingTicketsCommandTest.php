<?php

namespace App\Tests\Command;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Ticket;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use App\Tests\Api\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class GenerateMissingTicketsCommandTest extends ApiTestCase
{
    public function testDispatchesGenerateTicketForConfirmedRegistrationsWithoutTicket(): void
    {
        // Un utilisateur ne peut avoir qu'une inscription par événement
        // (contrainte d'unicité user + event) : un utilisateur par cas.
        $event = (new Event())
            ->setTitle('Concert test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'))
            ->setPriceCents(1500);
        $confirmed = (new Registration())
            ->setUser($this->createUser('eve@eventflow.test'))
            ->setEvent($event)
            ->setStatus(RegistrationStatus::CONFIRMED);
        $paid = (new Registration())
            ->setUser($this->createUser('mia@eventflow.test'))
            ->setEvent($event)
            ->setStatus(RegistrationStatus::PAID)
            ->setStripeCheckoutSessionId('cs_test_missing');
        $pending = (new Registration())
            ->setUser($this->createUser('nora@eventflow.test'))
            ->setEvent($event)
            ->setStatus(RegistrationStatus::PENDING_PAYMENT)
            ->setExpiresAt(new \DateTimeImmutable('+30 minutes'))
            ->setStripeCheckoutSessionId('cs_test_pending');
        $this->em->persist($event);
        $this->em->persist($confirmed);
        $this->em->persist($paid);
        $this->em->persist($pending);
        $this->em->flush();

        $tester = $this->runCommand();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('2 inscription(s)', $tester->getDisplay());

        $envelopes = self::getContainer()->get('messenger.transport.async')->get();
        self::assertCount(2, $envelopes);
        $dispatchedIds = array_map(
            static fn ($envelope) => $envelope->getMessage()->getRegistrationId(),
            $envelopes,
        );
        self::assertEqualsCanonicalizing([$confirmed->getId(), $paid->getId()], $dispatchedIds);
    }

    public function testSkipsRegistrationsThatAlreadyHaveATicket(): void
    {
        $user = $this->createUser('frank@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert test')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration())
            ->setUser($user)
            ->setEvent($event)
            ->setStatus(RegistrationStatus::CONFIRMED);
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->persist(new Ticket($registration));
        $this->em->flush();

        $tester = $this->runCommand();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('0 inscription(s)', $tester->getDisplay());
        self::assertCount(0, self::getContainer()->get('messenger.transport.async')->get());
    }

    private function runCommand(): CommandTester
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:tickets:generate-missing'));
        $tester->execute([]);

        return $tester;
    }
}
