<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * motorSpeed is a PERCENT setting (0-100, 100 % = 2500 steps/s), not RPM.
 *
 * The original column comment said 'RPM', which contradicted the shared
 * contract; Doctrine compares column comments, so the mapping change needs
 * this migration or `doctrine:schema:validate` reports drift forever.
 */
final class Version20261201000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'machine_telemetry.motor_speed comment: percent, not RPM';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("COMMENT ON COLUMN machine_telemetry.motor_speed IS '% (0-100)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("COMMENT ON COLUMN machine_telemetry.motor_speed IS 'RPM'");
    }
}
