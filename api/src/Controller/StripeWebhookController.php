<?php

namespace App\Controller;

use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Stripe\Event as StripeEvent;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeObject;
use Stripe\Webhook;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

final class StripeWebhookController
{
    #[Route('/api/webhooks/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function __invoke(
        Request $request,
        EntityManagerInterface $entityManager,
        MessageBusInterface $messageBus,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        string $webhookSecret,
        ?LoggerInterface $logger = null,
    ): JsonResponse {
        if ('' === trim($webhookSecret)) {
            return new JsonResponse(
                ['detail' => 'Le webhook Stripe n’est pas configuré.'],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        $signature = $request->headers->get('Stripe-Signature');
        if (null === $signature) {
            return new JsonResponse(['detail' => 'Signature Stripe manquante.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $stripeEvent = Webhook::constructEvent($request->getContent(), $signature, $webhookSecret);
        } catch (\UnexpectedValueException|SignatureVerificationException) {
            return new JsonResponse(['detail' => 'Signature ou contenu Stripe invalide.'], Response::HTTP_BAD_REQUEST);
        }

        if (!is_string($stripeEvent->id) || '' === trim($stripeEvent->id)) {
            return new JsonResponse(['detail' => 'Identifiant d’événement Stripe manquant.'], Response::HTTP_BAD_REQUEST);
        }

        $connection = $entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $inserted = $connection->executeStatement(
                'INSERT INTO stripe_webhook_event (event_id, received_at) '
                .'VALUES (:eventId, :receivedAt) ON CONFLICT (event_id) DO NOTHING',
                [
                    'eventId' => $stripeEvent->id,
                    'receivedAt' => new \DateTimeImmutable(),
                ],
                ['receivedAt' => Types::DATETIME_IMMUTABLE],
            );

            if (0 === $inserted) {
                $connection->commit();

                return new JsonResponse(['received' => true]);
            }

            $paidRegistration = $this->processCheckoutEvent($stripeEvent, $entityManager);
            $entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }

        // Après le commit : le worker doit lire une inscription déjà « payée ».
        // L'idempotence du webhook garantit qu'un événement rejoué ne repasse pas ici.
        if (null !== $paidRegistration) {
            try {
                $messageBus->dispatch(new GenerateTicket($paidRegistration->getId()));
            } catch (TransportException $exception) {
                // RabbitMQ en panne : on répond quand même 200 à Stripe (l'événement
                // est bien traité et idempotent) ; la commande
                // app:tickets:generate-missing rattrapera la génération du billet.
                $logger?->warning(sprintf(
                    'Impossible de déposer GenerateTicket (inscription %d) : RabbitMQ est injoignable (%s).',
                    (int) $paidRegistration->getId(),
                    $exception->getMessage(),
                ));
            }
        }

        return new JsonResponse(['received' => true]);
    }

    private function processCheckoutEvent(StripeEvent $stripeEvent, EntityManagerInterface $entityManager): ?Registration
    {
        $newStatus = match ($stripeEvent->type) {
            'checkout.session.completed' => RegistrationStatus::PAID,
            'checkout.session.expired' => RegistrationStatus::EXPIRED,
            'checkout.session.async_payment_failed' => RegistrationStatus::FAILED,
            default => null,
        };

        if (null === $newStatus) {
            return null;
        }

        $session = $stripeEvent->data->object ?? null;
        if (!$session instanceof StripeObject) {
            return null;
        }

        if (
            RegistrationStatus::PAID === $newStatus
            && 'paid' !== ($session->payment_status ?? null)
        ) {
            return null;
        }

        $registrationId = $session->metadata?->registration_id ?? $session->client_reference_id ?? null;
        $sessionId = $session->id ?? null;
        if (!is_string($registrationId) || !ctype_digit($registrationId) || !is_string($sessionId)) {
            return null;
        }

        /** @var Registration|null $registration */
        $registration = $entityManager->find(Registration::class, (int) $registrationId);
        if (
            null === $registration
            || RegistrationStatus::PENDING_PAYMENT !== $registration->getStatus()
            || $registration->getStripeCheckoutSessionId() !== $sessionId
        ) {
            return null;
        }

        $registration->setStatus($newStatus);
        $registration->setExpiresAt(
            RegistrationStatus::PAID === $newStatus ? null : new \DateTimeImmutable(),
        );

        return RegistrationStatus::PAID === $newStatus ? $registration : null;
    }
}
