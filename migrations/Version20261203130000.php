<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Operator control intent: the on/off state and heater target an operator sets
 * from the web/mobile app. This is STORED DESIRED STATE, not executed state —
 * no command is published from it yet (that is a firmware-phase decision).
 * Telemetry stays the only proof of what the hardware actually did, and all
 * columns default to "off / no target" so existing machines are untouched.
 */
final class Version20261203130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add machine desired-control columns (fan/motor/heater on, heater target)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine ADD fan_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE machine ADD motor_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE machine ADD heater_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE machine ADD target_temperature_c SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE machine ADD controls_updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine.target_temperature_c IS 'Desired heater target (deg C), NULL = none set'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine DROP fan_enabled');
        $this->addSql('ALTER TABLE machine DROP motor_enabled');
        $this->addSql('ALTER TABLE machine DROP heater_enabled');
        $this->addSql('ALTER TABLE machine DROP target_temperature_c');
        $this->addSql('ALTER TABLE machine DROP controls_updated_at');
    }
}
