<?php

namespace Omnibridge\Schema\Database;

use Omnibridge\Schema\Column;
use Omnibridge\Schema\Description;
use Omnibridge\Schema\ForeignKey;
use Omnibridge\Schema\Index;
use Omnibridge\Schema\Table;

/**
 * The CREATE statements of a description's tables for SQLite, written from the
 * description alone - no ORM, no DBAL: a CREATE TABLE per table, in the
 * description's order (by name), with its columns, its primary key and its
 * foreign keys inside (SQLite adds none later), then a CREATE INDEX or CREATE
 * UNIQUE INDEX per index (a fulltext or spatial flag means nothing to SQLite:
 * a plain index, as DBAL writes it).
 *
 * The SQL types are those DBAL 4 declares on SQLite, which SQLite keeps as
 * written (PRAGMA table_info): VARCHAR(n), CHAR(n), CLOB for any text, JSON,
 * serialized array, enumeration and set, INTEGER, SMALLINT, BIGINT, BOOLEAN,
 * DOUBLE PRECISION, REAL, NUMERIC(p, s), DATETIME, DATE, TIME, BLOB; an
 * auto-increment column is INTEGER PRIMARY KEY AUTOINCREMENT (the table then
 * has no other primary key clause). Defaults as DBAL writes them (Literals),
 * DEFAULT NULL on a nullable column without one; foreign keys NOT DEFERRABLE
 * INITIALLY IMMEDIATE. Every name is quoted with double quotes.
 *
 * alter() (AlterStatements) brings a database read by SqliteSchema::read() to
 * the description, comparing each table as SqliteSchema::differences() does
 * (SqliteSchema::expected()). SQLite's ALTER TABLE adds a column and little
 * else, so a table changes in one of two ways:
 *
 * - only new columns at the end of the table, each one SQLite can add (no
 *   auto-increment, nullable or with a default; a foreign key is a table
 *   constraint here, which ALTER TABLE cannot add), and changed indexes: an
 *   ALTER TABLE ... ADD COLUMN per column, a DROP INDEX and a CREATE INDEX per
 *   index;
 * - anything else (a column changed, dropped or put between two others, the
 *   primary key, a foreign key): the table rebuilt as SQLite documents it -
 *   CREATE TABLE "__omnibridge_new_<table>" with the description's
 *   definition, INSERT INTO it the rows of the columns both hold, DROP TABLE
 *   of the old one, ALTER TABLE ... RENAME TO the table's name, its indexes
 *   created again.
 *
 * The new tables are created, with their indexes, before any rebuild. When a
 * table is rebuilt the statements begin with PRAGMA foreign_keys = OFF and end
 * with PRAGMA foreign_keys = ON: dropping the old table must neither cascade
 * nor be refused for the rows that reference it. That pragma does nothing
 * inside a transaction, so whoever runs the statements in one runs these two
 * outside it (SchemaCreator::update() does, and gives the connection back the
 * value it had).
 */
final class SqliteStatements implements Statements, AlterStatements
{
    /** The prefix of the table a rebuild writes before it takes the table's name (alter()). */
    public const REBUILT = '__omnibridge_new_';

    public function __construct(private readonly ColumnTypes $types = new ColumnTypes())
    {
    }

    public function driver(): string
    {
        return 'sqlite';
    }

    public function create(Description $description): array
    {
        $statements = [];
        foreach ($description->tables as $table) {
            $statements[] = $this->table($table);
            array_push($statements, ...$this->indexes($table));
        }

        return $statements;
    }

    public function alter(Description $description, array $tables): array
    {
        $schema = SqliteSchema::of($tables, $this->types);
        $create = [];
        $changes = [];
        $rebuilt = false;
        foreach ($description->tables as $name => $table) {
            if (!isset($tables[$name])) {
                $create[] = $this->table($table);
                array_push($create, ...$this->indexes($table));
                continue;
            }
            $actual = $tables[$name];
            $expected = $schema->expected($table);
            // Read back as expected, the columns in their order (SqliteSchema::differences() compares the order too).
            if ($expected == $actual && array_keys($expected['columns']) === array_keys($actual['columns'])) {
                continue;
            }

            if ($this->addable($table, $expected, $actual)) {
                foreach (array_diff_key($table->columns, $actual['columns']) as $column) {
                    $changes[] = 'ALTER TABLE '.self::quote($name).' ADD COLUMN '.$this->column($column);
                }
                foreach ($actual['indexes'] as $index => $properties) {
                    if (!isset($expected['indexes'][$index]) || $expected['indexes'][$index] != $properties) {
                        $changes[] = 'DROP INDEX '.self::quote($index);
                    }
                }
                foreach ($table->indexes as $index) {
                    if (!isset($actual['indexes'][$index->name]) || $actual['indexes'][$index->name] != $expected['indexes'][$index->name]) {
                        $changes[] = $this->index($table, $index);
                    }
                }
                continue;
            }

            $rebuilt = true;
            $temporary = self::REBUILT.$name;
            $common = self::quoteAll(array_values(array_intersect(array_keys($table->columns), array_keys($actual['columns']))));
            $changes[] = $this->table(new Table($temporary, $table->columns, $table->primaryKey, [], $table->foreignKeys));
            if ('' !== $common) {
                $changes[] = 'INSERT INTO '.self::quote($temporary).' ('.$common.') SELECT '.$common.' FROM '.self::quote($name);
            }
            $changes[] = 'DROP TABLE '.self::quote($name);
            $changes[] = 'ALTER TABLE '.self::quote($temporary).' RENAME TO '.self::quote($name);
            array_push($changes, ...$this->indexes($table));
        }

        return $rebuilt
            ? ['PRAGMA foreign_keys = OFF', ...$create, ...$changes, 'PRAGMA foreign_keys = ON']
            : [...$create, ...$changes];
    }

    /**
     * Whether ALTER TABLE ... ADD COLUMN and the indexes' statements are enough: the table read holds the
     * description's columns in their order, then only new ones SQLite can add, the same primary key and foreign keys.
     *
     * @param array{columns: array<string, array{type: string, nullable: bool, default: ?string, autoincrement: bool}>, primaryKey: list<string>, indexes: array<string, array{columns: list<string>, unique: bool, flags: list<string>}>, foreignKeys: array<string, array{columns: list<string>, table: string, referencedColumns: list<string>, onDelete: ?string, onUpdate: ?string}>} $expected SqliteSchema::expected()'s
     * @param array{columns: array<string, array{type: string, nullable: bool, default: ?string, autoincrement: bool}>, primaryKey: list<string>, indexes: array<string, array{columns: list<string>, unique: bool, flags: list<string>}>, foreignKeys: array<string, array{columns: list<string>, table: string, referencedColumns: list<string>, onDelete: ?string, onUpdate: ?string}>} $actual   as SqliteSchema::read() reads the table
     */
    private function addable(Table $table, array $expected, array $actual): bool
    {
        if ($expected['primaryKey'] !== $actual['primaryKey'] || $expected['foreignKeys'] != $actual['foreignKeys']) {
            return false;
        }
        $kept = array_slice($expected['columns'], 0, \count($actual['columns']), true);
        if ($kept !== $actual['columns']) {
            return false;
        }
        foreach (array_diff_key($table->columns, $actual['columns']) as $column) {
            $resolved = $this->types->resolve($column);
            if ($column->autoincrement || (!$column->nullable && null === Literals::default($resolved))) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> the CREATE INDEX of each of the table's indexes */
    private function indexes(Table $table): array
    {
        return array_map(fn (Index $index): string => $this->index($table, $index), array_values($table->indexes));
    }

    private function index(Table $table, Index $index): string
    {
        return 'CREATE '.($index->unique ? 'UNIQUE ' : '').'INDEX '.self::quote($index->name).' ON '.self::quote($table->name).' ('.self::quoteAll($index->columns).')';
    }

    /** The CREATE TABLE of one table: its columns, primary key and foreign keys. */
    public function table(Table $table): string
    {
        if ([] === $table->columns) {
            throw new \LogicException(\sprintf('The table %s has no column.', $table->name));
        }

        $parts = [];
        $autoincrement = false;
        foreach ($table->columns as $column) {
            $parts[] = $this->column($column);
            $autoincrement = $autoincrement || $column->autoincrement;
        }
        if (!$autoincrement && [] !== $table->primaryKey) {
            $parts[] = 'PRIMARY KEY ('.self::quoteAll($table->primaryKey).')';
        }
        foreach ($table->foreignKeys as $foreignKey) {
            $parts[] = self::foreignKey($foreignKey);
        }

        return 'CREATE TABLE '.self::quote($table->name).' ('.implode(', ', $parts).')';
    }

    /** A column's declaration: its name, SQL type, default, NOT NULL. */
    public function column(Column $column): string
    {
        $resolved = $this->types->resolve($column);
        $declaration = self::quote($column->name).' '.$this->sqlType($resolved);

        $default = Literals::default($resolved);
        if (null !== $default) {
            $declaration .= ' DEFAULT '.$default;
        } elseif ($column->nullable) {
            $declaration .= ' DEFAULT NULL';
        }

        return $declaration.($column->nullable ? '' : ' NOT NULL');
    }

    /** The SQL type SQLite keeps for a column (portable type, ColumnTypes::resolve()'d), as DBAL 4 declares it. */
    public function sqlType(Column $column): string
    {
        if ($column->autoincrement && \in_array($column->type, ['integer', 'smallint', 'bigint'], true)) {
            return 'INTEGER PRIMARY KEY AUTOINCREMENT';
        }

        $unsigned = $column->unsigned ? ' UNSIGNED' : '';

        return match ($column->type) {
            'string', 'ascii_string' => ($column->fixed ? 'CHAR(' : 'VARCHAR(').($column->length ?? 255).')',
            'text', 'json', 'array', 'simple_array', 'object', 'enum', 'set' => 'CLOB',
            'integer' => 'INTEGER'.$unsigned,
            'smallint' => 'SMALLINT'.$unsigned,
            'bigint' => 'BIGINT'.$unsigned,
            'boolean' => 'BOOLEAN',
            'float' => 'DOUBLE PRECISION',
            'smallfloat' => 'REAL',
            'decimal' => 'NUMERIC('.($column->precision ?? 10).', '.($column->scale ?? 0).')',
            'datetime', 'datetime_immutable', 'datetimetz', 'datetimetz_immutable', 'utc_datetime', 'utc_datetime_immutable' => 'DATETIME',
            'date', 'date_immutable' => 'DATE',
            'time', 'time_immutable' => 'TIME',
            'guid' => 'CHAR(36)',
            'binary', 'blob' => 'BLOB',
            'dateinterval' => 'VARCHAR(255)',
            default => throw new \UnexpectedValueException(\sprintf('No SQL type for "%s" (column %s): give it in the ColumnTypes.', $column->type, $column->name)),
        };
    }

    private static function foreignKey(ForeignKey $foreignKey): string
    {
        return 'CONSTRAINT '.self::quote($foreignKey->name).' FOREIGN KEY ('.self::quoteAll($foreignKey->columns).') REFERENCES '.self::quote($foreignKey->table).' ('.self::quoteAll($foreignKey->referencedColumns).')'
            .(null === $foreignKey->onUpdate ? '' : ' ON UPDATE '.strtoupper($foreignKey->onUpdate))
            .(null === $foreignKey->onDelete ? '' : ' ON DELETE '.strtoupper($foreignKey->onDelete))
            .' NOT DEFERRABLE INITIALLY IMMEDIATE';
    }

    private static function quote(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    /** @param list<string> $names */
    private static function quoteAll(array $names): string
    {
        return implode(', ', array_map(self::quote(...), $names));
    }
}
