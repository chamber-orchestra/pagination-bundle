<?php

declare(strict_types=1);

namespace Tests\Fixtures\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class CursorRecord
{
    /** @var Collection<int,self> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    public Collection $children;

    public function __construct(
        #[ORM\Id, ORM\Column]
        public int $id,
        #[ORM\Column]
        public \DateTimeImmutable $createdAt,
        #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
        public ?self $parent = null,
    ) {
        $this->children = new ArrayCollection();
    }
}
