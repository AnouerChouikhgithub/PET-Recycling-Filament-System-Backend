<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The stepper is speed-driven on the wire (`setMotorSpeed`, percent of
 * 2500 steps/s), so the desired speed needs its own column next to the
 * travel setpoint. `motor_steps` stays for the move-N-steps feature that
 * arrives with the driver/Vref work.
 */
final class Version20261203150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add machine desired stepper speed (percent)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine ADD motor_speed SMALLINT DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine.motor_speed IS 'Desired stepper speed (percent of 2500 steps/s, 1-100)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine DROP motor_speed');
    }
}
