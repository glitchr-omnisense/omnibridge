<?php

namespace Omnibridge\Tests\Schema;

use Omnibridge\Schema\Builder;
use Omnibridge\Schema\Description;
use Omnibridge\Tests\Fixtures\Schema\Callbacks\Stamped;
use Omnibridge\Tests\Fixtures\Schema\Callbacks\Ticket;
use Omnibridge\Tests\Fixtures\Schema\Callbacks\VipTicket;
use PHPUnit\Framework\TestCase;

/**
 * The lifecycle callbacks a description carries (Entity::$callbacks, 2.1.0), read as Doctrine's attribute driver and
 * metadata factory read them: only on a class marked #[HasLifecycleCallbacks], one callback per event and method in
 * the order the attributes are first written, the parents' first and inherited by a subclass that is not marked.
 */
final class CallbacksTest extends TestCase
{
    private static function describe(): Description
    {
        require_once __DIR__.'/../Fixtures/Schema/Callbacks/Stamped.php';
        require_once __DIR__.'/../Fixtures/Schema/Callbacks/Ticket.php';
        require_once __DIR__.'/../Fixtures/Schema/Callbacks/VipTicket.php';

        return (new Builder())->build([Stamped::class, Ticket::class, VipTicket::class]);
    }

    public function testTheCallbacksByEventTheParentsFirst(): void
    {
        $description = self::describe();

        self::assertSame(['prePersist' => ['stamp', 'touch'], 'preUpdate' => ['touch'], 'postLoad' => ['loaded']], $description->entity(Ticket::class)->callbacks);
        self::assertSame(['prePersist' => ['stamp']], $description->entity(Stamped::class)->callbacks, 'a mapped superclass carries its own');
        self::assertSame($description->entity(Ticket::class)->callbacks, $description->entity(VipTicket::class)->callbacks, 'inherited, the unmarked class\'s own attribute ignored');
    }

    public function testTheCallbacksReadBackFromThePlainForm(): void
    {
        $description = self::describe();
        $read = Description::fromJson($description->toJson());

        self::assertSame($description->toArray(), $read->toArray());
        self::assertSame(['touch'], $read->entity(Ticket::class)->callbacks['preUpdate']);
        self::assertArrayHasKey('callbacks', $description->entity(Ticket::class)->toArray(), 'exported in the JSON form');
        $entities = (new Builder())->build([])->toArray()['entities'] ?? [];
        self::assertIsArray($entities);
        self::assertArrayNotHasKey('callbacks', $entities, 'nothing for no entity');
    }
}
