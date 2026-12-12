<?php

namespace App\Ticket;

use App\Entity\Ticket;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Twig\Environment;

/**
 * Rend le PDF d'un billet (QR code + template Twig + dompdf).
 * Utilisé par le handler (pièce jointe du mail) et par la route de
 * retéléchargement : le PDF d'un billet donné est toujours identique.
 */
final class TicketPdfGenerator
{
    public function __construct(
        private readonly Environment $twig,
    ) {
    }

    public function generate(Ticket $ticket): string
    {
        $registration = $ticket->getRegistration();
        $event = $registration->getEvent();
        $ticketId = $ticket->getId()->toRfc4122();

        $qrCode = new QrCode(data: $ticketId);
        $qrDataUri = (new PngWriter())->write($qrCode)->getDataUri();

        $html = $this->twig->render('ticket.html.twig', [
            'eventTitle' => $event->getTitle(),
            'startsAt' => $event->getStartsAt(),
            'location' => $event->getLocation(),
            'participantEmail' => $registration->getUser()->getEmail(),
            'ticketId' => $ticketId,
            'qrCode' => $qrDataUri,
        ]);

        $dompdf = new \Dompdf\Dompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->render();

        $pdf = $dompdf->output();
        if (null === $pdf || '' === $pdf) {
            throw new \RuntimeException('La génération du PDF a échoué pour le billet '.$ticketId.'.');
        }

        return $pdf;
    }
}
