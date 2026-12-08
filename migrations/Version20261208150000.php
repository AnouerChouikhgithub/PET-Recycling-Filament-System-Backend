<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The device's `command_ack` carries a numeric `reason`. It belongs on the
 * audit row of THAT command, next to `ack_status`: without it a rejection is
 * stored as the word "rejected" and the operator can never learn why.
 *
 * NULL means the device did not report a reason — "not reported" is never 0.
 * Once the row is acknowledged the reason becomes immutable (first terminal
 * state wins), like `ack_status` / `acknowledged_at`.
 */
final class Version20261208150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add machine_command_audit ack_reason (device reason code, NULL = not reported)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine_command_audit ADD ack_reason SMALLINT DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN machine_command_audit.ack_reason IS 'Device ack reason code (NULL = not reported)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE machine_command_audit DROP ack_reason');
    }
}
