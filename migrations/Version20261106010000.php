<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261106010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Demandes refusées gardées : note de l\'administrateur, empreinte de l\'adresse d\'origine, redemandes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD decision_note TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD request_origin VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD reattempts INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE app_user ADD reattempt_unseen BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('CREATE INDEX idx_user_request_origin ON app_user (request_origin)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_user_request_origin');
        $this->addSql('ALTER TABLE app_user DROP reattempt_unseen');
        $this->addSql('ALTER TABLE app_user DROP reattempts');
        $this->addSql('ALTER TABLE app_user DROP request_origin');
        $this->addSql('ALTER TABLE app_user DROP decision_note');
    }
}
