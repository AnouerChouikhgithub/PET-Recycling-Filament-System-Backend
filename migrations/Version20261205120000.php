<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The Mega's FaultCode (safety.h, 0-6) belongs on the sample itself, not in
 * `extra`: the fault card, the alerts and the agent all read one column.
 * NULL means the device did not report a code — "not reported" is never 0.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add machine telemetry fault_code (Mega FaultCode 0-6, NULL = not reported)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine_telemetry ADD fault_code SMALLINT DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine_telemetry.fault_code IS 'Mega FaultCode 0-6 (NULL = not reported)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine_telemetry DROP fault_code');
    }
}
