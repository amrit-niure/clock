<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace DoctrineMigrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Change the late-entry warning threshold from minutes to hours.
 */
final class Version20261213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Use hours for the late-entry warning threshold';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE kimai2_configuration SET value = '12' WHERE name = 'timesheet.rules.late_entry_threshold' AND value = '60'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE kimai2_configuration SET value = '60' WHERE name = 'timesheet.rules.late_entry_threshold' AND value = '12'");
    }
}
