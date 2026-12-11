<?php

namespace App\MessageHandler;

use App\Entity\Registration;
use App\Entity\Ticket;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Twig\Environment;

/**
 * Consommé par le worker : génère le billet (PDF + QR code) et envoie le mail.
 * Idempotent : si un billet existe déjà pour l'inscription, il est réutilisé,
 * donc un message retraité ne crée jamais un second billet différent.
 */
#[AsMessageHandler]
final class TicketMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Environment $twig,
        private readonly MailerInterface $mailer,
    ) {
    }

    public function __invoke(GenerateTicket $message): void
    {
        $registration = $this->entityManager->find(Registration::class, $message->getRegistrationId());

        // L'inscription a pu être annulée entre-temps, ou le message est arrivé
        // avant la confirmation effective (webhook rejoué, commit pas encore passé).
        if (
            null === $registration
            || !in_array($registration->getStatus(), [RegistrationStatus::CONFIRMED, RegistrationStatus::PAID], true)
        ) {
            return;
        }

        $ticket = $this->entityManager->getRepository(Ticket::class)->findOneBy([
            'registration' => $registration,
        ]);
        if (null === $ticket) {
            $ticket = new Ticket($registration);
            $this->entityManager->persist($ticket);
            $this->entityManager->flush();
        }

        $event = $registration->getEvent();
        $participantEmail = $registration->getUser()->getEmail();
        $ticketId = $ticket->getId()->toRfc4122();

        $qrCode = new QrCode(data: $ticketId);
        $qrDataUri = (new PngWriter())->write($qrCode)->getDataUri();

        $html = $this->twig->render('ticket.html.twig', [
            'eventTitle' => $event->getTitle(),
            'startsAt' => $event->getStartsAt(),
            'location' => $event->getLocation(),
            'participantEmail' => $participantEmail,
            'ticketId' => $ticketId,
            'qrCode' => $qrDataUri,
        ]);

        $pdf = $this->renderPdf($html);
        if (null === $pdf || '' === $pdf) {
            throw new \RuntimeException('La génération du PDF a échoué pour le billet '.$ticketId.'.');
        }

        $email = (new Email())
            ->from('noreply@eventflow.test')
            ->to($participantEmail)
            ->subject('Votre billet pour '.$event->getTitle())
            ->text(sprintf(
                "Bonjour,\n\nVoici votre billet pour « %s » en pièce jointe.\nPrésentez le QR code à l'entrée.\n\nIdentifiant du billet : %s\n",
                $event->getTitle(),
                $ticketId,
            ))
            ->attach($pdf, 'billet-'.$ticketId.'.pdf', 'application/pdf');

        // En dev/prod, ce mail repart dans la file `async` et le worker l'envoie à Mailpit.
        $this->mailer->send($email);
    }

    private function renderPdf(string $html): ?string
    {
        $dompdf = new \Dompdf\Dompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }
}
