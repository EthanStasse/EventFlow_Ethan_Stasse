<?php

namespace App\Message;

/**
 * Déclenche la génération du billet (PDF + mail) pour une inscription confirmée.
 * On ne transporte que l'id : l'entité peut avoir changé (ou disparu) entre
 * le dispatch et le traitement par le worker.
 */
final class GenerateTicket
{
    public function __construct(
        private readonly int $registrationId,
    ) {
    }

    public function getRegistrationId(): int
    {
        return $this->registrationId;
    }
}
