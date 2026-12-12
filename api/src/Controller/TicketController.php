<?php

namespace App\Controller;

use App\Entity\Registration;
use App\Entity\User;
use App\Ticket\TicketPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class TicketController extends AbstractController
{
    /**
     * Retéléchargement du billet d'une inscription.
     * Le billet appartient au propriétaire de l'inscription : tout autre
     * utilisateur reçoit un 403, même en connaissant l'id de l'inscription.
     */
    #[Route('/api/me/registrations/{registrationId<\d+>}/ticket', name: 'download_my_ticket', methods: ['GET'])]
    public function download(
        int $registrationId,
        EntityManagerInterface $entityManager,
        TicketPdfGenerator $pdfGenerator,
        #[CurrentUser] User $user,
    ): Response {
        $registration = $entityManager->find(Registration::class, $registrationId);

        if (null === $registration) {
            throw new NotFoundHttpException('Inscription introuvable.');
        }

        $ticket = $registration->getTicket();
        if (null === $ticket) {
            throw new NotFoundHttpException('Le billet n’a pas encore été généré.');
        }

        if ($registration->getUser()->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException('Ce billet ne vous appartient pas.');
        }

        return new Response(
            $pdfGenerator->generate($ticket),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="billet-'.$ticket->getId()->toRfc4122().'.pdf"',
            ],
        );
    }
}
