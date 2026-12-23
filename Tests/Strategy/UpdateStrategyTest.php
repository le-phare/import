<?php

namespace LePhare\Import\Tests\Strategy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use LePhare\Import\Exception\ImportException;
use LePhare\Import\ImportResource;
use LePhare\Import\Strategy\UpdateStrategy;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \LePhare\Import\Strategy\UpdateStrategy
 *
 * @internal
 */
class UpdateStrategyTest extends TestCase
{
    public function testPostgresqlUpdatesMatchingRowsWithASingleJoin(): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('rollBack');
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with($this->callback(function (string $sql): bool {
                $this->assertSame(
                    'UPDATE "article" t'
                    .' SET "name" = temp."name", "description" = temp."description"'
                    .' FROM "import"."article" temp'
                    .' WHERE t."id" = temp."reference"',
                    $this->normalize($sql)
                );

                return true;
            }))
            ->willReturn(2)
        ;

        $this->assertSame(2, (new UpdateStrategy($connection))->copy($this->createResource()));
    }

    public function testPostgresqlAppliesStrategyOptionsAndMappingExpressions(): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with($this->callback(function (string $sql): bool {
                $this->assertSame(
                    'UPDATE "article" t'
                    .' SET "name" = upper(temp.name), "updated_at" = NOW()'
                    .' FROM "import"."article" temp INNER JOIN brand b ON b.code = temp.brand'
                    .' WHERE t."code" = temp."reference" AND t."locale" = lower(temp.lang)'
                    .' AND (temp.name IS NOT NULL OR b.id IS NULL)',
                    $this->normalize($sql)
                );

                return true;
            }))
            ->willReturn(1)
        ;

        $resource = $this->createResource(
            [
                'reference' => ['property' => ['code'], 'sql' => null, 'update_sql' => null],
                'lang' => ['property' => ['locale'], 'sql' => 'lower(temp.lang)', 'update_sql' => null],
                'name' => ['property' => ['name'], 'sql' => 'upper(temp.name)', 'update_sql' => null],
                'description' => ['property' => ['description'], 'sql' => null, 'update_sql' => null],
                'created_at' => ['property' => ['created_at', 'updated_at'], 'sql' => 'temp.date', 'update_sql' => 'NOW()'],
            ],
            [
                'conflict_target' => ['sql' => '("code", locale)'],
                'copy_condition' => 'temp.name IS NOT NULL OR b.id IS NULL',
                'joins' => 'INNER JOIN brand b ON b.code = temp.brand',
                'non_updateable_fields' => ['description', 'created_at'],
            ]
        );

        $this->assertSame(1, (new UpdateStrategy($connection))->copy($resource));
    }

    public function testMysqlUpdatesMatchingRowsAndCountsThem(): void
    {
        $connection = $this->createConnection(new MySQLPlatform(), '`');
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with($this->callback(function (string $sql): bool {
                $this->assertSame(
                    'UPDATE `article` t'
                    .' INNER JOIN `import`.`article` temp ON t.`id` = temp.`reference`'
                    .' SET t.`name` = temp.`name`, t.`description` = temp.`description`'
                    .' WHERE temp.name IS NOT NULL',
                    $this->normalize($sql)
                );

                return true;
            }))
            // MySQL only reports the rows whose values have changed
            ->willReturn(1)
        ;
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with($this->callback(function (string $sql): bool {
                $this->assertSame(
                    'SELECT COUNT(*) FROM `article` t'
                    .' WHERE EXISTS ('
                    .' SELECT 1 FROM `import`.`article` temp'
                    .' WHERE t.`id` = temp.`reference` AND (temp.name IS NOT NULL)'
                    .' )',
                    $this->normalize($sql)
                );

                return true;
            }))
            ->willReturn('2')
        ;

        $resource = $this->createResource(null, ['copy_condition' => 'temp.name IS NOT NULL']);

        $this->assertSame(2, (new UpdateStrategy($connection))->copy($resource));
    }

    public function testSqlErrorsAreRolledBackAndRethrown(): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('commit');
        $connection->method('executeStatement')->willThrowException(new \RuntimeException('SQL error'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SQL error');

        (new UpdateStrategy($connection))->copy($this->createResource());
    }

    /**
     * @dataProvider provideInvalidConfigurations
     */
    public function testInvalidConfigurationIsRejected(?array $mapping, array $strategyOptions, string $message): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->expects($this->never())->method('executeStatement');

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage($message);

        (new UpdateStrategy($connection))->copy($this->createResource($mapping, $strategyOptions));
    }

    public function provideInvalidConfigurations(): iterable
    {
        yield 'no conflict_target' => [null, ['conflict_target' => ['sql' => '']], 'requires the conflict_target option'];

        yield 'conflict_target is not a list of columns' => [null, ['conflict_target' => ['sql' => '(lower(code))']], 'requires the conflict_target option'];

        yield 'conflict_target is not mapped' => [null, ['conflict_target' => ['sql' => '(code)']], 'the column "code" of conflict_target must be mapped'];

        yield 'nothing to update' => [
            ['reference' => ['property' => ['id'], 'sql' => null, 'update_sql' => null]],
            [],
            'the mapping has no column to update',
        ];
    }

    public function testUnsupportedPlatformIsRejected(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('update strategy is not implemented for');

        $platform = $this->createMock(AbstractPlatform::class);

        (new UpdateStrategy($this->createConnection($platform)))->copy($this->createResource());
    }

    /**
     * @return Connection&MockObject
     */
    private function createConnection(AbstractPlatform $platform, string $quote = '"'): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('quoteIdentifier')->willReturnCallback(static function (string $identifier) use ($quote): string {
            return $quote.implode($quote.'.'.$quote, explode('.', $identifier)).$quote;
        });

        return $connection;
    }

    private function createResource(?array $mapping = null, array $strategyOptions = []): ImportResource
    {
        return new ImportResource('copy_article', [
            'tablename' => 'import.article',
            'copy' => [
                'target' => 'article',
                'strategy' => 'update',
                'strategy_options' => $strategyOptions + [
                    'copy_condition' => '',
                    'distinct' => false,
                    'joins' => '',
                    'conflict_target' => ['sql' => '(id)'],
                    'non_updateable_fields' => [],
                ],
                'mapping' => $mapping ?? [
                    'reference' => ['property' => ['id'], 'sql' => null, 'update_sql' => null],
                    'name' => ['property' => ['name'], 'sql' => null, 'update_sql' => null],
                    'description' => ['property' => ['description'], 'sql' => null, 'update_sql' => null],
                ],
            ],
        ]);
    }

    private function normalize(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
