<?php

namespace Greendot\EshopBundle\Entity\Project;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Gedmo\Translatable\Translatable;
use Greendot\EshopBundle\OpeningHours\RepeatType;
use Greendot\EshopBundle\Repository\Project\OpeningHoursExceptionRepository;

/**
 * Different hours or a closure on some days, shared by one or more categories. Without an open interval it is closed all day.
 */
#[ORM\Entity(repositoryClass: OpeningHoursExceptionRepository::class)]
class OpeningHoursException implements Translatable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Public, shown as the note of the day. */
    #[Gedmo\Translatable]
    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 32, enumType: RepeatType::class)]
    private RepeatType $repeatType = RepeatType::Once;

    /** The date itself for RepeatType::Once, otherwise no occurrence starts before it. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startDate;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $lengthDays = 1;

    /** 1, 3, 6 or 12, for RepeatType::FixedDate and WeekdayInMonth. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $everyMonths = null;

    /** 1 to 4, or -1 for the last one, for RepeatType::WeekdayInMonth. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $weekOrdinal = null;

    /** 1 (Monday) to 7 (Sunday), for RepeatType::WeekdayInMonth. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $weekday = null;

    /** Days from Easter Sunday, for RepeatType::Easter. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $easterOffset = null;

    /** @var Collection<int, OpeningHoursInterval> */
    #[ORM\OneToMany(mappedBy: 'exception', targetEntity: OpeningHoursInterval::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $intervals;

    /** @var Collection<int, Category> */
    #[ORM\ManyToMany(targetEntity: Category::class)]
    #[ORM\JoinTable(name: 'opening_hours_exception_category')]
    #[ORM\JoinColumn(name: 'exception_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'category_id', onDelete: 'CASCADE')]
    private Collection $categories;

    #[Gedmo\Locale]
    private ?string $locale = null;

    public function __construct()
    {
        $this->intervals = new ArrayCollection();
        $this->categories = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getRepeatType(): RepeatType
    {
        return $this->repeatType;
    }

    public function setRepeatType(RepeatType $repeatType): self
    {
        $this->repeatType = $repeatType;

        return $this;
    }

    public function getStartDate(): \DateTimeImmutable
    {
        return $this->startDate;
    }

    public function setStartDate(\DateTimeImmutable $startDate): self
    {
        $this->startDate = $startDate;

        return $this;
    }

    public function getLengthDays(): int
    {
        return $this->lengthDays;
    }

    public function setLengthDays(int $lengthDays): self
    {
        $this->lengthDays = $lengthDays;

        return $this;
    }

    public function getEveryMonths(): ?int
    {
        return $this->everyMonths;
    }

    public function setEveryMonths(?int $everyMonths): self
    {
        $this->everyMonths = $everyMonths;

        return $this;
    }

    public function getWeekOrdinal(): ?int
    {
        return $this->weekOrdinal;
    }

    public function setWeekOrdinal(?int $weekOrdinal): self
    {
        $this->weekOrdinal = $weekOrdinal;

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

    public function getEasterOffset(): ?int
    {
        return $this->easterOffset;
    }

    public function setEasterOffset(?int $easterOffset): self
    {
        $this->easterOffset = $easterOffset;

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
            $interval->setException($this);
        }

        return $this;
    }

    public function removeInterval(OpeningHoursInterval $interval): self
    {
        $this->intervals->removeElement($interval);

        return $this;
    }

    /** @return Collection<int, Category> */
    public function getCategories(): Collection
    {
        return $this->categories;
    }

    public function addCategory(Category $category): self
    {
        if (!$this->categories->contains($category)) {
            $this->categories->add($category);
        }

        return $this;
    }

    public function removeCategory(Category $category): self
    {
        $this->categories->removeElement($category);

        return $this;
    }
}
