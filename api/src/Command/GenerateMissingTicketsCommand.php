<?php

namespace App\Command;

use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Filet de sécurité si RabbitMQ était en panne au moment du dispatch :
 * les inscriptions confirmées (gratuites) ou payées (webhook) restent valides,
 * et cette commande redépose un message GenerateTicket pour chacune.
 * Idempotent : une inscription ayant déjà un billet n'est jamais retraitée,
 * et le handler réutilise de toute façon le billet existant.
 * À planifier (cron) ou à lancer à la main après une panne.
 */
#[AsCommand(
    name: 'app:tickets:generate-missing',
    description: 'Dépose un message GenerateTicket pour les inscriptions confirmées ou payées qui n’ont pas encore de billet',
)]
final class GenerateMissingTicketsCommand
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $registrations = $this->entityManager->createQueryBuilder()
            ->select('registration')
            ->from(Registration::class, 'registration')
            ->leftJoin('registration.ticket', 'ticket')
            ->where('ticket.id IS NULL')
            ->andWhere('registration.status IN (:confirmedStatuses)')
            ->setParameter('confirmedStatuses', [
                RegistrationStatus::CONFIRMED->value,
                RegistrationStatus::PAID->value,
            ])
            ->getQuery()
            ->getResult();

        foreach ($registrations as $registration) {
            $this->messageBus->dispatch(new GenerateTicket($registration->getId()));
        }

        $output->writeln(sprintf(
            '<info>%d inscription(s) sans billet : message(s) déposé(s) dans la file « async ».</info>',
            count($registrations),
        ));

        return Command::SUCCESS;
    }
}
