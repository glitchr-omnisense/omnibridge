<?php

namespace Omnibridge\Tests\Fixtures\Schema\Callbacks;

use Doctrine\ORM\Mapping as ORM;

/** A mapped superclass with a callback of its own: every entity below it inherits it, first. */
#[ORM\MappedSuperclass]
#[ORM\HasLifecycleCallbacks]
abstract class Stamped
{
    #[ORM\Column(nullable: true)]
    public ?string $stamped = null;

    #[ORM\PrePersist]
    public function stamp(): void
    {
        $this->stamped = 'stamped';
    }
}
