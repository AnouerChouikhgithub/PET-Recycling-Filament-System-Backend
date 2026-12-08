<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `machine.fan_percent` is the LINKED duty now: when `fan_linked` is true this
 * single value drives both fans through one `setFan`. The column comment said
 * nothing about that, and Doctrine compares comments, so the mapping change
 * needs this migration or `doctrine:schema:validate` reports drift forever.
 */
final class Version20261208160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'machine.fan_percent comment: the linked duty for both fans';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("COMMENT ON COLUMN machine.fan_percent IS 'Desired cooling fan duty (percent, 0-100). Linked fans: this one duty drives both.'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("COMMENT ON COLUMN machine.fan_percent IS 'Desired cooling fan duty (percent, 0-100)'");
    }
}
