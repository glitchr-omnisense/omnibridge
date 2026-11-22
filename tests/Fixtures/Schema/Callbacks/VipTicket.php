<?php

namespace Omnibridge\Tests\Fixtures\Schema\Callbacks;

use Doctrine\ORM\Mapping as ORM;

/** A subclass not marked #[HasLifecycleCallbacks]: its parents' callbacks only, its own method's attribute ignored. */
#[ORM\Entity]
class VipTicket extends Ticket
{
    #[ORM\PreRemove]
    public function ignored(): void
    {
    }
}
