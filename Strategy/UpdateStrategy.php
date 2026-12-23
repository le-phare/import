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
            $sql = "UPDATE {$tablename} t
                    INNER JOIN {$tempTablename} temp ON {$matchCondition} {$joins}
                    SET {$setters}".($copyCondition ? " WHERE {$copyCondition}" : '');
        } else {
            $sql = "UPDATE {$tablename} t
                    SET {$setters}
                    FROM {$tempTablename} temp {$joins}
                    {$whereClause}";
        }

        $this->connection->beginTransaction();

        try {
            $rowCount = $this->connection->executeStatement($sql);

            if ($isMysql) {
                // MySQL only reports the rows whose values have changed,
                // so we count the rows of the target table that have a match
                $rowCount = $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM {$tablename} t
                    WHERE EXISTS (
                        SELECT 1 FROM {$tempTablename} temp {$joins}
                        {$whereClause}
                    )"
                );
            }

            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();

            throw $exception;
        }

        return (int) $rowCount;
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

                $setters[] = $prefix.$this->connection->quoteIdentifier($property).' = '.$expression;
            }
        }

        if ([] === $setters) {
            throw new ImportException('update strategy: the mapping has no column to update');
        }

        return implode(', ', $setters);
    }
}
