<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204162000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove duplicate event registrations and enforce one registration per user and event';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'DELETE FROM registration WHERE id IN ('
            .'SELECT id FROM ('
            .'SELECT id, ROW_NUMBER() OVER (PARTITION BY user_id, event_id ORDER BY created_at ASC, id ASC) AS duplicate_rank '
            .'FROM registration'
            .') AS ranked_registrations WHERE duplicate_rank > 1'
            .')',
        );
        $this->addSql('CREATE UNIQUE INDEX UNIQ_REGISTRATION_USER_EVENT ON registration (user_id, event_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_REGISTRATION_USER_EVENT');
    }
}
