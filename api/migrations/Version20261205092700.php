<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205092700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add event prices and payment state to registrations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD price_cents INT DEFAULT 0 NOT NULL');
        $this->addSql("ALTER TABLE registration ADD status VARCHAR(32) DEFAULT 'confirmed' NOT NULL");
        $this->addSql('ALTER TABLE registration ADD expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE registration ADD stripe_checkout_session_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_REGISTRATION_STRIPE_CHECKOUT_SESSION ON registration (stripe_checkout_session_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_REGISTRATION_STRIPE_CHECKOUT_SESSION');
        $this->addSql('ALTER TABLE registration DROP expires_at');
        $this->addSql('ALTER TABLE registration DROP stripe_checkout_session_id');
        $this->addSql('ALTER TABLE registration DROP status');
        $this->addSql('ALTER TABLE event DROP price_cents');
    }
}
