<?php

namespace DoctrineMigrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261216090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store generated daily briefings and their recordings';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('kimai2_daily_briefings');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('briefing_date', 'date', ['notnull' => true]);
        $table->addColumn('detailed_text', 'text', ['notnull' => true]);
        $table->addColumn('ai_text', 'text', ['notnull' => false]);
        $table->addColumn('ai_model', 'string', ['length' => 120, 'notnull' => false]);
        $table->addColumn('audio_data', 'blob', ['length' => 16777215, 'notnull' => false]);
        $table->addColumn('audio_mime_type', 'string', ['length' => 80, 'notnull' => false]);
        $table->addColumn('created_at', 'datetime_immutable', ['notnull' => true]);
        $table->addColumn('updated_at', 'datetime_immutable', ['notnull' => true]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['briefing_date'], 'UNIQ_DAILY_BRIEFING_DATE');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('kimai2_daily_briefings');
    }
}
