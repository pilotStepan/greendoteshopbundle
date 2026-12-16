<?php

namespace Greendot\EshopBundle\Entity\Project;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Gedmo\Translatable\Translatable;
use Greendot\EshopBundle\Repository\Project\OpeningHoursVersionRepository;

/**
 * Usual opening hours of a category, valid from a date until its next version starts.
 */
#[ORM\Entity(repositoryClass: OpeningHoursVersionRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_opening_hours_version', columns: ['category_id', 'valid_from'])]
class OpeningHoursVersion implements Translatable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Category $category;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $validFrom;

    /** Public note for the whole set of hours. */
    #[Gedmo\Translatable]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $note = null;

    /** @var Collection<int, OpeningHoursInterval> */
    #[ORM\OneToMany(mappedBy: 'version', targetEntity: OpeningHoursInterval::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $intervals;

    #[Gedmo\Locale]
    private ?string $locale = null;

    public function __construct()
    {
        $this->intervals = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCategory(): Category
    {
        return $this->category;
    }

    public function setCategory(Category $category): self
    {
        $this->category = $category;

        return $this;
    }

    public function getValidFrom(): \DateTimeImmutable
    {
        return $this->validFrom;
    }

    public function setValidFrom(\DateTimeImmutable $validFrom): self
    {
        $this->validFrom = $validFrom;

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

    /** @return Collection<int, OpeningHoursInterval> */
    public function getIntervals(): Collection
    {
        return $this->intervals;
    }

    public function addInterval(OpeningHoursInterval $interval): self
    {
        if (!$this->intervals->contains($interval)) {
            $this->intervals->add($interval);
            $interval->setVersion($this);
        }

        return $this;
    }

    public function removeInterval(OpeningHoursInterval $interval): self
    {
        $this->intervals->removeElement($interval);

        return $this;
    }
}
