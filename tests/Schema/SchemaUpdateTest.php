<?php

namespace Omnibridge\Tests\Schema;

use Omnibridge\Schema\Builder;
use Omnibridge\Schema\CamelCaseNaming;
use Omnibridge\Schema\Column;
use Omnibridge\Schema\Database\AlterStatements;
use Omnibridge\Schema\Database\ColumnTypes;
use Omnibridge\Schema\Database\MySqlSchema;
use Omnibridge\Schema\Database\MySqlStatements;
use Omnibridge\Schema\Database\SchemaCreator;
use Omnibridge\Schema\Database\SqliteSchema;
use Omnibridge\Schema\Database\SqliteStatements;
use Omnibridge\Schema\Description;
use Omnibridge\Schema\ForeignKey;
use Omnibridge\Schema\Index;
use Omnibridge\Schema\Table;
use Omnibridge\Tests\Fixtures\Schema\LocaleRule;
use PHPUnit\Framework\TestCase;

/**
 * An existing database brought to a description (omnibridge:schema:update's work, AlterStatements): nothing for a
 * database that holds the description already, the statements of each change on MySQL as written, and round trips -
 * a database one column, index, foreign key or table behind or ahead of the description, altered, then read back
 * with no difference - on SQLite (and on MySQL where OMNIBRIDGE_TEST_MYSQL_DSN names one), the rows kept and the
 * tables the description does not hold left alone.
 */
final class SchemaUpdateTest extends TestCase
{
    private static function fixtures(): Description
    {
        /** @var list<class-string> $classes */
        $classes = require __DIR__.'/../Fixtures/Schema/load.php';

        return (new Builder(naming: new CamelCaseNaming(['Omnibridge\\Tests\\Fixtures\\Schema\\']), rules: [new LocaleRule()]))->build($classes);
    }

    private static function types(): ColumnTypes
    {
        return new ColumnTypes(['page_token' => 'text'], ['page_state' => ['draft', 'published']]);
    }

    /** The first version: an author and its pages. */
    private static function before(): Description
    {
        return new Description([], [
            'author' => new Table('author', [
                'id' => new Column('id', 'integer', autoincrement: true),
                'name' => new Column('name', 'string', length: 80),
            ], ['id']),
            'page' => new Table('page', [
                'id' => new Column('id', 'integer', autoincrement: true),
                'title' => new Column('title', 'string', length: 120),
                'state' => new Column('state', 'page_state', default: 'draft'),
                'legacy' => new Column('legacy', 'string', length: 20, nullable: true),
                'author_id' => new Column('author_id', 'integer', nullable: true),
            ], ['id'], [
                'IDX_AUTHOR' => new Index('IDX_AUTHOR', ['author_id']),
                'IDX_LEGACY' => new Index('IDX_LEGACY', ['legacy']),
            ], [
                'FK_AUTHOR' => new ForeignKey('FK_AUTHOR', ['author_id'], 'author', ['id'], 'SET NULL'),
            ]),
        ]);
    }

    /** Columns added at the end only (nullable, with a default), an index added: what SQLite's ADD COLUMN can do. */
    private static function added(): Description
    {
        $page = self::before()->tables['page'];

        return new Description([], [
            'author' => self::before()->tables['author'],
            'page' => new Table('page', $page->columns + [
                'summary' => new Column('summary', 'string', length: 255, nullable: true),
                'visible' => new Column('visible', 'boolean', default: true),
            ], ['id'], $page->indexes + [
                'IDX_STATE' => new Index('IDX_STATE', ['state', 'visible']),
            ], $page->foreignKeys),
        ]);
    }

    /**
     * The second version: a column longer and required, a column dropped, a column added between two, an index
     * dropped and a unique one added, the foreign key's action changed, a new table referencing the page.
     */
    private static function after(): Description
    {
        return new Description([], [
            'author' => new Table('author', [
                'id' => new Column('id', 'integer', autoincrement: true),
                'name' => new Column('name', 'string', length: 160),
                'email' => new Column('email', 'string', length: 180, nullable: true),
            ], ['id'], [
                'UNIQ_EMAIL' => new Index('UNIQ_EMAIL', ['email'], true),
            ]),
            'page' => new Table('page', [
                'id' => new Column('id', 'integer', autoincrement: true),
                'title' => new Column('title', 'string', length: 200),
                'slug' => new Column('slug', 'string', length: 120, default: ''),
                'state' => new Column('state', 'page_state', default: 'draft'),
                'author_id' => new Column('author_id', 'integer', nullable: true),
            ], ['id'], [
                'IDX_AUTHOR' => new Index('IDX_AUTHOR', ['author_id']),
            ], [
                'FK_AUTHOR' => new ForeignKey('FK_AUTHOR', ['author_id'], 'author', ['id'], 'CASCADE'),
            ]),
            'revision' => new Table('revision', [
                'id' => new Column('id', 'integer', autoincrement: true),
                'page_id' => new Column('page_id', 'integer'),
            ], ['id'], [
                'IDX_PAGE' => new Index('IDX_PAGE', ['page_id']),
            ], [
                'FK_PAGE' => new ForeignKey('FK_PAGE', ['page_id'], 'page', ['id'], 'CASCADE'),
            ]),
        ]);
    }

    private static function sqlite(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }

    private static function query(\PDO $pdo, string $sql): \PDOStatement
    {
        $statement = $pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement, $sql);

        return $statement;
    }

    /** @return list<string> a query's first column */
    private static function column(\PDO $pdo, string $sql): array
    {
        $values = [];
        foreach (self::query($pdo, $sql)->fetchAll(\PDO::FETCH_COLUMN) as $value) {
            self::assertIsString($value);
            $values[] = $value;
        }

        return $values;
    }

    private static function seed(\PDO $pdo): void
    {
        $pdo->exec("INSERT INTO author (id, name) VALUES (1, 'Ada')");
        $pdo->exec("INSERT INTO page (id, title, state, legacy, author_id) VALUES (1, 'Hello', 'published', 'x', 1), (2, 'World', 'draft', NULL, NULL)");
    }

    public function testBothWritersAlter(): void
    {
        self::assertInstanceOf(AlterStatements::class, new MySqlStatements());
        self::assertInstanceOf(AlterStatements::class, new SqliteStatements());
        self::assertInstanceOf(AlterStatements::class, SchemaCreator::writer('sqlite'));
    }

    public function testADatabaseThatHoldsTheDescriptionNeedsNothing(): void
    {
        $pdo = self::sqlite();
        $creator = new SchemaCreator($pdo);
        $creator->create(self::fixtures());

        self::assertSame([], $creator->alterations(self::fixtures()));
        self::assertSame([], $creator->update(self::fixtures()));

        $mysql = MySqlSchema::of([], self::types()->mysql());
        $tables = array_map($mysql->expected(...), self::before()->tables);
        self::assertSame([], (new MySqlStatements(self::types()))->alter(self::before(), $tables), 'MySQL: the tables as read are the description\'s');
    }

    public function testTheMySqlStatementsOfEachChange(): void
    {
        $mysql = MySqlSchema::of([], self::types()->mysql());
        $tables = array_map($mysql->expected(...), self::before()->tables);
        $tables['doctrine_migration_versions'] = ['columns' => ['version' => ['type' => 'varchar(191)', 'nullable' => false, 'default' => null, 'autoincrement' => false]], 'primaryKey' => ['version'], 'indexes' => [], 'foreignKeys' => []];

        self::assertSame([
            // The foreign key whose action changes, the index the description no longer holds.
            'ALTER TABLE `page` DROP FOREIGN KEY `FK_AUTHOR`',
            'ALTER TABLE `page` DROP INDEX `IDX_LEGACY`',
            'CREATE TABLE `revision` (`id` int AUTO_INCREMENT NOT NULL, `page_id` int NOT NULL, INDEX `IDX_PAGE` (`page_id`), PRIMARY KEY (`id`)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE `author` MODIFY `name` varchar(160) NOT NULL',
            'ALTER TABLE `author` ADD `email` varchar(180) DEFAULT NULL AFTER `name`',
            'ALTER TABLE `page` MODIFY `title` varchar(200) NOT NULL',
            'ALTER TABLE `page` ADD `slug` varchar(120) DEFAULT \'\' NOT NULL AFTER `title`',
            'ALTER TABLE `page` DROP `legacy`',
            'ALTER TABLE `author` ADD UNIQUE INDEX `UNIQ_EMAIL` (`email`)',
            'ALTER TABLE `page` ADD CONSTRAINT `FK_AUTHOR` FOREIGN KEY (`author_id`) REFERENCES `author` (`id`) ON DELETE CASCADE',
            'ALTER TABLE `revision` ADD CONSTRAINT `FK_PAGE` FOREIGN KEY (`page_id`) REFERENCES `page` (`id`) ON DELETE CASCADE',
        ], (new MySqlStatements(self::types()))->alter(self::after(), $tables), 'the table the description does not hold left alone');
    }

    public function testAMySqlKeyOnAChangedColumnIsDroppedAndAddedAgain(): void
    {
        $before = self::before();
        $mysql = MySqlSchema::of([], self::types()->mysql());
        $tables = array_map($mysql->expected(...), $before->tables);
        $author = $before->tables['author'];
        $wider = new Description([], [
            'author' => new Table('author', ['id' => new Column('id', 'bigint', autoincrement: true)] + $author->columns, ['id']),
            'page' => new Table('page', ['author_id' => new Column('author_id', 'bigint', nullable: true)] + $before->tables['page']->columns, ['id'], $before->tables['page']->indexes, $before->tables['page']->foreignKeys),
        ]);

        self::assertSame([
            'ALTER TABLE `page` DROP FOREIGN KEY `FK_AUTHOR`',
            'ALTER TABLE `author` MODIFY `id` bigint AUTO_INCREMENT NOT NULL',
            'ALTER TABLE `page` MODIFY `author_id` bigint DEFAULT NULL',
            'ALTER TABLE `page` ADD CONSTRAINT `FK_AUTHOR` FOREIGN KEY (`author_id`) REFERENCES `author` (`id`) ON DELETE SET NULL',
        ], (new MySqlStatements(self::types()))->alter($wider, $tables));
    }

    public function testSqliteAddsTheColumnsAndIndexesItCanWithoutRebuilding(): void
    {
        $pdo = self::sqlite();
        $creator = new SchemaCreator($pdo, self::types());
        $creator->create(self::before());
        self::seed($pdo);

        self::assertSame([
            'ALTER TABLE "page" ADD COLUMN "summary" VARCHAR(255) DEFAULT NULL',
            'ALTER TABLE "page" ADD COLUMN "visible" BOOLEAN DEFAULT 1 NOT NULL',
            'CREATE INDEX "IDX_STATE" ON "page" ("state", "visible")',
        ], $creator->update(self::added()));

        self::assertSame([], SqliteSchema::read($pdo, [], self::types())->differences(self::added()));
        self::assertSame([['id' => 1, 'title' => 'Hello', 'visible' => 1], ['id' => 2, 'title' => 'World', 'visible' => 1]], self::query($pdo, 'SELECT id, title, visible FROM page ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testSqliteRebuildsATableItCannotAlterAndKeepsItsRows(): void
    {
        $pdo = self::sqlite();
        $pdo->exec('CREATE TABLE cache_items (item_id VARCHAR(255) NOT NULL PRIMARY KEY)');
        $creator = new SchemaCreator($pdo, self::types());
        $creator->create(self::before());
        self::seed($pdo);

        $statements = $creator->alterations(self::after());
        self::assertSame('PRAGMA foreign_keys = OFF', $statements[0]);
        self::assertSame('PRAGMA foreign_keys = ON', end($statements));
        self::assertContains('ALTER TABLE "__omnibridge_new_page" RENAME TO "page"', $statements);
        self::assertContains('INSERT INTO "__omnibridge_new_page" ("id", "title", "state", "author_id") SELECT "id", "title", "state", "author_id" FROM "page"', $statements);

        self::assertSame($statements, $creator->update(self::after()));
        self::assertSame([], SqliteSchema::read($pdo, ['cache_items'], self::types())->differences(self::after()), 'read back as the description');
        self::assertSame([], $creator->alterations(self::after(), ['cache_items']), 'a second update has nothing to do');
        self::assertSame('1', (string) self::query($pdo, 'PRAGMA foreign_keys')->fetchColumn(), 'the connection\'s foreign keys as they were');
        self::assertSame(['cache_items'], self::column($pdo, "SELECT name FROM sqlite_master WHERE name = 'cache_items'"), 'a table the description does not hold is kept');
        self::assertSame([['id' => 1, 'title' => 'Hello', 'slug' => '', 'author_id' => 1], ['id' => 2, 'title' => 'World', 'slug' => '', 'author_id' => null]], self::query($pdo, 'SELECT id, title, slug, author_id FROM page ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
        self::assertSame([['name' => 'Ada', 'email' => null]], self::query($pdo, 'SELECT name, email FROM author')->fetchAll(\PDO::FETCH_ASSOC));

        // The rebuilt keys hold: a page's revision goes with it.
        $pdo->exec('INSERT INTO revision (id, page_id) VALUES (1, 1)');
        $pdo->exec('DELETE FROM page WHERE id = 1');
        self::assertSame(0, (int) self::query($pdo, 'SELECT COUNT(*) FROM revision')->fetchColumn());

        // And back: the first version again, the rows of the columns both hold kept.
        $creator->update(self::before());
        self::assertSame([], SqliteSchema::read($pdo, ['cache_items', 'revision'], self::types())->differences(self::before()));
        self::assertSame([['id' => 2, 'title' => 'World']], self::query($pdo, 'SELECT id, title FROM page')->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testTheFixturesComeFromAnEmptyDatabaseByUpdateAlone(): void
    {
        $pdo = self::sqlite();
        $creator = new SchemaCreator($pdo);
        $creator->update(self::fixtures());

        self::assertSame([], SqliteSchema::read($pdo)->differences(self::fixtures()));
    }

    public function testAMySqlRoundTrip(): void
    {
        $dsn = getenv('OMNIBRIDGE_TEST_MYSQL_DSN');
        if (!\is_string($dsn) || '' === $dsn) {
            self::markTestSkipped('OMNIBRIDGE_TEST_MYSQL_DSN names no MySQL database (mysql:host=...;dbname=..., user and password in OMNIBRIDGE_TEST_MYSQL_USER, OMNIBRIDGE_TEST_MYSQL_PASSWORD).');
        }
        $pdo = new \PDO($dsn, (string) getenv('OMNIBRIDGE_TEST_MYSQL_USER'), (string) getenv('OMNIBRIDGE_TEST_MYSQL_PASSWORD'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::column($pdo, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()") as $table) {
            $pdo->exec('DROP TABLE `'.$table.'`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $pdo->exec('CREATE TABLE doctrine_migration_versions (version VARCHAR(191) NOT NULL PRIMARY KEY)');

        $types = self::types();
        $creator = new SchemaCreator($pdo, $types);
        $creator->create(self::before());
        self::seed($pdo);
        // The tables of the database the description does not hold (kept by every update) left out of the comparison.
        $read = static function (Description $description) use ($pdo, $types): MySqlSchema {
            $tables = self::column($pdo, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');

            return MySqlSchema::read($pdo, null, array_values(array_diff($tables, array_keys($description->tables))), $types->mysql());
        };

        // (Not the fixtures: their article.author_id is NOT NULL under an ON DELETE SET NULL key, which MySQL refuses.)
        foreach ([self::added(), self::after(), self::before()] as $version => $description) {
            $creator->update($description, ['doctrine_migration_versions']);
            self::assertSame([], $read($description)->differences($description), 'version '.$version);
            self::assertSame([], $creator->alterations($description, ['doctrine_migration_versions']), 'version '.$version.': nothing left');
        }
        self::assertSame(1, (int) self::query($pdo, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'doctrine_migration_versions'")->fetchColumn());
    }
}
