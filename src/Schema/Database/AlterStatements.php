<?php

namespace Omnibridge\Schema\Database;

use Omnibridge\Schema\Description;

/**
 * The statements that bring an existing database of one kind to a description
 * (MySqlStatements, SqliteStatements): what omnibridge:schema:update runs on a
 * host without Doctrine, where Doctrine Migrations is not there to evolve the
 * tables an omnipack's or an application's upgrade changes. A separate
 * interface beside Statements (which creates the tables of an empty
 * database), so that a writer of Statements written elsewhere is not asked
 * for a method it lacks.
 *
 * The database is given as read (MySqlSchema::read(), SqliteSchema::read():
 * their `tables`), and the statements make differences() of the same reader
 * answer none once they have run:
 *
 * - a table of the description the database lacks is created;
 * - in a table both hold, a missing column is added, a column whose type,
 *   nullability, default or auto-increment differs is changed, a column,
 *   index or foreign key the description does not hold is dropped, an index
 *   or a foreign key that differs is dropped and created again, the primary
 *   key is changed when it differs;
 * - a table of the database the description does not hold is never dropped:
 *   it may be another tool's (doctrine_migration_versions, a cache table).
 *
 * Rows are kept wherever the change allows it; a column made NOT NULL without
 * a default over rows that hold none fails on the database, as any ALTER does.
 */
interface AlterStatements
{
    /** The PDO driver's name these statements are written for (mysql, sqlite). */
    public function driver(): string;

    /**
     * The statements that bring the database read to the description, in the order they run; none when the
     * database already holds the description's tables.
     *
     * @param array<string, array{columns: array<string, array{type: string, nullable: bool, default: ?string, autoincrement: bool}>, primaryKey: list<string>, indexes: array<string, array{columns: list<string>, unique: bool, flags: list<string>}>, foreignKeys: array<string, array{columns: list<string>, table: string, referencedColumns: list<string>, onDelete: ?string, onUpdate: ?string}>}> $tables the database's tables, as MySqlSchema::read() / SqliteSchema::read() give them
     *
     * @return list<string>
     */
    public function alter(Description $description, array $tables): array;
}
