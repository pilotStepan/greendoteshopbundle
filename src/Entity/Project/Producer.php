<?php

namespace Greendot\EshopBundle\Entity\Project;


use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Gedmo\Mapping\Annotation as Gedmo;
use Gedmo\Translatable\Translatable;
use Greendot\EshopBundle\ApiResource\ProducerCategoryFilter;
use Greendot\EshopBundle\Repository\Project\ProducerRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Greendot\EshopBundle\Entity\Interface\PageableInterface;
use Symfony\Component\Serializer\Annotation\Groups;


#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(security: "is_granted('ROLE_ADMIN')"),
        new Put(security: "is_granted('ROLE_ADMIN')"),
        new Patch(security: "is_granted('ROLE_ADMIN')"),
        new Delete(security: "is_granted('ROLE_ADMIN')"),
    ],
    normalizationContext: ['groups' => ['producer_info:read']],
    paginationClientItemsPerPage: true
)]
#[ApiFilter(filterClass: ProducerCategoryFilter::class, properties: ['category_id'])]
#[ORM\Entity(repositoryClass: ProducerRepository::class)]
class Producer implements Translatable, PageableInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['product_item:read', 'product_list:read', 'producer_info:read'])]
    private $id;

    #[ORM\Column(type: 'string', length: 255)]
    #[Gedmo\Translatable]
    #[Groups(['producer_info:read','product_item:read', 'product_list:read', 'product_info:write', 'search_result'])]
    private $name;

    #[Groups(['producer_info:read'])]
    #[Gedmo\Translatable]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $menu_name;

    #[Groups(['producer_info:read'])]
    #[Gedmo\Translatable]
    #[ORM\Column(type: 'string', length: 255)]
    private $title;

    #[Groups(['producer_info:read'])]
    #[Gedmo\Translatable]
    #[ORM\Column(type: 'text', nullable: true)]
    private $description;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Gedmo\Translatable]
    private $html;

    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    private $is_menu;

    #[ORM\OneToMany(targetEntity: Product::class, mappedBy: 'producer')]
    private $Product;

    #[Groups(['product_item:read', 'product_list:read', 'producer_info:read','product_info:write', 'search_result'])]
    #[ORM\ManyToOne(inversedBy: 'producers')]
    private ?Upload $upload = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product_item:read'])]
    #[Gedmo\Translatable]
    private string $slug;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['producer_info:read'])]
    private ?string $link = null;

    #[ORM\OneToMany(mappedBy: 'producer', targetEntity: ProducerUploadGroup::class)]
    private Collection $producerUploadGroups;

    #[Gedmo\Locale]
    private $locale;

    public function __construct()
    {
        $this->Product = new ArrayCollection();
        $this->producerUploadGroups = new ArrayCollection();
    }

    public function setTranslatableLocale($locale): void
    {
        $this->locale = $locale;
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

    public function getMenuName(): ?string
    {
        return $this->menu_name;
    }

    public function setMenuName(?string $menu_name): self
    {
        $this->menu_name = $menu_name;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getHtml(): ?string
    {
        return $this->html;
    }

    public function setHtml(?string $html): self
    {
        $this->html = $html;

        return $this;
    }

    public function getIsMenu(): ?bool
    {
        return $this->is_menu;
    }

    public function setIsMenu(bool $is_menu): self
    {
        $this->is_menu = $is_menu;

        return $this;
    }

    /**
     * @return Collection|Product[]
     */
    public function getProduct(): Collection
    {
        return $this->Product;
    }

    public function addProduct(Product $product): self
    {
        if (!$this->Product->contains($product)) {
            $this->Product[] = $product;
            $product->setProducer($this);
        }

        return $this;
    }

    public function removeProduct(Product $product): self
    {
        if ($this->Product->removeElement($product)) {
            // set the owning side to null (unless already changed)
            if ($product->getProducer() === $this) {
                $product->setProducer(null);
            }
        }

        return $this;
    }

    public function getUpload(): ?Upload
    {
        return $this->upload;
    }

    public function setUpload(?Upload $upload): self
    {
        $this->upload = $upload;

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = $slug;

        return $this;
    }

    public function getLink(): ?string
    {
        return $this->link;
    }

    public function setLink(?string $link): self
    {
        $this->link = $link;

        return $this;
    }

    /**
     * @return Collection<int, ProducerUploadGroup>
     */
    public function getProducerUploadGroups(): Collection
    {
        return $this->producerUploadGroups;
    }

    public function addProducerUploadGroup(ProducerUploadGroup $producerUploadGroup): static
    {
        if (!$this->producerUploadGroups->contains($producerUploadGroup)) {
            $this->producerUploadGroups->add($producerUploadGroup);
            $producerUploadGroup->setProducer($this);
        }

        return $this;
    }

    public function removeProducerUploadGroup(ProducerUploadGroup $producerUploadGroup): static
    {
        if ($this->producerUploadGroups->removeElement($producerUploadGroup)) {
            // set the owning side to null (unless already changed)
            if ($producerUploadGroup->getProducer() === $this) {
                $producerUploadGroup->setProducer(null);
            }
        }

        return $this;
    }

    public function getControllerName(): string {
        return 'shop_producer_products';
    }
}
