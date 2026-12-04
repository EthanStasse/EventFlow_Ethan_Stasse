<?php

namespace App\Controller;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use App\Repository\EventRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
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

        $registration->getEvent()->removeRegistration($registration);
        $entityManager->remove($registration);
        $entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/events/{eventId<\d+>}/registrations', name: 'event_register', methods: ['POST'])]
    public function register(
        int $eventId,
        EventRepository $eventRepository,
        EntityManagerInterface $entityManager,
        #[CurrentUser] User $user,
    ): JsonResponse {
        /** @var Event|null $event */
        $event = $eventRepository->find($eventId);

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

        if (null !== $existingRegistration) {
            return new JsonResponse(
                ['detail' => 'Vous êtes déjà inscrit à cet événement.'],
                Response::HTTP_CONFLICT,
            );
        }

        $registrationCount = $entityManager->getRepository(Registration::class)->count(['event' => $event]);
        if ($registrationCount >= $event->getCapacity()) {
            return new JsonResponse(
                ['detail' => 'Cet événement est complet.'],
                Response::HTTP_CONFLICT,
            );
        }

        $registration = (new Registration())
            ->setUser($user)
            ->setEvent($event);

        $entityManager->persist($registration);
        $entityManager->flush();

        return new JsonResponse([
            'id' => $registration->getId(),
            'eventId' => $event->getId(),
            'createdAt' => $registration->getCreatedAt()->format(DATE_ATOM),
        ], Response::HTTP_CREATED);
    }
}
