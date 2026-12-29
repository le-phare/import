<?php

namespace LePhare\Import\Tests\Strategy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use LePhare\Import\Exception\ImportException;
use LePhare\Import\ImportConfiguration;
use LePhare\Import\ImportResource;
use LePhare\Import\Strategy\StrategyInterface;
use LePhare\Import\Strategy\UpdateStrategy;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

/**
 * @covers \LePhare\Import\Strategy\UpdateStrategy
 *
 * @uses \LePhare\Import\ImportConfiguration
 * @uses \LePhare\Import\ImportResource
 *
 * @internal
 */
class UpdateStrategyTest extends TestCase
{
    public function testItIsTheUpdateStrategy(): void
    {
        $strategy = new UpdateStrategy($this->createConnection(new PostgreSQLPlatform()));

        $this->assertInstanceOf(StrategyInterface::class, $strategy);
        $this->assertSame('update', $strategy->getName());
    }

    /**
     * @dataProvider providePostgresqlCases
     */
    public function testPostgresqlQuery(string $expectedSql, array $mapping, array $strategyOptions = [], string $target = 'article'): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with($this->callback(function (string $sql) use ($expectedSql): bool {
                $this->assertSame($expectedSql, $this->normalize($sql));

                return true;
            }))
            ->willReturn(2)
        ;

        $this->assertSame(2, (new UpdateStrategy($connection))->copy($this->createResource($mapping, $strategyOptions, $target)));
    }

    public function providePostgresqlCases(): iterable
    {
        yield 'example of the documentation' => [
            'UPDATE "article" t SET "name" = temp."name", "description" = temp."description"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            ['reference' => 'id', 'name' => 'name', 'description' => 'description'],
        ];

        yield 'schema-qualified target table' => [
            'UPDATE "shop"."article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            ['reference' => 'id', 'name' => 'name'],
            [],
            'shop.article',
        ];

        yield 'key declared after the updated columns' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            ['name' => 'name', 'reference' => 'id'],
        ];

        yield 'composite key' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."code" = temp."reference" AND t."locale" = temp."lang"',
            ['reference' => 'code', 'lang' => 'locale', 'name' => 'name'],
            ['conflict_target' => 'code, locale'],
        ];

        yield 'conflict_target given as sql with quotes and spaces' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."code" = temp."reference" AND t."locale" = temp."lang"',
            ['reference' => 'code', 'lang' => 'locale', 'name' => 'name'],
            ['conflict_target' => ['sql' => ' ( "code" ,locale ) ']],
        ];

        yield 'key computed with a sql expression' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = lower(temp.reference)',
            ['reference' => ['property' => 'id', 'sql' => 'lower(temp.reference)'], 'name' => 'name'],
        ];

        yield 'value computed with a sql expression' => [
            'UPDATE "article" t SET "name" = upper(temp.name), "status" = \'enabled\''
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            [
                'reference' => 'id',
                'name' => ['property' => 'name', 'sql' => 'upper(temp.name)'],
                'status' => ['property' => 'status', 'sql' => "'enabled'"],
            ],
        ];

        yield 'update_sql takes precedence over sql' => [
            'UPDATE "article" t SET "updated_at" = NOW(), "name" = COALESCE(temp.name, t.name)'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            [
                'reference' => 'id',
                'date' => ['property' => 'updated_at', 'sql' => 'temp.date', 'update_sql' => 'NOW()'],
                'name' => ['property' => 'name', 'update_sql' => 'COALESCE(temp.name, t.name)'],
            ],
        ];

        yield 'update_sql of the key is not used to match the rows' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            ['reference' => ['property' => 'id', 'update_sql' => 'excluded.id'], 'name' => 'name'],
        ];

        yield 'several properties for one column' => [
            'UPDATE "article" t SET "created_by" = temp."author", "updated_by" = temp."author"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            ['reference' => 'id', 'author' => ['property' => ['created_by', 'updated_by']]],
        ];

        yield 'key mapped together with another property' => [
            'UPDATE "article" t SET "legacy_id" = temp."reference", "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            ['reference' => ['property' => ['id', 'legacy_id']], 'name' => 'name'],
        ];

        yield 'non_updateable_fields' => [
            'UPDATE "article" t SET "name" = temp."name", "updated_by" = temp."author"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            [
                'reference' => 'id',
                'name' => 'name',
                'description' => 'description',
                'author' => ['property' => ['created_by', 'updated_by']],
            ],
            ['non_updateable_fields' => ['description', 'created_by']],
        ];

        yield 'joins' => [
            'UPDATE "article" t SET "brand_id" = b.id'
            .' FROM "import"."article" temp INNER JOIN brand b ON b.code = temp.brand'
            .' WHERE t."id" = temp."reference"',
            ['reference' => 'id', 'brand' => ['property' => 'brand_id', 'sql' => 'b.id']],
            ['joins' => 'INNER JOIN brand b ON b.code = temp.brand'],
        ];

        yield 'copy_condition is isolated from the matching condition' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference" AND (temp.name IS NOT NULL OR t.locked = false)',
            ['reference' => 'id', 'name' => 'name'],
            ['copy_condition' => 'temp.name IS NOT NULL OR t.locked = false'],
        ];

        yield 'joins and copy_condition' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp LEFT JOIN brand b ON b.code = temp.brand'
            .' WHERE t."id" = temp."reference" AND (b.id IS NOT NULL)',
            ['reference' => 'id', 'name' => 'name'],
            ['joins' => 'LEFT JOIN brand b ON b.code = temp.brand', 'copy_condition' => 'b.id IS NOT NULL'],
        ];

        yield 'distinct is ignored' => [
            'UPDATE "article" t SET "name" = temp."name"'
            .' FROM "import"."article" temp'
            .' WHERE t."id" = temp."reference"',
            ['reference' => 'id', 'name' => 'name'],
            ['distinct' => true],
        ];
    }

    /**
     * @dataProvider provideMysqlCases
     */
    public function testMysqlQueries(string $expectedSql, string $expectedCountSql, array $mapping, array $strategyOptions = []): void
    {
        $connection = $this->createConnection(new MySQLPlatform());
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with($this->callback(function (string $sql) use ($expectedSql): bool {
                $this->assertSame($expectedSql, $this->normalize($sql));

                return true;
            }))
            // MySQL only reports the rows whose values have changed
            ->willReturn(0)
        ;
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with($this->callback(function (string $sql) use ($expectedCountSql): bool {
                $this->assertSame($expectedCountSql, $this->normalize($sql));

                return true;
            }))
            ->willReturn('2')
        ;

        $this->assertSame(2, (new UpdateStrategy($connection))->copy($this->createResource($mapping, $strategyOptions)));
    }

    public function provideMysqlCases(): iterable
    {
        yield 'example of the documentation' => [
            'UPDATE `article` t INNER JOIN `import`.`article` temp ON TRUE'
            .' SET t.`name` = temp.`name`, t.`description` = temp.`description`'
            .' WHERE t.`id` = temp.`reference`',
            'SELECT COUNT(*) FROM `article` t WHERE EXISTS ('
            .' SELECT 1 FROM `import`.`article` temp WHERE t.`id` = temp.`reference` )',
            ['reference' => 'id', 'name' => 'name', 'description' => 'description'],
        ];

        yield 'composite key with backticks' => [
            'UPDATE `article` t INNER JOIN `import`.`article` temp ON TRUE'
            .' SET t.`name` = temp.`name`'
            .' WHERE t.`code` = temp.`reference` AND t.`locale` = temp.`lang`',
            'SELECT COUNT(*) FROM `article` t WHERE EXISTS ('
            .' SELECT 1 FROM `import`.`article` temp WHERE t.`code` = temp.`reference` AND t.`locale` = temp.`lang` )',
            ['reference' => 'code', 'lang' => 'locale', 'name' => 'name'],
            ['conflict_target' => ['sql' => '(`code`, `locale`)']],
        ];

        yield 'copy_condition' => [
            'UPDATE `article` t INNER JOIN `import`.`article` temp ON TRUE'
            .' SET t.`name` = temp.`name`'
            .' WHERE t.`id` = temp.`reference` AND (temp.name IS NOT NULL OR t.locked = 0)',
            'SELECT COUNT(*) FROM `article` t WHERE EXISTS ('
            .' SELECT 1 FROM `import`.`article` temp WHERE t.`id` = temp.`reference` AND (temp.name IS NOT NULL OR t.locked = 0) )',
            ['reference' => 'id', 'name' => 'name'],
            ['copy_condition' => 'temp.name IS NOT NULL OR t.locked = 0'],
        ];

        yield 'joins and copy_condition' => [
            'UPDATE `article` t INNER JOIN `import`.`article` temp ON TRUE LEFT JOIN brand b ON b.code = temp.brand'
            .' SET t.`brand_id` = b.id'
            .' WHERE t.`id` = temp.`reference` AND (b.id IS NOT NULL)',
            'SELECT COUNT(*) FROM `article` t WHERE EXISTS ('
            .' SELECT 1 FROM `import`.`article` temp LEFT JOIN brand b ON b.code = temp.brand'
            .' WHERE t.`id` = temp.`reference` AND (b.id IS NOT NULL) )',
            ['reference' => 'id', 'brand' => ['property' => 'brand_id', 'sql' => 'b.id']],
            ['joins' => 'LEFT JOIN brand b ON b.code = temp.brand', 'copy_condition' => 'b.id IS NOT NULL'],
        ];

        yield 'key computed from a joined table' => [
            'UPDATE `article` t INNER JOIN `import`.`article` temp ON TRUE INNER JOIN product p ON p.code = temp.code'
            .' SET t.`name` = temp.`name`'
            .' WHERE t.`id` = p.id',
            'SELECT COUNT(*) FROM `article` t WHERE EXISTS ('
            .' SELECT 1 FROM `import`.`article` temp INNER JOIN product p ON p.code = temp.code WHERE t.`id` = p.id )',
            ['code' => ['property' => 'id', 'sql' => 'p.id'], 'name' => 'name'],
            ['joins' => 'INNER JOIN product p ON p.code = temp.code'],
        ];

        yield 'sql, update_sql, several properties and non_updateable_fields' => [
            'UPDATE `article` t INNER JOIN `import`.`article` temp ON TRUE'
            .' SET t.`name` = upper(temp.name), t.`updated_at` = NOW(), t.`updated_by` = temp.`author`'
            .' WHERE t.`id` = lower(temp.reference)',
            'SELECT COUNT(*) FROM `article` t WHERE EXISTS ('
            .' SELECT 1 FROM `import`.`article` temp WHERE t.`id` = lower(temp.reference) )',
            [
                'reference' => ['property' => 'id', 'sql' => 'lower(temp.reference)'],
                'name' => ['property' => 'name', 'sql' => 'upper(temp.name)'],
                'date' => ['property' => 'updated_at', 'sql' => 'temp.date', 'update_sql' => 'NOW()'],
                'description' => 'description',
                'author' => ['property' => ['created_by', 'updated_by']],
            ],
            ['non_updateable_fields' => ['description', 'created_by']],
        ];
    }

    public function testMariadbIsHandledAsMysql(): void
    {
        if (!class_exists(MariaDBPlatform::class)) {
            $this->markTestSkipped('doctrine/dbal has no MariaDBPlatform in this version');
        }

        $connection = $this->createConnection(new MariaDBPlatform());
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with($this->callback(function (string $sql): bool {
                $this->assertSame(
                    'UPDATE `article` t INNER JOIN `import`.`article` temp ON TRUE SET t.`name` = temp.`name` WHERE t.`id` = temp.`reference`',
                    $this->normalize($sql)
                );

                return true;
            }))
            ->willReturn(1)
        ;
        $connection->expects($this->once())->method('fetchOne')->willReturn(3);

        $this->assertSame(3, (new UpdateStrategy($connection))->copy($this->createResource(['reference' => 'id', 'name' => 'name'])));
    }

    public function testRowCountIsCastToInteger(): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->method('executeStatement')->willReturn('12');

        $this->assertSame(12, (new UpdateStrategy($connection))->copy($this->createResource()));
    }

    public function testNoMatchingRowReturnsZero(): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->method('executeStatement')->willReturn(0);

        $this->assertSame(0, (new UpdateStrategy($connection))->copy($this->createResource()));
    }

    /**
     * @dataProvider providePlatforms
     */
    public function testQueriesAreExecutedInATransaction(AbstractPlatform $platform, array $expectedCalls): void
    {
        $calls = [];
        $connection = $this->createConnection($platform);
        $connection->method('beginTransaction')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'beginTransaction';

            return true;
        });
        $connection->method('executeStatement')->willReturnCallback(function () use (&$calls): int {
            $calls[] = 'executeStatement';

            return 1;
        });
        $connection->method('fetchOne')->willReturnCallback(function () use (&$calls): string {
            $calls[] = 'fetchOne';

            return '1';
        });
        $connection->method('commit')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'commit';

            return true;
        });
        $connection->expects($this->never())->method('rollBack');

        (new UpdateStrategy($connection))->copy($this->createResource());

        $this->assertSame($expectedCalls, $calls);
    }

    public function providePlatforms(): iterable
    {
        yield 'PostgreSQL' => [new PostgreSQLPlatform(), ['beginTransaction', 'executeStatement', 'commit']];

        yield 'MySQL' => [new MySQLPlatform(), ['beginTransaction', 'fetchOne', 'executeStatement', 'commit']];
    }

    /**
     * @dataProvider provideFailingMethods
     */
    public function testSqlErrorsAreRolledBackAndRethrown(AbstractPlatform $platform, string $failingMethod): void
    {
        $exception = new \RuntimeException('SQL error');

        $connection = $this->createConnection($platform);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('rollBack');
        $connection->expects('commit' === $failingMethod ? $this->once() : $this->never())->method('commit');
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('fetchOne')->willReturn('1');
        $connection->method($failingMethod)->willThrowException($exception);

        try {
            (new UpdateStrategy($connection))->copy($this->createResource());
            $this->fail('The SQL error should not be swallowed');
        } catch (\RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function provideFailingMethods(): iterable
    {
        yield 'PostgreSQL update' => [new PostgreSQLPlatform(), 'executeStatement'];

        yield 'PostgreSQL commit' => [new PostgreSQLPlatform(), 'commit'];

        yield 'MySQL update' => [new MySQLPlatform(), 'executeStatement'];

        yield 'MySQL row count' => [new MySQLPlatform(), 'fetchOne'];
    }

    public function testCommitErrorIsNotHiddenWhenTheTransactionIsAlreadyClosed(): void
    {
        $exception = new \RuntimeException('foreign key violation');

        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('commit')->willThrowException($exception);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects($this->never())->method('rollBack');

        $this->expectExceptionObject($exception);

        (new UpdateStrategy($connection))->copy($this->createResource());
    }

    public function testPhpErrorsAreRolledBackAndRethrown(): void
    {
        $connection = $this->createConnection(new PostgreSQLPlatform());
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('rollBack');
        $connection->method('executeStatement')->willThrowException(new \TypeError('not an exception'));

        $this->expectException(\TypeError::class);

        (new UpdateStrategy($connection))->copy($this->createResource());
    }

    /**
     * @dataProvider provideInvalidConfigurations
     */
    public function testInvalidConfigurationIsRejectedBeforeAnyQuery(string $message, array $mapping, array $strategyOptions = []): void
    {
        foreach ([new PostgreSQLPlatform(), new MySQLPlatform()] as $platform) {
            $connection = $this->createConnection($platform);
            $connection->expects($this->never())->method('beginTransaction');
            $connection->expects($this->never())->method('executeStatement');
            $connection->expects($this->never())->method('fetchOne');

            try {
                (new UpdateStrategy($connection))->copy($this->createResource($mapping, $strategyOptions));
                $this->fail('The configuration should be rejected');
            } catch (ImportException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function provideInvalidConfigurations(): iterable
    {
        $mapping = ['reference' => 'id', 'name' => 'name'];
        $conflictTargetMessage = 'update strategy requires the conflict_target option';

        yield 'conflict_target not set' => [$conflictTargetMessage, $mapping, ['conflict_target' => null]];

        yield 'empty conflict_target' => [$conflictTargetMessage, $mapping, ['conflict_target' => '']];

        yield 'blank conflict_target' => [$conflictTargetMessage, $mapping, ['conflict_target' => ' ']];

        yield 'conflict_target with an empty column' => [$conflictTargetMessage, $mapping, ['conflict_target' => 'id,']];

        yield 'conflict_target is an expression' => [$conflictTargetMessage, $mapping, ['conflict_target' => 'lower(id)']];

        yield 'conflict_target sql without parentheses' => [$conflictTargetMessage, $mapping, ['conflict_target' => ['sql' => 'id']]];

        yield 'conflict_target of a partial index' => [$conflictTargetMessage, $mapping, ['conflict_target' => ['sql' => '(id) WHERE deleted_at IS NULL']]];

        yield 'conflict_target on a constraint' => [$conflictTargetMessage, $mapping, ['conflict_target' => ['sql' => 'ON CONSTRAINT article_pkey']]];

        yield 'conflict_target column is not mapped' => [
            'the column "code" of conflict_target must be mapped',
            $mapping,
            ['conflict_target' => 'code'],
        ];

        yield 'one column of a composite conflict_target is not mapped' => [
            'the column "locale" of conflict_target must be mapped',
            $mapping,
            ['conflict_target' => 'id, locale'],
        ];

        yield 'conflict_target names the import column instead of the target column' => [
            'the column "reference" of conflict_target must be mapped',
            $mapping,
            ['conflict_target' => 'reference'],
        ];

        yield 'only the key is mapped' => ['the mapping has no column to update', ['reference' => 'id']];

        yield 'every mapped column is non updateable' => [
            'the mapping has no column to update',
            $mapping,
            ['non_updateable_fields' => ['name']],
        ];

        yield 'mapping without property' => [
            'the mapping has no column to update',
            ['reference' => 'id', 'name' => ['sql' => 'upper(temp.name)']],
        ];

        $upsertSyntaxes = [
            'excluded.name',
            'COALESCE(EXCLUDED."name", t.name)',
            '"excluded"."name"',
            'VALUES(name)',
            'COALESCE(values (`name`), t.name)',
        ];

        foreach ($upsertSyntaxes as $updateSql) {
            yield 'update_sql written for insert_or_update: '.$updateSql => [
                'the update_sql of the column "name" cannot use "excluded." or "VALUES()"',
                ['reference' => 'id', 'name' => ['property' => 'name', 'update_sql' => $updateSql]],
            ];
        }
    }

    public function testUnsupportedPlatformIsRejected(): void
    {
        $connection = $this->createConnection($this->createMock(AbstractPlatform::class));
        $connection->expects($this->never())->method('beginTransaction');
        $connection->expects($this->never())->method('executeStatement');

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('update strategy is not implemented for');

        (new UpdateStrategy($connection))->copy($this->createResource());
    }

    /**
     * @return Connection&MockObject
     */
    private function createConnection(AbstractPlatform $platform): Connection
    {
        $quote = $platform instanceof PostgreSQLPlatform ? '"' : '`';

        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('quoteIdentifier')->willReturnCallback(static function (string $identifier) use ($quote): string {
            return $quote.implode($quote.'.'.$quote, explode('.', $identifier)).$quote;
        });

        return $connection;
    }

    /**
     * Builds the resource from a raw configuration, as written in the YAML
     * files, to cover its normalization by ImportConfiguration.
     */
    private function createResource(?array $mapping = null, array $strategyOptions = [], string $target = 'article'): ImportResource
    {
        $config = (new Processor())->processConfiguration(new ImportConfiguration(), ['lephare_import' => [
            'name' => 'articles',
            'source_dir' => 'var/exchange/input',
            'resources' => [
                'copy_article' => [
                    'tablename' => 'import.article',
                    'copy' => [
                        'target' => $target,
                        'strategy' => 'update',
                        'strategy_options' => array_filter(
                            $strategyOptions + ['conflict_target' => 'id'],
                            static fn ($value): bool => null !== $value
                        ),
                        'mapping' => $mapping ?? ['reference' => 'id', 'name' => 'name', 'description' => 'description'],
                    ],
                ],
            ],
        ]]);

        return new ImportResource('copy_article', $config['resources']['copy_article']);
    }

    private function normalize(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
