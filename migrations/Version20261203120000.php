<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fan speed becomes a first-class telemetry channel: the applied duty in
 * percent, exactly like motor_speed. NULL keeps meaning "the machine did not
 * report it", so historical rows and older gateways stay valid.
 */
final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add machine_telemetry.fan_speed (applied fan duty, percent)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE machine_telemetry ADD fan_speed SMALLINT DEFAULT NULL");
        $this->addSql("COMMENT ON COLUMN machine_telemetry.fan_speed IS '% (0-100, applied)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine_telemetry DROP fan_speed');
    }
}
