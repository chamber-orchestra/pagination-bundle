<?php

declare(strict_types=1);

namespace Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'ranked_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'ranked_nick', columns: ['nick'])]
#[ORM\UniqueConstraint(name: 'ranked_label', columns: ['label'], options: ['where' => '(active = TRUE)'])]
class Ranked
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string')]
    private string $slug;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $nick = null;

    #[ORM\Column(type: 'string', nullable: true, unique: true)]
    private ?string $alias = null;

    #[ORM\Column(type: 'string')]
    private string $label;

    #[ORM\Column(type: 'boolean')]
    private bool $active = false;

    public function __construct(
        #[ORM\Column(type: 'integer')]
        private int $rank,
        #[ORM\Column(type: 'integer', unique: true)]
        private int $code,
    ) {
        // ORM emits the constraint unconditionally on SQLite, so keep values distinct
        $this->label = $this->slug = \uniqid();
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
