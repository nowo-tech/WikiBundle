<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Support;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\DBAL\Types\BlobType;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\DBAL\Types\DateImmutableType;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\DateTimeType;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\DateType;
use Doctrine\DBAL\Types\DecimalType;
use Doctrine\DBAL\Types\FloatType;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\JsonType;
use Doctrine\DBAL\Types\SimpleArrayType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\TimeImmutableType;
use Doctrine\DBAL\Types\TimeType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use LogicException;

use function array_change_key_case;
use function array_fill;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function sort;
use function sprintf;
use function str_pad;
use function strtolower;
use function substr;

use const STR_PAD_LEFT;

/**
 * MySQL 9.7 index-order regression probe (`innodb_native_foreign_keys=OFF`): MySQL 9.7 checks foreign keys in the SQL
 * layer and skips the child-side check when the first index led by the FK column is composite and the written row has
 * NULL in a later column of that index. On a fresh schema, {@see self::orphansAccepted()} writes, for every foreign key
 * of every table, one child row whose foreign key points at a parent that does not exist, every other nullable column
 * NULL and every other NOT NULL foreign key on a real parent row (each in its own rolled back transaction), and lists
 * the foreign keys that accepted it. {@see self::compositeFirstIndexes()} is the structural side on MySQL / MariaDB: the
 * foreign keys whose first index (MySQL's own key order) is composite with a nullable later column.
 */
final class ForeignKeyOrphanProbe
{
    private int $sequence = 0;

    /** @var array<string, list<Column>> */
    private array $columns = [];

    /** @var array<string, list<ForeignKeyConstraint>> */
    private array $foreignKeys = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Every foreign key of the schema, as `table(local columns) -> foreign table`.
     *
     * @return list<string>
     */
    public function foreignKeys(): array
    {
        $all = [];
        foreach ($this->tables() as $table) {
            foreach ($this->foreignKeysOf($table) as $foreignKey) {
                $all[] = $this->label($table, $foreignKey);
            }
        }

        return $all;
    }

    /**
     * The foreign keys that accepted a row pointing at a missing parent (empty when every one is enforced).
     *
     * @return list<string>
     */
    public function orphansAccepted(): array
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // SQLite enforces foreign keys only when asked to (outside a transaction).
            $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        }
        $accepted = [];
        foreach ($this->tables() as $table) {
            foreach ($this->foreignKeysOf($table) as $foreignKey) {
                $this->connection->beginTransaction();
                try {
                    $this->insertRow($table, [$table => true], $foreignKey);
                    $accepted[] = $this->label($table, $foreignKey);
                } catch (ForeignKeyConstraintViolationException) {
                    // enforced
                } finally {
                    $this->connection->rollBack();
                }
            }
        }

        return $accepted;
    }

    /**
     * MySQL / MariaDB only: the foreign keys whose first key led by the FK column (in the server's key order, as
     * `SHOW INDEX` lists it) is composite with a nullable later column.
     *
     * @return list<string>
     */
    public function compositeFirstIndexes(): array
    {
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return [];
        }
        $found = [];
        foreach ($this->tables() as $table) {
            /** @var array<string, list<string>> $keys */
            $keys = [];
            foreach ($this->connection->fetchAllAssociative('SHOW INDEX FROM ' . $this->quote($table)) as $row) {
                $row                               = array_change_key_case($row);
                $keys[(string) $row['key_name']][] = strtolower((string) $row['column_name']);
            }
            $nullable = [];
            foreach ($this->columnsOf($table) as $column) {
                $nullable[strtolower($column->getName())] = !$column->getNotnull();
            }
            foreach ($this->foreignKeysOf($table) as $foreignKey) {
                $local = array_map(strtolower(...), $foreignKey->getLocalColumns());
                foreach ($keys as $name => $columns) {
                    if ($columns[0] !== $local[0]) {
                        continue;
                    }
                    foreach (array_slice($columns, 1) as $later) {
                        if ($nullable[$later] ?? false) {
                            $found[] = sprintf('%s: first index %s (%s), %s nullable', $this->label($table, $foreignKey), $name, implode(', ', $columns), $later);
                            break;
                        }
                    }
                    break;
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function tables(): array
    {
        $tables = array_map(strtolower(...), $this->connection->createSchemaManager()->listTableNames());
        sort($tables);

        return $tables;
    }

    /** @return list<ForeignKeyConstraint> */
    private function foreignKeysOf(string $table): array
    {
        return $this->foreignKeys[$table] ??= array_values($this->connection->createSchemaManager()->listTableForeignKeys($table));
    }

    /** @return list<Column> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= array_values($this->connection->createSchemaManager()->listTableColumns($table));
    }

    private function label(string $table, ForeignKeyConstraint $foreignKey): string
    {
        return sprintf('%s(%s) -> %s', $table, implode(', ', $foreignKey->getLocalColumns()), strtolower($foreignKey->getForeignTableName()));
    }

    /**
     * Inserts one row into $table; with $orphan, that foreign key points at a missing parent. Returns the row's values.
     *
     * @param array<string, true> $path tables on the way (a NOT NULL foreign key cycle cannot be filled)
     *
     * @return array<string, mixed>
     */
    private function insertRow(string $table, array $path, ?ForeignKeyConstraint $orphan = null): array
    {
        $values = [];
        $types  = [];
        foreach ($this->foreignKeysOf($table) as $foreignKey) {
            $local   = array_map(strtolower(...), $foreignKey->getLocalColumns());
            $foreign = array_map(strtolower(...), $foreignKey->getForeignColumns());
            $parent  = strtolower($foreignKey->getForeignTableName());
            if ($foreignKey === $orphan) {
                foreach ($local as $i => $column) {
                    [$values[$column], $types[$column]] = $this->missingValue($parent, $foreign[$i]);
                }
                continue;
            }
            if (!$this->notNull($table, $local[0])) {
                continue; // NULL: no parent needed
            }
            if (isset($path[$parent])) {
                throw new LogicException(sprintf('NOT NULL foreign key cycle through %s', $parent));
            }
            $row = $this->insertRow($parent, $path + [$parent => true]);
            foreach ($local as $i => $column) {
                $values[$column] = $row[$foreign[$i]];
                $types[$column]  = $this->parameterType($this->column($parent, $foreign[$i]));
            }
        }
        foreach ($this->columnsOf($table) as $column) {
            $name = strtolower($column->getName());
            if (array_key_exists($name, $values) || !$column->getNotnull() || $column->getDefault() !== null) {
                continue;
            }
            [$values[$name], $types[$name]] = $this->value($column);
        }

        $names = array_keys($values);
        $this->connection->executeStatement(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', $this->quote($table), implode(', ', array_map($this->quote(...), $names)), implode(', ', array_fill(0, count($names), '?'))),
            array_values($values),
            array_values($types),
        );

        return $values;
    }

    private function notNull(string $table, string $column): bool
    {
        return $this->column($table, $column)->getNotnull();
    }

    private function column(string $table, string $name): Column
    {
        foreach ($this->columnsOf($table) as $column) {
            if (strtolower($column->getName()) === $name) {
                return $column;
            }
        }

        throw new LogicException(sprintf('No column %s.%s', $table, $name));
    }

    /**
     * A value of the parent's referenced column that no parent row has.
     *
     * @return array{0: int|string, 1: string}
     */
    private function missingValue(string $parent, string $column): array
    {
        $type = $this->column($parent, $column)->getType();
        if ($type instanceof IntegerType || $type instanceof SmallIntType || $type instanceof BigIntType) {
            return [32000, Types::INTEGER];
        }
        if ($type instanceof BinaryType || $type instanceof BlobType) {
            return [str_pad("\xde\xad", $this->column($parent, $column)->getLength() ?? 16, "\x00", STR_PAD_LEFT), Types::BINARY];
        }
        if ($type instanceof GuidType || ($this->column($parent, $column)->getLength() ?? 255) === 36) {
            return ['00000000-0000-4000-8000-00000000dead', Types::STRING];
        }

        return [substr('missing-parent-' . $parent, 0, $this->column($parent, $column)->getLength() ?? 255), Types::STRING];
    }

    /** @return array{0: bool|int|string, 1: string} */
    private function value(Column $column): array
    {
        $type     = $column->getType();
        $platform = $this->connection->getDatabasePlatform();
        $n        = ++$this->sequence;
        $length   = $column->getLength();

        return match (true) {
            $type instanceof IntegerType, $type instanceof SmallIntType, $type instanceof BigIntType => [$n, Types::INTEGER],
            $type instanceof BooleanType                                                             => [false, Types::BOOLEAN],
            $type instanceof DecimalType, $type instanceof FloatType                                 => ['0', Types::STRING],
            $type instanceof DateType, $type instanceof DateImmutableType                            => [(new DateTimeImmutable('2026-01-01'))->format($platform->getDateFormatString()), Types::STRING],
            $type instanceof TimeType, $type instanceof TimeImmutableType                            => ['00:00:00', Types::STRING],
            $type instanceof JsonType                                                                => ['[]', Types::STRING],
            $type instanceof SimpleArrayType                                                         => ['', Types::STRING],
            $type instanceof BinaryType, $type instanceof BlobType                                   => [str_pad((string) $n, $column->getFixed() && $length !== null ? $length : 4, '0', STR_PAD_LEFT), Types::BINARY],
            $type instanceof GuidType                                                                => [sprintf('00000000-0000-4000-8000-%012d', $n), Types::STRING],
            $this->isDateTime($type)                                                                 => [(new DateTimeImmutable('2026-01-01 00:00:00'))->format($platform->getDateTimeFormatString()), Types::STRING],
            default                                                                                  => [$length === 36 ? sprintf('00000000-0000-4000-8000-%012d', $n) : substr('v' . $n, 0, $length ?? 255), Types::STRING],
        };
    }

    private function isDateTime(Type $type): bool
    {
        return $type instanceof DateTimeType || $type instanceof DateTimeImmutableType || $type instanceof DateTimeTzType || $type instanceof DateTimeTzImmutableType;
    }

    private function parameterType(Column $column): string
    {
        $type = $column->getType();

        return match (true) {
            $type instanceof IntegerType, $type instanceof SmallIntType, $type instanceof BigIntType => Types::INTEGER,
            $type instanceof BinaryType, $type instanceof BlobType                                   => Types::BINARY,
            default                                                                                  => Types::STRING,
        };
    }

    private function quote(string $identifier): string
    {
        return $this->connection->getDatabasePlatform()->quoteSingleIdentifier($identifier);
    }
}
