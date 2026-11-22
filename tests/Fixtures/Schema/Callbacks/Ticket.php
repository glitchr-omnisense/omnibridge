<?php

namespace Omnibridge\Tests\Fixtures\Schema\Callbacks;

use Doctrine\ORM\Mapping as ORM;

/** An entity whose callbacks answer two events, the mapped superclass's before them; a method of no event left out. */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\InheritanceType('SINGLE_TABLE')]
class Ticket extends Stamped
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(nullable: true)]
    public ?string $touched = null;

    #[ORM\PreUpdate]
    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->touched = 'touched';
    }

    #[ORM\PostLoad]
    public function loaded(): void
    {
    }

    public function plain(): void
    {
    }
}
