<?php

namespace App\Controller;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use App\Payment\PaymentGateway;
use App\Payment\PaymentGatewayException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class RegistrationController extends AbstractController
{
    #[Route('/api/me/registrations', name: 'my_registrations', methods: ['GET'])]
    public function myRegistrations(
        EntityManagerInterface $entityManager,
        #[CurrentUser] User $user,
    ): JsonResponse {
        $now = new \DateTimeImmutable();
        $registrations = $entityManager->getRepository(Registration::class)->findBy(
            ['user' => $user],
            ['createdAt' => 'DESC'],
        );

        return new JsonResponse(array_map(
            static fn (Registration $registration): array => [
                'id' => $registration->getId(),
                'eventId' => $registration->getEvent()->getId(),
                'eventTitle' => $registration->getEvent()->getTitle(),
                'startsAt' => $registration->getEvent()->getStartsAt()?->format(DATE_ATOM),
                'createdAt' => $registration->getCreatedAt()->format(DATE_ATOM),
                'status' => (
                    RegistrationStatus::PENDING_PAYMENT === $registration->getStatus()
                    && !$registration->holdsPlaceAt($now)
                ) ? RegistrationStatus::EXPIRED->value : $registration->getStatus()->value,
                'expiresAt' => $registration->getExpiresAt()?->format(DATE_ATOM),
            ],
            $registrations,
        ));
    }

    #[Route('/api/me/registrations/{registrationId<\d+>}', name: 'cancel_my_registration', methods: ['DELETE'])]
    public function cancelMyRegistration(
        int $registrationId,
        EntityManagerInterface $entityManager,
        #[CurrentUser] User $user,
    ): Response {
        $registration = $entityManager->getRepository(Registration::class)->findOneBy([
            'id' => $registrationId,
            'user' => $user,
        ]);

        if (null === $registration) {
            throw new NotFoundHttpException('Inscription introuvable.');
        }

        if (RegistrationStatus::PAID === $registration->getStatus()) {
            return new JsonResponse(
                ['detail' => 'Une inscription payée ne peut pas être annulée sans remboursement.'],
                Response::HTTP_CONFLICT,
            );
        }

        if (
            RegistrationStatus::PENDING_PAYMENT === $registration->getStatus()
            && $registration->holdsPlaceAt(new \DateTimeImmutable())
        ) {
            return new JsonResponse(
                ['detail' => 'Le paiement est en attente. La place sera libérée à l’expiration de la session.'],
                Response::HTTP_CONFLICT,
            );
        }

        $registration->getEvent()->removeRegistration($registration);
        $entityManager->remove($registration);
        $entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/events/{eventId<\d+>}/registrations', name: 'event_register', methods: ['POST'])]
    public function register(
        int $eventId,
        EntityManagerInterface $entityManager,
        MessageBusInterface $messageBus,
        #[CurrentUser] User $user,
        PaymentGateway $paymentGateway,
        ?LoggerInterface $logger = null,
    ): JsonResponse {
        try {
            $registration = $entityManager->wrapInTransaction(
                function (EntityManagerInterface $entityManager) use ($eventId, $user): Registration|JsonResponse {
                    $platform = $entityManager->getConnection()->getDatabasePlatform();
                    if ($platform instanceof SQLitePlatform) {
                        // SQLite lacks row-level FOR UPDATE; this write acquires its database-wide lock.
                        $entityManager->getConnection()->executeStatement(
                            'UPDATE event SET capacity = capacity WHERE id = ?',
                            [$eventId],
                        );
                    }

                    /** @var Event|null $event */
                    $event = $entityManager->find(
                        Event::class,
                        $eventId,
                        $platform instanceof SQLitePlatform ? LockMode::NONE : LockMode::PESSIMISTIC_WRITE,
                    );

                    if (null === $event) {
                        throw new NotFoundHttpException('Événement introuvable.');
                    }

                    $startsAt = $event->getStartsAt();
                    if (null === $startsAt || $startsAt <= new \DateTimeImmutable()) {
                        throw new ConflictHttpException('Cet événement a déjà commencé.');
                    }

                    $existingRegistration = $entityManager->getRepository(Registration::class)->findOneBy([
                        'user' => $user,
                        'event' => $event,
                    ]);

                    $now = new \DateTimeImmutable();
                    $canRetry = null !== $existingRegistration && (
                        in_array($existingRegistration->getStatus(), [
                            RegistrationStatus::EXPIRED,
                            RegistrationStatus::FAILED,
                        ], true)
                        || (
                            RegistrationStatus::PENDING_PAYMENT === $existingRegistration->getStatus()
                            && null !== $existingRegistration->getExpiresAt()
                            && $existingRegistration->getExpiresAt() <= $now
                        )
                    );

                    if (null !== $existingRegistration && !$canRetry) {
                        return new JsonResponse(
                            ['detail' => 'Vous êtes déjà inscrit à cet événement.'],
                            Response::HTTP_CONFLICT,
                        );
                    }

                    $registrationCount = (int) $entityManager->createQueryBuilder()
                        ->select('COUNT(registration.id)')
                        ->from(Registration::class, 'registration')
                        ->where('registration.event = :event')
                        ->andWhere(
                            '(registration.status IN (:confirmedStatuses)'
                            .' OR (registration.status = :pendingStatus AND registration.expiresAt > :now))',
                        )
                        ->setParameter('event', $event)
                        ->setParameter('confirmedStatuses', [
                            RegistrationStatus::CONFIRMED->value,
                            RegistrationStatus::PAID->value,
                        ])
                        ->setParameter('pendingStatus', RegistrationStatus::PENDING_PAYMENT->value)
                        ->setParameter('now', $now)
                        ->getQuery()
                        ->getSingleScalarResult();

                    if ($registrationCount >= $event->getCapacity()) {
                        return new JsonResponse(
                            ['detail' => 'Cet événement est complet.'],
                            Response::HTTP_CONFLICT,
                        );
                    }

                    $registration = $existingRegistration ?? (new Registration())
                        ->setUser($user)
                        ->setEvent($event);

                    if ($event->getPriceCents() > 0) {
                        $registration
                            ->setStatus(RegistrationStatus::PENDING_PAYMENT)
                            ->setExpiresAt($now->modify('+30 minutes'))
                            ->setStripeCheckoutSessionId(null);
                    } else {
                        $registration
                            ->setStatus(RegistrationStatus::CONFIRMED)
                            ->setExpiresAt(null)
                            ->setStripeCheckoutSessionId(null);
                    }

                    $entityManager->persist($registration);

                    return $registration;
                },
            );
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(
                ['detail' => 'Vous êtes déjà inscrit à cet événement.'],
                Response::HTTP_CONFLICT,
            );
        }

        if ($registration instanceof JsonResponse) {
            return $registration;
        }

        if ($registration->getEvent()->getPriceCents() > 0) {
            try {
                $checkoutSession = $paymentGateway->createCheckoutSession($registration->getEvent(), $registration);
            } catch (PaymentGatewayException $exception) {
                $registration
                    ->setStatus(RegistrationStatus::EXPIRED)
                    ->setExpiresAt(new \DateTimeImmutable())
                    ->setStripeCheckoutSessionId(null);
                $entityManager->flush();

                return new JsonResponse(
                    ['detail' => $exception->getMessage().' Vous pourrez réessayer plus tard.'],
                    Response::HTTP_SERVICE_UNAVAILABLE,
                );
            }

            $registration
                ->setStripeCheckoutSessionId($checkoutSession->id)
                ->setExpiresAt($checkoutSession->expiresAt);
            $entityManager->flush();

            return new JsonResponse([
                'id' => $registration->getId(),
                'eventId' => $eventId,
                'createdAt' => $registration->getCreatedAt()->format(DATE_ATOM),
                'status' => $registration->getStatus()->value,
                'checkoutUrl' => $checkoutSession->url,
                'expiresAt' => $registration->getExpiresAt()?->format(DATE_ATOM),
            ], Response::HTTP_CREATED);
        }

        // Inscription gratuite confirmée : le billet part en asynchrone.
        // Pour un événement payant, la confirmation (et donc le billet) vient du webhook.
        try {
            $messageBus->dispatch(new GenerateTicket($registration->getId()));
        } catch (TransportException $exception) {
            // RabbitMQ en panne : l'inscription reste valide, la commande
            // app:tickets:generate-missing rattrapera la génération du billet.
            $logger?->warning(sprintf(
                'Impossible de déposer GenerateTicket (inscription %d) : RabbitMQ est injoignable (%s).',
                (int) $registration->getId(),
                $exception->getMessage(),
            ));
        }

        return new JsonResponse([
            'id' => $registration->getId(),
            'eventId' => $eventId,
            'createdAt' => $registration->getCreatedAt()->format(DATE_ATOM),
            'status' => $registration->getStatus()->value,
        ], Response::HTTP_CREATED);
    }
}
