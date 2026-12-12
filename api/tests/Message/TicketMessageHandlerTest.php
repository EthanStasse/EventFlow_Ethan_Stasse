<?php

namespace App\Tests\Message;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Ticket;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use App\MessageHandler\TicketMessageHandler;
use App\Tests\Api\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;

final class TicketMessageHandlerTest extends ApiTestCase
{
    use MailerAssertionsTrait;

    public function testHandlerCreatesTicketAndSendsEmailWithPdfAttachment(): void
    {
        $registration = $this->createConfirmedRegistration('alice@eventflow.test');

        $this->handle(new GenerateTicket($registration->getId()));

        $ticket = $this->em->getRepository(Ticket::class)->findOneBy(['registration' => $registration]);
        self::assertNotNull($ticket);

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        self::assertNotNull($email);
        $this->assertEmailAddressContains($email, 'To', 'alice@eventflow.test');
        $this->assertEmailAttachmentCount($email, 1);

        $attachment = $email->getAttachments()[0];
        self::assertSame('application/pdf', $attachment->getMediaType().'/'.$attachment->getMediaSubtype());
        $content = $attachment->getBody();
        if (is_resource($content)) {
            $content = stream_get_contents($content);
        }
        self::assertNotEmpty($content, 'Le PDF généré est vide.');
        self::assertStringStartsWith('%PDF', $content, 'Le fichier joint n’est pas un PDF.');
    }

    public function testHandlerRetriedDoesNotCreateTwoDifferentTickets(): void
    {
        $registration = $this->createConfirmedRegistration('bob@eventflow.test');
        $message = new GenerateTicket($registration->getId());

        $this->handle($message);
        $this->handle($message);

        $tickets = $this->em->getRepository(Ticket::class)->findAll();
        self::assertCount(1, $tickets, 'Un message retraité ne doit pas créer un second billet.');

        // Le billet est réutilisé : les deux mails portent la même pièce jointe.
        $this->assertEmailCount(2);
        $filenames = array_map(
            static fn ($email) => $email->getAttachments()[0]->getFilename(),
            $this->getMailerMessages(),
        );
        self::assertCount(1, array_unique($filenames));
    }

    public function testHandlerIgnoresRegistrationThatIsNotConfirmed(): void
    {
        $registration = $this->createConfirmedRegistration('carol@eventflow.test', RegistrationStatus::PENDING_PAYMENT);

        $this->handle(new GenerateTicket($registration->getId()));

        self::assertCount(0, $this->em->getRepository(Ticket::class)->findAll());
        $this->assertEmailCount(0);
    }

    private function handle(GenerateTicket $message): void
    {
        ($this->getContainer()->get(TicketMessageHandler::class))($message);
    }

    private function createConfirmedRegistration(
        string $email,
        RegistrationStatus $status = RegistrationStatus::CONFIRMED,
    ): Registration {
        $user = $this->createUser($email);
        $event = (new Event())
            ->setTitle('Atelier réparation vélo')
            ->setLocation('Salle 101')
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);

        $registration = (new Registration())
            ->setUser($user)
            ->setEvent($event)
            ->setStatus($status);
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }
}
