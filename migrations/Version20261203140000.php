<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fan duty and stepper travel join the desired-control setpoints, next to the
 * heater target. Still INTENT only (see MachineControlService): nothing is
 * dispatched to the machine from these columns yet.
 */
final class Version20261203140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add machine desired fan duty (percent) and stepper travel (steps)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine ADD fan_percent SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE machine ADD motor_steps INTEGER DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine.fan_percent IS 'Desired cooling fan duty (percent, 0-100)'");
        $this->addSql("COMMENT ON COLUMN machine.motor_steps IS 'Desired stepper travel (steps)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine DROP fan_percent');
        $this->addSql('ALTER TABLE machine DROP motor_steps');
    }
}
