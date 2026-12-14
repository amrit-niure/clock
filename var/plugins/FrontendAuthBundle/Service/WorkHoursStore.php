<?php

namespace KimaiPlugin\FrontendAuthBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Saves the work hours people enter: one repeating week per user, and exceptions for single dates.
 *
 * Plain DBAL with two tables of this plugin. They are created on first use (and by kimai:bundle:workhours:install),
 * so a database that predates the plugin works without a migration step.
 */
final class WorkHoursStore
{
    public const WEEK_TABLE = 'kimai2_work_hours_week';
    public const EXCEPTION_TABLE = 'kimai2_work_hours_exception';

    private bool $ready = false;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Creates the missing tables. Returns the names of the tables it created.
     *
     * @return string[]
     */
    public function install(): array
    {
        $schemaManager = $this->connection->createSchemaManager();
        $tables = [];

        if (!$schemaManager->tablesExist([self::WEEK_TABLE])) {
            $table = new Table(self::WEEK_TABLE);
            $table->addColumn('user_id', Types::INTEGER);
            $table->addColumn('schedule', Types::JSON);
            $table->addColumn('updated_at', Types::DATETIME_IMMUTABLE);
            $table->addColumn('updated_by', Types::INTEGER, ['notnull' => false]);
            $table->setPrimaryKey(['user_id']);
            $table->addForeignKeyConstraint('kimai2_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_WORK_HOURS_WEEK_USER');
            $tables[] = $table;
        }

        if (!$schemaManager->tablesExist([self::EXCEPTION_TABLE])) {
            $table = new Table(self::EXCEPTION_TABLE);
            $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $table->addColumn('user_id', Types::INTEGER);
            $table->addColumn('day', Types::DATE_IMMUTABLE);
            $table->addColumn('working', Types::BOOLEAN);
            $table->addColumn('blocks', Types::JSON);
            $table->addColumn('note', Types::STRING, ['length' => 255, 'notnull' => false]);
            $table->addColumn('updated_at', Types::DATETIME_IMMUTABLE);
            $table->addColumn('updated_by', Types::INTEGER, ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['user_id', 'day'], 'UNIQ_WORK_HOURS_EXCEPTION_DAY');
            $table->addForeignKeyConstraint('kimai2_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_WORK_HOURS_EXCEPTION_USER');
            $tables[] = $table;
        }

        if ($tables !== []) {
            foreach ($this->connection->getDatabasePlatform()->getCreateTablesSQL($tables) as $sql) {
                $this->connection->executeStatement($sql);
            }
        }
        $this->ready = true;

        return array_map(fn (Table $t) => $t->getName(), $tables);
    }

    /**
     * The saved weeks of these users, by user id. Users without one are left out.
     *
     * @param int[] $userIds
     * @return array<int, array<string, list<array{start: string, end: string}>>>
     */
    public function findWeeks(array $userIds): array
    {
        $this->ensure();
        if ($userIds === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT user_id, schedule FROM ' . self::WEEK_TABLE . ' WHERE user_id IN (?)',
            [array_values($userIds)],
            [ArrayParameterType::INTEGER]
        );
        $weeks = [];
        foreach ($rows as $row) {
            // MySQL's JSON type does not keep the key order: put the days back Monday to Sunday
            $saved = $this->decode($row['schedule']);
            $week = [];
            foreach (WorkHoursService::WEEKDAYS as $weekday) {
                $week[$weekday] = array_map(fn (array $b) => ['start' => (string) $b['start'], 'end' => (string) $b['end']], \is_array($saved[$weekday] ?? null) ? $saved[$weekday] : []);
            }
            $weeks[(int) $row['user_id']] = $week;
        }

        return $weeks;
    }

    /**
     * @param array<string, list<array{start: string, end: string}>> $week
     */
    public function saveWeek(int $userId, array $week, ?int $by): void
    {
        $this->ensure();
        $values = ['schedule' => json_encode($week, JSON_THROW_ON_ERROR), 'updated_at' => $this->now(), 'updated_by' => $by];
        $updated = $this->connection->update(self::WEEK_TABLE, $values, ['user_id' => $userId]);
        // MySQL reports 0 changed rows when the values are the same, so check before inserting
        if ($updated === 0 && $this->connection->fetchOne('SELECT 1 FROM ' . self::WEEK_TABLE . ' WHERE user_id = ?', [$userId]) === false) {
            $this->connection->insert(self::WEEK_TABLE, ['user_id' => $userId] + $values);
        }
    }

    public function deleteWeek(int $userId): void
    {
        $this->ensure();
        $this->connection->delete(self::WEEK_TABLE, ['user_id' => $userId]);
    }

    /**
     * Exceptions between two dates (inclusive), oldest first.
     *
     * @param int[] $userIds
     * @return list<array{userId: int, date: string, working: bool, blocks: list<array{start: string, end: string}>, note: string|null}>
     */
    public function findExceptions(array $userIds, string $from, string $to): array
    {
        $this->ensure();
        if ($userIds === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT user_id, day, working, blocks, note FROM ' . self::EXCEPTION_TABLE . ' WHERE user_id IN (?) AND day BETWEEN ? AND ? ORDER BY day, user_id',
            [array_values($userIds), $from, $to],
            [ArrayParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING]
        );

        return array_map(fn (array $row) => [
            'userId' => (int) $row['user_id'],
            'date' => substr((string) $row['day'], 0, 10),
            'working' => (bool) $row['working'],
            'blocks' => array_map(fn (array $b) => ['start' => (string) $b['start'], 'end' => (string) $b['end']], $this->decode($row['blocks'])),
            'note' => $row['note'] === null || $row['note'] === '' ? null : (string) $row['note'],
        ], $rows);
    }

    /**
     * @param list<array{start: string, end: string}> $blocks
     */
    public function saveException(int $userId, string $date, bool $working, array $blocks, ?string $note, ?int $by): void
    {
        $this->ensure();
        $values = [
            'working' => $working ? 1 : 0,
            'blocks' => json_encode($blocks, JSON_THROW_ON_ERROR),
            'note' => $note,
            'updated_at' => $this->now(),
            'updated_by' => $by,
        ];
        $exists = $this->connection->fetchOne('SELECT id FROM ' . self::EXCEPTION_TABLE . ' WHERE user_id = ? AND day = ?', [$userId, $date]);
        if ($exists === false) {
            $this->connection->insert(self::EXCEPTION_TABLE, ['user_id' => $userId, 'day' => $date] + $values);
        } else {
            $this->connection->update(self::EXCEPTION_TABLE, $values, ['id' => (int) $exists]);
        }
    }

    public function deleteException(int $userId, string $date): bool
    {
        $this->ensure();

        return $this->connection->delete(self::EXCEPTION_TABLE, ['user_id' => $userId, 'day' => $date]) > 0;
    }

    private function ensure(): void
    {
        if (!$this->ready) {
            $this->install();
        }
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /**
     * @return array<mixed>
     */
    private function decode(mixed $json): array
    {
        $value = \is_string($json) ? json_decode($json, true) : null;

        return \is_array($value) ? $value : [];
    }
}
