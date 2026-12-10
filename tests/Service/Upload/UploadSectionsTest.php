<?php

namespace Greendot\EshopBundle\Tests\Service\Upload;

use Greendot\EshopBundle\Entity\Project\Category;
use Greendot\EshopBundle\Entity\Project\CategoryUploadGroup;
use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\Upload;
use Greendot\EshopBundle\Entity\Project\UploadGroup;
use Greendot\EshopBundle\Enum\UploadGroupTypeEnum;
use Greendot\EshopBundle\Service\Upload\UploadSections;
use PHPUnit\Framework\TestCase;

class UploadSectionsTest extends TestCase
{
    public function testSectionsOrderNullSequenceLastThenId(): void
    {
        $category = new Category();
        $this->link($category, $this->group(5, 'E', [$this->upload(1, 'a')]), null);
        $this->link($category, $this->group(3, 'C', [$this->upload(2, 'b')]), 2);
        $this->link($category, $this->group(4, 'D', [$this->upload(3, 'c')]), null);
        $this->link($category, $this->group(9, 'A', [$this->upload(4, 'd')]), 1);
        $this->link($category, $this->group(2, 'B', [$this->upload(5, 'e')]), 2);

        $names = array_map(static fn (array $s) => $s['name'], (new UploadSections())->get($category));

        $this->assertSame(['A', 'B', 'C', 'D', 'E'], $names);
    }

    public function testUploadsOrderedBySequenceNullLastThenId(): void
    {
        $category = new Category();
        $this->link($category, $this->group(1, 'S', [
            $this->upload(7, 'g', null),
            $this->upload(6, 'f', null),
            $this->upload(8, 'h', 2),
            $this->upload(9, 'i', 1),
        ]), 1);

        $sections = (new UploadSections())->get($category);

        $this->assertSame([9, 8, 6, 7], array_map(static fn (Upload $u) => $u->getId(), $sections[0]['uploads']));
    }

    public function testSkipsEmptySectionsAndPathlessUploads(): void
    {
        $category = new Category();
        $this->link($category, $this->group(1, 'Empty', []), 1);
        $this->link($category, $this->group(2, 'OnlyPathless', [$this->upload(1, null)]), 2);
        $this->link($category, $this->group(3, 'Mixed', [$this->upload(2, null), $this->upload(3, 'x')]), 3);

        $sections = (new UploadSections())->get($category);

        $this->assertCount(1, $sections);
        $this->assertSame('Mixed', $sections[0]['name']);
        $this->assertCount(1, $sections[0]['uploads']);
        $this->assertSame(3, $sections[0]['uploads'][0]->getId());
    }

    public function testExcludesCategoryThumbnail(): void
    {
        $category = new Category();
        $thumb = $this->upload(1, 'thumb');
        $category->setUpload($thumb);
        $this->link($category, $this->group(1, 'S', [$thumb, $this->upload(2, 'file')]), 1);

        $sections = (new UploadSections())->get($category);

        $this->assertSame([2], array_map(static fn (Upload $u) => $u->getId(), $sections[0]['uploads']));
    }

    public function testFiltersByType(): void
    {
        $category = new Category();
        $this->link($category, $this->group(1, 'Files', [$this->upload(1, 'a')]), 1);
        $this->link($category, $this->group(2, 'Videos', [$this->upload(2, 'b')], UploadGroupTypeEnum::VIDEO), 2);

        $sections = new UploadSections();

        $this->assertSame(['Files'], array_column($sections->get($category), 'name'));
        $this->assertSame(['Videos'], array_column($sections->get($category, UploadGroupTypeEnum::VIDEO), 'name'));
        $this->assertSame([], $sections->get($category, UploadGroupTypeEnum::AUDIO));
    }

    public function testUnsupportedOwnerThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new UploadSections())->get(new \stdClass());
    }

    public function testNameNullForUnnamedSection(): void
    {
        $product = new Product();
        $group = $this->group(1, null, [$this->upload(1, 'a')]);
        $link = new \Greendot\EshopBundle\Entity\Project\ProductUploadGroup();
        $link->setUploadGroup($group);
        $link->setSequence(1);
        $product->addProductUploadGroup($link);

        $sections = (new UploadSections())->get($product);

        $this->assertCount(1, $sections);
        $this->assertNull($sections[0]['name']);
        $this->assertSame($group, $sections[0]['group']);
    }

    private function link(Category $category, UploadGroup $group, ?int $sequence): void
    {
        $link = new CategoryUploadGroup();
        $link->setUploadGroup($group);
        $link->setSequence($sequence);
        $category->addCategoryUploadGroup($link);
    }

    /** @param list<Upload> $uploads */
    private function group(int $id, ?string $name, array $uploads, UploadGroupTypeEnum $type = UploadGroupTypeEnum::ATTACHMENT): UploadGroup
    {
        $group = new UploadGroup();
        $this->setId($group, $id);
        $group->setName($name)->setType($type);
        foreach ($uploads as $upload) {
            $group->addUpload($upload);
        }

        return $group;
    }

    private function upload(int $id, ?string $path, ?int $sequence = null): Upload
    {
        $upload = new Upload();
        $this->setId($upload, $id);
        if ($path !== null) {
            $upload->setPath($path);
        }
        $upload->setSequence($sequence);

        return $upload;
    }

    private function setId(object $object, int $id): void
    {
        $property = new \ReflectionProperty($object, 'id');
        $property->setValue($object, $id);
    }
}
