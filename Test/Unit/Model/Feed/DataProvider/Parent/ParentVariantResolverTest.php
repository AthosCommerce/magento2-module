<?php
/**
 * Copyright (C) 2025 AthosCommerce <https://athoscommerce.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace AthosCommerce\Feed\Test\Unit\Model\Feed\DataProvider\Parent;

use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\Feed\DataProvider\Context\ParentRelationsContext;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\ParentVariantResolver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use Magento\Framework\DataObject;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ParentVariantResolverTest extends TestCase
{
    private ParentVariantResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new ParentVariantResolver(
            $this->createMock(ParentRelationsContext::class),
            $this->createMock(AthosCommerceLogger::class)
        );
    }

    public function testOptionLabelsAreLoadedOncePerAttributeAndStore(): void
    {
        $source = $this->createMock(AbstractSource::class);
        $source->expects($this->once())
            ->method('getAllOptions')
            ->with(false)
            ->willReturn([
                ['value' => '10', 'label' => 'Red'],
                ['value' => '11', 'label' => 'Blue'],
            ]);
        $source->expects($this->never())->method('getOptionText');
        $parent = $this->createParent([$this->createAttribute('color', 93, 1, $source)]);

        $this->assertSame(['color' => ['value' => 'Red']], $this->resolver->getVariantOptions($parent, $this->createChild(['color' => '10'])));
        $this->assertSame(['color' => ['value' => 'Blue']], $this->resolver->getVariantOptions($parent, $this->createChild(['color' => '11'])));
        $this->assertSame(['color' => ['value' => 'Red']], $this->resolver->getVariantOptions($parent, $this->createChild(['color' => 10])));
    }

    public function testUnknownOptionFallsBackToSourceLookup(): void
    {
        $source = $this->createMock(AbstractSource::class);
        $source->method('getAllOptions')->willReturn([['value' => '10', 'label' => 'Red']]);
        $source->expects($this->once())
            ->method('getOptionText')
            ->with('99')
            ->willReturn('Added later');
        $parent = $this->createParent([$this->createAttribute('color', 93, 1, $source)]);

        $this->assertSame(
            ['color' => ['value' => 'Added later']],
            $this->resolver->getVariantOptions($parent, $this->createChild(['color' => '99']))
        );
    }

    public function testLabelsAreCachedPerStoreAndClearedOnReset(): void
    {
        $source = $this->createMock(AbstractSource::class);
        $source->expects($this->exactly(3))
            ->method('getAllOptions')
            ->willReturnOnConsecutiveCalls(
                [['value' => '10', 'label' => 'Red']],
                [['value' => '10', 'label' => 'Rot']],
                [['value' => '10', 'label' => 'Rouge']]
            );
        $defaultStoreParent = $this->createParent([$this->createAttribute('color', 93, 1, $source)]);
        $germanStoreParent = $this->createParent([$this->createAttribute('color', 93, 2, $source)]);
        $child = $this->createChild(['color' => '10']);

        $this->assertSame('Red', $this->resolver->getVariantOptions($defaultStoreParent, $child)['color']['value']);
        $this->assertSame('Rot', $this->resolver->getVariantOptions($germanStoreParent, $child)['color']['value']);
        $this->assertSame('Red', $this->resolver->getVariantOptions($defaultStoreParent, $child)['color']['value']);

        $this->resolver->reset();

        $this->assertSame('Rouge', $this->resolver->getVariantOptions($defaultStoreParent, $child)['color']['value']);
    }

    private function createAttribute(
        string $code,
        int $attributeId,
        int $storeId,
        AbstractSource $source
    ): DataObject {
        $attribute = $this->createMock(Attribute::class);
        $attribute->method('getAttributeCode')->willReturn($code);
        $attribute->method('getId')->willReturn($attributeId);
        $attribute->method('getStoreId')->willReturn($storeId);
        $attribute->method('getSource')->willReturn($source);

        return new DataObject(['product_attribute' => $attribute]);
    }

    private function createParent(array $configurableAttributes): Product&MockObject
    {
        $typeInstance = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getConfigurableAttributes'])
            ->getMock();
        $typeInstance->method('getConfigurableAttributes')->willReturn($configurableAttributes);

        $parent = $this->createMock(Product::class);
        $parent->method('getTypeId')->willReturn('configurable');
        $parent->method('getTypeInstance')->willReturn($typeInstance);

        return $parent;
    }

    private function createChild(array $data): Product&MockObject
    {
        $child = $this->createMock(Product::class);
        $child->method('getData')->willReturnCallback(static fn($key = '') => $data[$key] ?? null);

        return $child;
    }
}
