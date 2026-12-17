<?php

namespace Greendot\EshopBundle\Entity\Project;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Patch;
use Doctrine\ORM\Mapping as ORM;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use Gedmo\Translatable\Translatable;
use ApiPlatform\Metadata\ApiResource;
use Gedmo\Mapping\Annotation as Gedmo;
use ApiPlatform\Metadata\GetCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\ArrayCollection;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use Greendot\EshopBundle\Parcel\TransportationAPI;
use Greendot\EshopBundle\Enum\TransportationAction;
use Symfony\Component\Serializer\Annotation\Groups;
use Greendot\EshopBundle\Money\Money;
use Greendot\EshopBundle\Repository\Project\TransportationRepository;
use Greendot\EshopBundle\StateProvider\CheapTransportationStateProvider;

#[ORM\Entity(repositoryClass: TransportationRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(),
        new GetCollection(
            uriTemplate: '/transportations/cheap',
            provider: CheapTransportationStateProvider::class,
        ),
        new Get(),
        new Post(security: "is_granted('ROLE_ADMIN')"),
        new Put(security: "is_granted('ROLE_ADMIN')"),
        new Delete(security: "is_granted('ROLE_ADMIN')"),
        new Patch(security: "is_granted('ROLE_ADMIN')"),
    ],
    normalizationContext: ['groups' => ['transportation:read']],
    denormalizationContext: ['groups' => ['transportation:write']],
)]
#[ApiFilter(SearchFilter::class, properties: ['groups.id' => 'exact'])]
class Transportation implements Translatable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write', 'branch:read'])]
    private $id;

    #[ORM\Column(type: 'string', length: 255)]
    #[Gedmo\Translatable]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write', 'branch:read'])]
    private $name;

    #[ORM\OneToMany(targetEntity: Purchase::class, mappedBy: 'Transportation')]
    private $purchases;

    #[ORM\Column(type: 'text')]
    #[Gedmo\Translatable]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $description;

    #[ORM\Column(type: 'text')]
    #[Gedmo\Translatable]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $description_mail;

    #[ORM\Column(type: 'integer')]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $description_duration;

    #[ORM\Column(type: 'text')]
    #[Gedmo\Translatable]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $html;

    #[ORM\Column(type: 'string', length: 255)]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $icon;

    #[ORM\Column(type: 'integer')]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $duration;

    #[ORM\Column(type: 'integer')]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $squence;

    #[ORM\Column(type: 'string', length: 255)]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $country;

    #[ORM\Column(type: 'string', length: 255)]
    #[Groups(['transportation_group:read', 'transportation_group:write', 'transportation:read', 'transportation:write', 'purchase:read', 'purchase:write'])]
    private $state_url;

    #[ORM\ManyToMany(targetEntity: PaymentType::class, inversedBy: 'transportations')]
    #[Groups(['transportation:read', 'purchase:read'])]
    private Collection $paymentTypes;

    /**
     * Ids of the payment types above, set by TransportationGroupPrices. A checkout needs them to tell whether the
     * chosen payment type fits another carrier; the entities themselves would each price the cart when loaded.
     *
     * @var list<int>|null
     */
    #[Groups(['transportation_group:read'])]
    private ?array $paymentTypeIds = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['transportation:read', 'branch:read'])]
    private ?bool $isEnabled = null;

    #[Gedmo\Locale]
    private $locale;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $token = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $secretKey = null;

    #[ApiProperty]
    #[Groups(['transportation:read', 'transportation_group:read', 'purchase:read'])]
    private array $calculatedPrices = [];
    #[Groups(['transportation:read', 'transportation_group:read'])]
    private ?float $freeFromPrice;

    /* Calculated in TransportationEventListener */
    #[Groups(['transportation:read'])]
    private $amountUntilFree;

    #[Groups(['transportation:read', 'transportation_group:read', 'payment:read', 'branch:read'])]
    private ?float $price = null;

    #[Groups(['transportation:read', 'transportation_group:read', 'payment:read', 'branch:read'])]
    private ?float $priceForCart = null;

    #[Groups(['transportation:read', 'transportation_group:read', 'payment:read', 'branch:read'])]
    private ?Money $priceMoney = null;

    #[Groups(['transportation:read', 'transportation_group:read', 'payment:read', 'branch:read'])]
    private ?Money $priceForCartMoney = null;

    /**
     * @var Collection<int, HandlingPrice>
     */
    #[ORM\OneToMany(targetEntity: HandlingPrice::class, mappedBy: 'transportation')]
    #[Groups(['transportation:read', 'transportation_group:read'])]
    private Collection $handlingPrices;

    #[ORM\Column(type: 'string', length: 255, enumType: TransportationAction::class)]
    #[Groups(['transportation:read', 'purchase:read', 'transportation_group:read'])]
    private ?TransportationAction $transportationAction = null;

    /**
     * @var Collection<int, TransportationGroup>
     */
    #[ORM\ManyToMany(targetEntity: TransportationGroup::class, inversedBy: 'transportations')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['transportation:read', 'purchase:read'])]
    private Collection $groups;

    /**
     * @var Collection<int, Branch>
     */
    #[ORM\OneToMany(targetEntity: Branch::class, mappedBy: 'transportation', orphanRemoval: true)]
//    #[Groups(['transportation:read', 'purchase:read', 'transportation_group:read'])]
    private Collection $branches;

    #[ORM\Column(type: 'string', length: 255, nullable: true, enumType: TransportationAPI::class)]
    #[Groups(['transportation:read', 'purchase:read'])]
    private ?TransportationAPI $transportationAPI;

    #[ORM\Column(nullable: true)]
    private ?array $exportNames = null;

    public function __construct()
    {
        $this->purchases      = new ArrayCollection();
        $this->paymentTypes   = new ArrayCollection();
        $this->handlingPrices = new ArrayCollection();
        $this->branches = new ArrayCollection();
        $this->groups = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @return Collection|Purchase[]
     */
    public function getPurchases(): Collection
    {
        return $this->purchases;
    }

    public function addPurchase(Purchase $purchase): self
    {
        if (!$this->purchases->contains($purchase)) {
            $this->purchases[] = $purchase;
            $purchase->setTransportation($this);
        }

        return $this;
    }

    public function removePurchase(Purchase $purchase): self
    {
        if ($this->purchases->removeElement($purchase)) {
            // set the owning side to null (unless already changed)
            if ($purchase->getTransportation() === $this) {
                $purchase->setTransportation(null);
            }
        }

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getDescriptionMail(): ?string
    {
        return $this->description_mail;
    }

    public function setDescriptionMail(string $description_mail): self
    {
        $this->description_mail = $description_mail;

        return $this;
    }

    public function getDescriptionDuration(): ?int
    {
        return $this->description_duration;
    }

    public function setDescriptionDuration(int $description_duration): self
    {
        $this->description_duration = $description_duration;

        return $this;
    }

    public function getHtml(): ?string
    {
        return $this->html;
    }

    public function setHtml(string $html): self
    {
        $this->html = $html;

        return $this;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function setIcon(string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function getDuration(): ?int
    {
        return $this->duration;
    }

    public function setDuration(int $duration): self
    {
        $this->duration = $duration;

        return $this;
    }

    public function getSquence(): ?int
    {
        return $this->squence;
    }

    public function setSquence(int $squence): self
    {
        $this->squence = $squence;

        return $this;
    }

    public function getCountry(): ?string
    {
        return $this->country;
    }

    public function setCountry(string $country): self
    {
        $this->country = $country;

        return $this;
    }

    public function getStateUrl(): ?string
    {
        return $this->state_url;
    }

    public function setStateUrl(string $state_url): self
    {
        $this->state_url = $state_url;

        return $this;
    }

    /**
     * @return Collection<int, PaymentType>
     */
    public function getPaymentTypes(): Collection
    {
        return $this->paymentTypes;
    }

    public function addPaymentType(PaymentType $payment): self
    {
        if (!$this->paymentTypes->contains($payment)) {
            $this->paymentTypes->add($payment);
        }

        return $this;
    }

    public function removePaymentType(PaymentType $paymentType): self
    {
        $this->paymentTypes->removeElement($paymentType);

        return $this;
    }

    /**
     * @return list<int>|null null when not loaded
     */
    public function getPaymentTypeIds(): ?array
    {
        return $this->paymentTypeIds;
    }

    /**
     * @param list<int> $paymentTypeIds
     */
    public function setPaymentTypeIds(array $paymentTypeIds): self
    {
        $this->paymentTypeIds = $paymentTypeIds;

        return $this;
    }

    public function isEnabled(): ?bool
    {
        return $this->isEnabled;
    }

    public function getIsEnabled(): ?bool
    {
        return $this->isEnabled;
    }

    public function setIsEnabled(?bool $isEnabled): self
    {
        $this->isEnabled = $isEnabled;

        return $this;
    }

    public function setTranslatableLocale($locale)
    {
        $this->locale = $locale;
    }

    public function getTransportationAction(): ?TransportationAction
    {
        return $this->transportationAction;
    }

    public function setTransportationAction(?TransportationAction $transportationAction): self
    {
        $this->transportationAction = $transportationAction;
        return $this;
    }

    public function getTransportationAPI(): ?TransportationAPI
    {
        return $this->transportationAPI;
    }

    public function setTransportationAPI(?TransportationAPI $transportationAPI): self
    {
        $this->transportationAPI = $transportationAPI;
        return $this;
    }

    /**
     * @return Collection<int, TransportationGroup>
     */
    public function getGroups(): Collection
    {
        return $this->groups;
    }

    public function addGroup(TransportationGroup $group): static
    {
        if (!$this->groups->contains($group)) {
            $this->groups->add($group);
            $group->addTransportation($this);
        }

        return $this;
    }

    public function removeGroup(TransportationGroup $group): static
    {
        if ($this->groups->removeElement($group)) {
            $group->removeTransportation($this);
        }

        return $this;
    }

    /**
     * @return Collection<int, HandlingPrice>
     */
    public function getHandlingPrices(): Collection
    {
        return $this->handlingPrices;
    }

    public function addHandlingPrice(HandlingPrice $handlingPrice): static
    {
        if (!$this->handlingPrices->contains($handlingPrice)) {
            $this->handlingPrices->add($handlingPrice);
            $handlingPrice->setTransportation($this);
        }

        return $this;
    }

    public function removeHandlingPrice(HandlingPrice $handlingPrice): static
    {
        if ($this->handlingPrices->removeElement($handlingPrice)) {
            // set the owning side to null (unless already changed)
            if ($handlingPrice->getTransportation() === $this) {
                $handlingPrice->setTransportation(null);
            }
        }

        return $this;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function setToken(?string $token): void
    {
        $this->token = $token;
    }

    public function getSecretKey(): ?string
    {
        return $this->secretKey;
    }

    public function setSecretKey(?string $secretKey): void
    {
        $this->secretKey = $secretKey;
    }

    /**
     * @return Collection<int, Branch>
     */
    public function getBranches(): Collection
    {
        return $this->branches;
    }

    public function addBranch(Branch $branch): static
    {
        if (!$this->branches->contains($branch)) {
            $this->branches->add($branch);
            $branch->setTransportation($this);
        }

        return $this;
    }

    public function removeBranch(Branch $branch): static
    {
        if ($this->branches->removeElement($branch)) {
            // set the owning side to null (unless already changed)
            if ($branch->getTransportation() === $this) {
                $branch->setTransportation(null);
            }
        }

        return $this;
    }

    public function getPrice(): ?float
    {
        return $this->price;
    }

    public function setPrice(?float $price): static
    {
        $this->price = $price;

        return $this;
    }

    public function getPriceForCart(): ?float
    {
        return $this->priceForCart;
    }

    public function setPriceForCart(?float $priceForCart): static
    {
        $this->priceForCart = $priceForCart;
        return $this;
    }

    public function getPriceMoney(): ?Money
    {
        return $this->priceMoney;
    }

    public function setPriceMoney(?Money $priceMoney): static
    {
        $this->priceMoney = $priceMoney;

        return $this;
    }

    public function getPriceForCartMoney(): ?Money
    {
        return $this->priceForCartMoney;
    }

    public function setPriceForCartMoney(?Money $priceForCartMoney): static
    {
        $this->priceForCartMoney = $priceForCartMoney;

        return $this;
    }

    /**
     * @return float
     */
    public function getFreeFromPrice(): ?float
    {
        return $this->freeFromPrice;
    }

    public function setFreeFromPrice(?float $free_from_price): static
    {
        $this->freeFromPrice = $free_from_price;

        return $this;
    }

    public function getAmountUntilFree(): ?float
    {
        return $this->amountUntilFree;
    }
    public function setAmountUntilFree(?float $amountUntilFree): static
    {
        $this->amountUntilFree = $amountUntilFree;

        return $this;
    }

    public function getExportNames(): ?array
    {
        return $this->exportNames;
    }

    public function setExportNames(?array $exportNames): static
    {
        $this->exportNames = $exportNames;

        return $this;
    }

    public function getCalculatedPrices(): array
    {
        return $this->calculatedPrices;
    }
    public function setCalculatedPrices(array $calculatedPrices): self
    {
        $this->calculatedPrices = $calculatedPrices;
        return $this;
    }
}
