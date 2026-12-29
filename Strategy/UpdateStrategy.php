<?php

namespace LePhare\Import\Strategy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use LePhare\Import\Exception\ImportException;
use LePhare\Import\ImportResource;

/**
 * Updates the rows of the target table that match a row of the import table.
 * Rows of the import table without a match are ignored: nothing is inserted.
 *
 * The rows are matched on the target column(s) listed in the
 * "conflict_target" option, which must be part of the mapping.
 */
class UpdateStrategy implements StrategyInterface
{
    protected Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function getName(): string
    {
        return 'update';
    }

    public function copy(ImportResource $resource): int
    {
        $platform = $this->connection->getDatabasePlatform();
        // MariaDB platforms do not extend MySQLPlatform since doctrine/dbal 4
        $isMysql = $platform instanceof MySQLPlatform || $platform instanceof AbstractMySQLPlatform;

        if (!$isMysql && !$platform instanceof PostgreSQLPlatform) {
            throw new ImportException('update strategy is not implemented for '.get_class($platform));
        }

        $tablename = $this->connection->quoteIdentifier($resource->getTargetTablename());
        $tempTablename = $this->connection->quoteIdentifier($resource->getTablename());

        $keyColumns = $this->getKeyColumns($resource);
        $matchCondition = $this->getMatchCondition($resource, $keyColumns);
        // PostgreSQL does not accept a table alias on the left side of SET
        $setters = $this->getSetters($resource, $keyColumns, $isMysql ? 't.' : '');

        $joins = $resource->getJoins();
        $copyCondition = $resource->getCopyCondition();

        $whereClause = "WHERE {$matchCondition}".($copyCondition ? " AND ({$copyCondition})" : '');

        if ($isMysql) {
            // The rows are matched in the WHERE clause, as the key may be
            // computed from a table added by the joins
            $sql = "UPDATE {$tablename} t
                    INNER JOIN {$tempTablename} temp ON TRUE {$joins}
                    SET {$setters}
                    {$whereClause}";
        } else {
            $sql = "UPDATE {$tablename} t
                    SET {$setters}
                    FROM {$tempTablename} temp {$joins}
                    {$whereClause}";
        }

        $this->connection->beginTransaction();

        try {
            if ($isMysql) {
                // MySQL only reports the rows whose values have changed, so we
                // count the rows of the target table that have a match. This is
                // done before the update, as copy_condition may depend on the
                // updated columns.
                $matchedRowCount = $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM {$tablename} t
                    WHERE EXISTS (
                        SELECT 1 FROM {$tempTablename} temp {$joins}
                        {$whereClause}
                    )"
                );
            }

            $updatedRowCount = $this->connection->executeStatement($sql);

            $this->connection->commit();
        } catch (\Throwable $exception) {
            // A failed commit may have already closed the transaction
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            throw $exception;
        }

        return (int) ($matchedRowCount ?? $updatedRowCount);
    }

    /**
     * @return string[] the target columns used to match the rows of the import table
     */
    private function getKeyColumns(ImportResource $resource): array
    {
        $keyColumns = [];

        if (preg_match('/^\(([^()]+)\)$/', trim((string) $resource->getConflictTarget()), $matches)) {
            foreach (explode(',', $matches[1]) as $column) {
                $keyColumns[] = trim($column, " \t\n\r\"`");
            }
        }

        if ([] === $keyColumns || in_array('', $keyColumns, true)) {
            throw new ImportException('update strategy requires the conflict_target option to list the target column(s) identifying a row, e.g. "id" or "code, locale"');
        }

        return $keyColumns;
    }

    /**
     * @param string[] $keyColumns
     */
    private function getMatchCondition(ImportResource $resource, array $keyColumns): string
    {
        $conditions = [];

        foreach ($keyColumns as $keyColumn) {
            $expression = null;

            foreach ($resource->getMapping() as $name => $properties) {
                if (in_array($keyColumn, $properties['property'] ?? [], true)) {
                    $expression = $properties['sql'] ?: 'temp.'.$this->connection->quoteIdentifier($name);

                    break;
                }
            }

            if (null === $expression) {
                throw new ImportException(sprintf('update strategy: the column "%s" of conflict_target must be mapped', $keyColumn));
            }

            $conditions[] = 't.'.$this->connection->quoteIdentifier($keyColumn).' = '.$expression;
        }

        return implode(' AND ', $conditions);
    }

    /**
     * @param string[] $keyColumns
     */
    private function getSetters(ImportResource $resource, array $keyColumns, string $prefix): string
    {
        $setters = [];

        foreach ($resource->getMapping() as $name => $properties) {
            $expression = $properties['update_sql']
                ?: $properties['sql']
                ?: 'temp.'.$this->connection->quoteIdentifier($name);

            foreach ($properties['property'] ?? [] as $property) {
                if (in_array($property, $keyColumns, true) || !$resource->isUpdateableField($property)) {
                    continue;
                }

                if ($properties['update_sql']) {
                    $this->assertUpdateSqlIsSupported($property, $properties['update_sql']);
                }

                $setters[] = $prefix.$this->connection->quoteIdentifier($property).' = '.$expression;
            }
        }

        if ([] === $setters) {
            throw new ImportException('update strategy: the mapping has no column to update');
        }

        return implode(', ', $setters);
    }

    /**
     * "excluded.column" and "VALUES(column)" only make sense in the upsert of
     * the insert_or_update strategy. In an UPDATE, PostgreSQL rejects the former
     * but MySQL evaluates the latter to NULL, which would silently erase data.
     */
    private function assertUpdateSqlIsSupported(string $property, string $updateSql): void
    {
        if (preg_match('/\bexcluded["`]?\s*\.|\bvalues\s*\(/i', $updateSql)) {
            throw new ImportException(sprintf('update strategy: the update_sql of the column "%s" cannot use "excluded." or "VALUES()", use "temp." to reference the import table', $property));
        }
    }
}
