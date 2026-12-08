<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The v2 fan contract (shared by firmware, backend, web and mobile):
 *
 *   - machine_telemetry.fan_speed_a / fan_speed_b: the APPLIED duty of each
 *     fan, percent 0-100. NULL means the device did not report that channel;
 *     "not reported" is never stored as 0. fan_speed keeps its meaning and is
 *     the linked value (max of A and B).
 *   - machine.fan_linked (default true): true = one duty drives both fans
 *     (`setFan`), false = fan A and fan B are set separately
 *     (`setFanA` / `setFanB`).
 *   - machine.fan_a_percent / fan_b_percent: the saved per-fan duties.
 *
 * Existing rows keep the linked behaviour, so an existing machine is
 * unaffected by the migration.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add per-fan telemetry (A/B) and the linked/per-fan fan controls on machine';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine_telemetry ADD fan_speed_a SMALLINT DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine_telemetry.fan_speed_a IS '% (0-100, applied, fan A)'");
        $this->addSql('ALTER TABLE machine_telemetry ADD fan_speed_b SMALLINT DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine_telemetry.fan_speed_b IS '% (0-100, applied, fan B)'");

        $this->addSql('ALTER TABLE machine ADD fan_linked BOOLEAN DEFAULT true NOT NULL');
        $this->addSql("COMMENT ON COLUMN machine.fan_linked IS 'True = one duty drives both fans (setFan)'");
        $this->addSql('ALTER TABLE machine ADD fan_a_percent SMALLINT DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine.fan_a_percent IS 'Desired fan A duty (percent, 0-100); used when fan_linked is false'");
        $this->addSql('ALTER TABLE machine ADD fan_b_percent SMALLINT DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine.fan_b_percent IS 'Desired fan B duty (percent, 0-100); used when fan_linked is false'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine DROP fan_b_percent');
        $this->addSql('ALTER TABLE machine DROP fan_a_percent');
        $this->addSql('ALTER TABLE machine DROP fan_linked');
        $this->addSql('ALTER TABLE machine_telemetry DROP fan_speed_b');
        $this->addSql('ALTER TABLE machine_telemetry DROP fan_speed_a');
    }
}
