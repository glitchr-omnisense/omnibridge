# Changelog

## [2.1.2] - 2026-12-11

### Fixed
- `Options\Processor` takes null for an `int` or `float` option whose default is null, and words the refusal
  `Expected "int" or "null"` / `"float" or "null"`, as Symfony 8.2.1's integer and float nodes do (a boolean already
  did): the same options validate alike under Symfony and Laravel.

## [2.1.1] - 2026-11-30

### Fixed
- The schema's alter statements typed through (`AlterStatements::alter()` takes the tables as `MySqlSchema::read()` and
  `SqliteSchema::read()` give them); `SchemaCreator` refuses a driver it cannot read with a `DomainException`, and a
  `RuntimeException` when `PRAGMA foreign_keys` cannot be read. No behaviour changed.

## 2.1.0

Additive (no signature changed, no method added to an existing interface):

- **Lifecycle callbacks in the description.** `Schema\Entity::$callbacks` (event => methods, exported in the JSON
  form): the public methods of a class marked `#[HasLifecycleCallbacks]` that carry `#[PrePersist]`, `#[PreUpdate]`...,
  read as Doctrine's attribute driver and metadata factory read them - one callback per event and method in the order
  the attributes are first written, the parents' (entities and mapped superclasses) first and inherited by a subclass
  that is not marked, refused on an embeddable. A persistence other than Doctrine calls them at Doctrine's moments
  (omnibridge/eloquent 2.2.0).
- **Schema evolution without an ORM.** A new interface `Schema\Database\AlterStatements` (`driver()`,
  `alter(Description, array $tables)`), beside `Statements`, implemented by `MySqlStatements` and `SqliteStatements`:
  the statements that bring a database read by `MySqlSchema::read()` / `SqliteSchema::read()` to a description - new
  tables created, missing columns added, changed columns modified, the columns, indexes and foreign keys a described
  table no longer holds dropped, changed indexes and foreign keys dropped and created again, the primary key changed;
  a table the description does not hold is never dropped. On SQLite a column is added in place where SQLite allows it,
  any other change rebuilds the table (`SqliteStatements::REBUILT` prefix, rows copied, foreign keys off around it).
  `SchemaCreator::alterations()` (what would run: `--dump-sql`) and `SchemaCreator::update()` (runs them: `--force`) are
  what the hosts' `omnibridge:schema:update` calls. `MySqlSchema::expected()`, `MySqlSchema::sameColumn()` and
  `SqliteSchema::expected()` are public, so that `differences()` and `alter()` compare one way; after `update()`,
  `differences()` answers none (round trip tested on SQLite and on MySQL 8.4).

## 2.0.1

The CI green again: the attribute reader of Symfony's `IsTrue` keeps a message that is no string and groups that
are no list out of `Choice` (the default message, no groups); the tests' fixtures and assertions typed for PHPStan,
and `AttributeConstraintsTest::testAConstraintObjectIsReadFromItsOptions` back in the test class, where it runs.

## 2.0.0

omnisense/omnibridge: the generic contracts omnibase's bridges implement and omnisense/omnibase re-exposes under
`Base\Contract\*` - the persistence (`UnitOfWork` with `clear()` and `isOpen()`, `Schedule`, `Backend`, the neutral
lifecycle events), the schema description (`Schema\Description`, its builder from the mapping attributes of
`Base\Mapping` or Doctrine's vocabulary, the SchemaCreator), and the host's services (urls, views, translations,
access, tokens...). No framework, no ORM.
