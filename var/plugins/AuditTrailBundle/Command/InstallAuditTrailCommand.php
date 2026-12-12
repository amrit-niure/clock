<?php

namespace KimaiPlugin\AuditTrailBundle\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Table;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'kimai:bundle:audittrail:install', description: 'Create the local audit trail table')]
final class InstallAuditTrailCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tableName = 'kimai2_audit_trail';
        $schemaManager = $this->connection->createSchemaManager();
        if ($schemaManager->tablesExist([$tableName])) {
            $output->writeln('<info>Audit trail table already exists.</info>');
            return Command::SUCCESS;
        }

        $table = new Table($tableName);
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('entity_type', 'string', ['length' => 40]);
        $table->addColumn('entity_id', 'integer', ['notnull' => false]);
        $table->addColumn('action', 'string', ['length' => 20]);
        $table->addColumn('entity_label', 'string', ['length' => 255, 'notnull' => false]);
        $table->addColumn('actor_id', 'integer', ['notnull' => false]);
        $table->addColumn('actor_username', 'string', ['length' => 180]);
        $table->addColumn('occurred_at', 'datetime_immutable');
        $table->addColumn('changes', 'json');
        $table->setPrimaryKey(['id']);
        $table->addIndex(['entity_type', 'entity_id'], 'IDX_AUDIT_ENTITY');
        $table->addIndex(['actor_id'], 'IDX_AUDIT_ACTOR');
        $table->addIndex(['occurred_at'], 'IDX_AUDIT_DATE');

        foreach ($this->connection->getDatabasePlatform()->getCreateTablesSQL([$table]) as $sql) {
            $this->connection->executeStatement($sql);
        }

        $output->writeln('<info>Created ' . $tableName . '.</info>');
        return Command::SUCCESS;
    }
}
