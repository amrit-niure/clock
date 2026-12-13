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
 * Store the submission time for timesheets so late entries can be identified.
 */
final class Version20261213090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track timesheet submission time for late-entry warnings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE kimai2_timesheet ADD created_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kimai2_timesheet DROP COLUMN created_at');
    }
}
