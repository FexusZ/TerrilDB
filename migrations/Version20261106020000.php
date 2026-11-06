<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261106020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Confirmation de l\'adresse e-mail d\'une demande de compte : empreinte du lien et limite de validité.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD email_verification_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD email_verification_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP email_verification_expires_at');
        $this->addSql('ALTER TABLE app_user DROP email_verification_hash');
    }
}
