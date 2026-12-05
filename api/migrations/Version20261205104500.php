<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205104500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist Stripe webhook event IDs for idempotent processing';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE stripe_webhook_event (event_id VARCHAR(255) NOT NULL, received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(event_id))',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE stripe_webhook_event');
    }
}
