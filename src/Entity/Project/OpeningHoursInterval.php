<?php

namespace Greendot\EshopBundle\Entity\Project;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Gedmo\Translatable\Translatable;

/**
 * One time range of a version or of an exception (exactly one of them is set). A row without times holds the note for the
 * whole day.
 */
#[ORM\Entity]
class OpeningHoursInterval implements Translatable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'intervals')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?OpeningHoursVersion $version = null;

    #[ORM\ManyToOne(inversedBy: 'intervals')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?OpeningHoursException $exception = null;

    /** 1 (Monday) to 7 (Sunday); null for an exception, whose hours are the same every day. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $weekday = null;

    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endsAt = null;

    /** Shown as closed, e.g. a lunch break with a note. */
    #[ORM\Column(options: ['default' => false])]
    private bool $isClosed = false;

    #[Gedmo\Translatable]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $note = null;

    #[Gedmo\Locale]
    private ?string $locale = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getVersion(): ?OpeningHoursVersion
    {
        return $this->version;
    }

    public function setVersion(?OpeningHoursVersion $version): self
    {
        $this->version = $version;

        return $this;
    }

    public function getException(): ?OpeningHoursException
    {
        return $this->exception;
    }

    public function setException(?OpeningHoursException $exception): self
    {
        $this->exception = $exception;

        return $this;
    }

    public function getWeekday(): ?int
    {
        return $this->weekday;
    }

    public function setWeekday(?int $weekday): self
    {
        $this->weekday = $weekday;

        return $this;
    }

    public function getStartsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function setStartsAt(?\DateTimeImmutable $startsAt): self
    {
        $this->startsAt = $startsAt;

        return $this;
    }

    public function getEndsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function setEndsAt(?\DateTimeImmutable $endsAt): self
    {
        $this->endsAt = $endsAt;

        return $this;
    }

    public function isClosed(): bool
    {
        return $this->isClosed;
    }

    public function setIsClosed(bool $isClosed): self
    {
        $this->isClosed = $isClosed;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): self
    {
        $this->note = $note;

        return $this;
    }
}
