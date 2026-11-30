<?php

namespace Omnibridge\Schema\Database;

use Omnibridge\Schema\Column;
use Omnibridge\Schema\Description;
use Omnibridge\Schema\ForeignKey;
use Omnibridge\Schema\Index;
use Omnibridge\Schema\Table;

/**
 * The CREATE statements of a description's tables for MySQL 8, written from
 * the description alone - no ORM, no DBAL: a CREATE TABLE per table, in the
 * description's order (by name), its columns in their order, its indexes and
 * unique indexes (fulltext and spatial ones by their flag) and its primary key
 * inside, the table's character set, collation and engine after; then an
 * ALTER TABLE ... ADD CONSTRAINT per foreign key, once every table exists (a
 * table may reference one created after it, or itself).
 *
 * A column's SQL type is MySqlSchema::columnType()'s, what information_schema
 * reads back, but a boolean's: TINYINT, as DBAL 4 writes it (MySQL 8 reads
 * tinyint, where TINYINT(1) reads tinyint(1)); an application's own types are
 * resolved by ColumnTypes first (an alias, an ENUM, a SET). The defaults are
 * written as DBAL writes them (Literals), none on a TEXT or a BLOB column
 * (MySQL refuses a literal there); a nullable column without one gets DEFAULT
 * NULL. Every name is quoted with backticks.
 *
 * So the database these statements make reads back, column for column, as the
 * one Doctrine's SchemaTool makes from the same mapping (plan "omnibase
 * agnostic", step F7a: information_schema compared on lesringostars).
 *
 * alter() (AlterStatements) brings a database read by MySqlSchema::read() to
 * the description, comparing each table as MySqlSchema::differences() does
 * (MySqlSchema::expected()), one ALTER TABLE a change, in this order: the
 * foreign keys that differ, that the description does not hold or whose
 * columns (on either side) change are dropped; the indexes that differ or
 * that the description does not hold are dropped; the new tables are created;
 * the missing columns are added (after the column the description puts before
 * them) and the changed ones modified; the columns the description does not
 * hold are dropped; the primary key is changed; the missing indexes are
 * added; the missing foreign keys are added, the new tables' among them. A
 * table the description does not hold is never dropped.
 */
final class MySqlStatements implements Statements, AlterStatements
{
    /**
     * @param string      $charset   the tables' character set
     * @param string|null $collation the tables' collation, null for the character set's default
     * @param string      $engine    the tables' engine
     */
    public function __construct(
        private readonly ColumnTypes $types = new ColumnTypes(),
        private readonly string $charset = 'utf8mb4',
        private readonly ?string $collation = 'utf8mb4_unicode_ci',
        private readonly string $engine = 'InnoDB',
    ) {
    }

    public function driver(): string
    {
        return 'mysql';
    }

    public function create(Description $description): array
    {
        $statements = [];
        foreach ($description->tables as $table) {
            $statements[] = $this->table($table);
        }
        foreach ($description->tables as $table) {
            foreach ($table->foreignKeys as $foreignKey) {
                $statements[] = 'ALTER TABLE '.self::quote($table->name).' ADD '.self::foreignKey($foreignKey);
            }
        }

        return $statements;
    }

    public function alter(Description $description, array $tables): array
    {
        $schema = MySqlSchema::of($tables, $this->types->mysql());
        $dropKeys = [];
        $dropIndexes = [];
        $create = [];
        $columns = [];
        $dropColumns = [];
        $primaryKeys = [];
        $addIndexes = [];
        $addKeys = [];

        // The columns whose declaration changes: a foreign key on them (either side) is dropped and added again.
        $changed = [];
        $expected = [];
        foreach ($description->tables as $name => $table) {
            if (!isset($tables[$name])) {
                continue;
            }
            $expected[$name] = $schema->expected($table);
            foreach ($expected[$name]['columns'] as $column => $properties) {
                if (isset($tables[$name]['columns'][$column]) && !MySqlSchema::sameColumn($properties, $tables[$name]['columns'][$column])) {
                    $changed[$name][$column] = true;
                }
            }
        }

        foreach ($description->tables as $name => $table) {
            if (!isset($tables[$name])) {
                $create[] = $this->table($table);
                foreach ($table->foreignKeys as $foreignKey) {
                    $addKeys[] = 'ALTER TABLE '.self::quote($name).' ADD '.self::foreignKey($foreignKey);
                }
                continue;
            }
            $actual = $tables[$name];
            $wanted = $expected[$name];

            foreach ($actual['foreignKeys'] as $key => $properties) {
                if (!isset($wanted['foreignKeys'][$key]) || $wanted['foreignKeys'][$key] != $properties || self::touches($changed, $name, $properties)) {
                    $dropKeys[] = 'ALTER TABLE '.self::quote($name).' DROP FOREIGN KEY '.self::quote($key);
                }
            }
            foreach ($table->foreignKeys as $foreignKey) {
                $actualKey = $actual['foreignKeys'][$foreignKey->name] ?? null;
                if (null === $actualKey || $actualKey != $wanted['foreignKeys'][$foreignKey->name] || self::touches($changed, $name, $actualKey)) {
                    $addKeys[] = 'ALTER TABLE '.self::quote($name).' ADD '.self::foreignKey($foreignKey);
                }
            }

            foreach ($actual['indexes'] as $index => $properties) {
                if (!isset($wanted['indexes'][$index]) || $wanted['indexes'][$index] != $properties) {
                    $dropIndexes[] = 'ALTER TABLE '.self::quote($name).' DROP INDEX '.self::quote($index);
                }
            }
            foreach ($table->indexes as $index) {
                if (!isset($actual['indexes'][$index->name]) || $actual['indexes'][$index->name] != $wanted['indexes'][$index->name]) {
                    $addIndexes[] = 'ALTER TABLE '.self::quote($name).' ADD '.self::index($index);
                }
            }

            $previous = null;
            foreach ($table->columns as $column => $declaration) {
                if (!isset($actual['columns'][$column])) {
                    $columns[] = 'ALTER TABLE '.self::quote($name).' ADD '.$this->column($declaration).(null === $previous ? ' FIRST' : ' AFTER '.self::quote($previous));
                } elseif (isset($changed[$name][$column])) {
                    $columns[] = 'ALTER TABLE '.self::quote($name).' MODIFY '.$this->column($declaration);
                }
                $previous = $column;
            }
            foreach (array_diff_key($actual['columns'], $table->columns) as $column => $_) {
                $dropColumns[] = 'ALTER TABLE '.self::quote($name).' DROP '.self::quote($column);
            }

            if ($table->primaryKey !== $actual['primaryKey']) {
                $change = [] === $actual['primaryKey'] ? [] : ['DROP PRIMARY KEY'];
                if ([] !== $table->primaryKey) {
                    $change[] = 'ADD PRIMARY KEY ('.self::quoteAll($table->primaryKey).')';
                }
                $primaryKeys[] = 'ALTER TABLE '.self::quote($name).' '.implode(', ', $change);
            }
        }

        return [...$dropKeys, ...$dropIndexes, ...$create, ...$columns, ...$dropColumns, ...$primaryKeys, ...$addIndexes, ...$addKeys];
    }

    /**
     * Whether a foreign key is on a changed column, its own or a referenced one.
     *
     * @param array<string, array<string, true>> $changed the changed columns, by table
     * @param array{columns: list<string>, table: string, referencedColumns: list<string>, onDelete: ?string, onUpdate: ?string} $key
     */
    private static function touches(array $changed, string $table, array $key): bool
    {
        foreach ($key['columns'] as $column) {
            if (isset($changed[$table][$column])) {
                return true;
            }
        }
        foreach ($key['referencedColumns'] as $column) {
            if (isset($changed[$key['table']][$column])) {
                return true;
            }
        }

        return false;
    }

    /** The CREATE TABLE of one table: its columns, indexes and primary key, its options. */
    public function table(Table $table): string
    {
        if ([] === $table->columns) {
            throw new \LogicException(\sprintf('The table %s has no column.', $table->name));
        }

        $parts = [];
        foreach ($table->columns as $column) {
            $parts[] = $this->column($column);
        }
        foreach ($table->indexes as $index) {
            $parts[] = self::index($index);
        }
        if ([] !== $table->primaryKey) {
            $parts[] = 'PRIMARY KEY ('.self::quoteAll($table->primaryKey).')';
        }

        $options = 'DEFAULT CHARACTER SET '.$this->charset.(null === $this->collation ? '' : ' COLLATE `'.$this->collation.'`').' ENGINE = '.$this->engine;

        return 'CREATE TABLE '.self::quote($table->name).' ('.implode(', ', $parts).') '.$options;
    }

    /** A column's declaration: its name, SQL type, default, NOT NULL, AUTO_INCREMENT. */
    public function column(Column $column): string
    {
        $resolved = $this->types->resolve($column);
        $type = $this->sqlType($resolved);

        $default = \in_array($resolved->type, ['text', 'blob', 'array', 'simple_array', 'object'], true) ? null : Literals::default($resolved, true);
        $declaration = self::quote($column->name).' '.$type.($column->autoincrement ? ' AUTO_INCREMENT' : '');
        if (null !== $default) {
            $declaration .= ' DEFAULT '.$default;
        } elseif ($column->nullable) {
            $declaration .= ' DEFAULT NULL';
        }

        return $declaration.($column->nullable ? '' : ' NOT NULL');
    }

    /** The SQL type written for a column (portable type, ColumnTypes::resolve()'d). */
    public function sqlType(Column $column): string
    {
        return 'boolean' === $column->type ? 'tinyint' : MySqlSchema::of([])->columnType($column);
    }

    private static function index(Index $index): string
    {
        $kind = match (true) {
            $index->unique => 'UNIQUE INDEX',
            \in_array('fulltext', $index->flags, true) => 'FULLTEXT INDEX',
            \in_array('spatial', $index->flags, true) => 'SPATIAL INDEX',
            default => 'INDEX',
        };

        return $kind.' '.self::quote($index->name).' ('.self::quoteAll($index->columns).')';
    }

    private static function foreignKey(ForeignKey $foreignKey): string
    {
        return 'CONSTRAINT '.self::quote($foreignKey->name).' FOREIGN KEY ('.self::quoteAll($foreignKey->columns).') REFERENCES '.self::quote($foreignKey->table).' ('.self::quoteAll($foreignKey->referencedColumns).')'
            .(null === $foreignKey->onUpdate ? '' : ' ON UPDATE '.strtoupper($foreignKey->onUpdate))
            .(null === $foreignKey->onDelete ? '' : ' ON DELETE '.strtoupper($foreignKey->onDelete));
    }

    private static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /** @param list<string> $names */
    private static function quoteAll(array $names): string
    {
        return implode(', ', array_map(self::quote(...), $names));
    }
}
