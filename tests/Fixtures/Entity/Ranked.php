<?php

declare(strict_types=1);

namespace Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'ranked_slug', columns: ['slug'])]
class Ranked
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $slug = null;

    public function __construct(
        #[ORM\Column(type: 'integer')]
        private int $rank,
        #[ORM\Column(type: 'integer', unique: true)]
        private int $code,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRank(): int
    {
        return $this->rank;
    }

    public function getCode(): int
    {
        return $this->code;
    }
}
