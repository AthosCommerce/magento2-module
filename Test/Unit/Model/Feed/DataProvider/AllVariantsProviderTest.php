<?php
/**
 * Copyright (C) 2025 AthosCommerce <https://athoscommerce.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 */

declare(strict_types=1);

namespace AthosCommerce\Feed\Test\Unit\Model\Feed\DataProvider;

use AthosCommerce\Feed\Api\Data\FeedSpecificationInterface;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\Feed\DataProvider\AllVariantsProvider;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\Constant;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\ParentVariantResolver;
use AthosCommerce\Feed\Model\Feed\DataProvider\Stock\StockProviderInterface;
use AthosCommerce\Feed\Model\Feed\DataProvider\Stock\StockResolverInterface;
use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AllVariantsProviderTest extends TestCase
{
    /**
     * @var AthosCommerceLogger|MockObject
     */
    private $loggerMock;

    /**
     * @var ParentVariantResolver|MockObject
     */
    private $parentVariantResolverMock;

    /**
     * @var StockRegistryInterface|MockObject
     */
    private $stockRegistryMock;

    /**
     * @var StockResolverInterface|MockObject
     */
    private $stockResolverMock;

    /**
     * @var StockProviderInterface|MockObject
     */
    private $stockProviderMock;

    /**
     * @var AllVariantsProvider
     */
    private $provider;

    /**
     * Legacy stock item qty per child id, used for inventory_quantity
     *
     * @var array<int, float>
     */
    private $legacyQty = [];

    protected function setUp(): void
    {
        $this->loggerMock = $this->createMock(AthosCommerceLogger::class);
        $this->parentVariantResolverMock = $this->createMock(ParentVariantResolver::class);
        $this->stockRegistryMock = $this->createMock(StockRegistryInterface::class);
        $this->stockResolverMock = $this->createMock(StockResolverInterface::class);
        $this->stockProviderMock = $this->createMock(StockProviderInterface::class);

        $this->stockResolverMock->method('resolve')->willReturn($this->stockProviderMock);
        $this->stockRegistryMock->method('getStockItem')
            ->willReturnCallback(function (int $productId) {
                $stockItem = $this->createMock(StockItemInterface::class);
                $stockItem->method('getQty')->willReturn($this->legacyQty[$productId] ?? 0.0);

                return $stockItem;
            });
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);

        $this->provider = new AllVariantsProvider(
            $this->loggerMock,
            $this->parentVariantResolverMock,
            $this->stockRegistryMock,
            $this->stockResolverMock
        );
    }

    public function testSalableQuantityUsesStockProviderAndKeepsInventoryQuantity(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $childOne = $this->createProductMock(11, 'simple', 'child-1');
        $childTwo = $this->createProductMock(12, 'simple', 'child-2');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childOne, $childTwo]);

        // inventory_quantity: raw legacy qty, ignores reservations
        $this->legacyQty = [11 => 5.0, 12 => 3.0];
        // salable_quantity: same source as the variant row stock_qty (reservation adjusted on MSI)
        $this->stockProviderMock->expects($this->once())
            ->method('getStock')
            ->with([11, 12])
            ->willReturn([
                11 => ['qty' => 0.0, 'in_stock' => false, 'is_stock_managed' => true],
                12 => ['qty' => 2.0, 'in_stock' => true, 'is_stock_managed' => true],
            ]);

        $result = $this->provider->getData(
            [['product_model' => $childOne]],
            $this->createSpecificationMock()
        );
        $variants = $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS];

        $this->assertCount(2, $variants);
        $this->assertSame(5, $variants[0]['attributes']['inventory_quantity']);
        $this->assertSame(0, $variants[0]['attributes']['salable_quantity']);
        $this->assertSame(3, $variants[1]['attributes']['inventory_quantity']);
        $this->assertSame(2, $variants[1]['attributes']['salable_quantity']);
    }

    public function testExistingVariantAttributesAreUnchanged(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1', 'Child One');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);
        $this->legacyQty = [11 => 4.0];
        $this->stockProviderMock->method('getStock')->willReturn([
            11 => ['qty' => 4.0, 'in_stock' => true, 'is_stock_managed' => true],
        ]);

        $result = $this->provider->getData([['product_model' => $child]], $this->createSpecificationMock());

        $this->assertSame(
            [
                'inventory_quantity' => 4,
                'salable_quantity' => 4,
                'title' => 'Child One',
                'sku' => 'child-1',
            ],
            $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']
        );
    }

    public function testSalableQuantityIsTruncatedToIntLikeInventoryQuantity(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);
        $this->stockProviderMock->method('getStock')->willReturn([
            11 => ['qty' => 2.75, 'in_stock' => true, 'is_stock_managed' => true],
        ]);

        $result = $this->provider->getData([['product_model' => $child]], $this->createSpecificationMock());

        $this->assertSame(2, $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['salable_quantity']);
    }

    public function testSalableQuantityIsZeroWhenStockProviderHasNoDataForChild(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);
        $this->legacyQty = [11 => 7.0];
        $this->stockProviderMock->method('getStock')->willReturn([]);

        $result = $this->provider->getData([['product_model' => $child]], $this->createSpecificationMock());
        $attributes = $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes'];

        $this->assertSame(7, $attributes['inventory_quantity']);
        $this->assertSame(0, $attributes['salable_quantity']);
    }

    public function testStockIsLoadedOncePerParentForSiblingRows(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $childOne = $this->createProductMock(11, 'simple', 'child-1');
        $childTwo = $this->createProductMock(12, 'simple', 'child-2');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childOne, $childTwo]);

        $this->stockProviderMock->expects($this->once())
            ->method('getStock')
            ->with([11, 12])
            ->willReturn([
                11 => ['qty' => 1.0, 'in_stock' => true, 'is_stock_managed' => true],
                12 => ['qty' => 6.0, 'in_stock' => true, 'is_stock_managed' => true],
            ]);

        $result = $this->provider->getData(
            [['product_model' => $childOne], ['product_model' => $childTwo]],
            $this->createSpecificationMock()
        );

        $this->assertSame(
            $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS],
            $result[1][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS]
        );
        $this->assertSame(6, $result[1][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][1]['attributes']['salable_quantity']);
    }

    public function testStockIsLoadedSeparatelyForDifferentParents(): void
    {
        $parentOne = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent-1');
        $parentTwo = $this->createProductMock(200, Constant::CONFIGURABLE_TYPE, 'parent-2');
        $childOne = $this->createProductMock(11, 'simple', 'child-1');
        $childTwo = $this->createProductMock(21, 'simple', 'child-2');

        $this->parentVariantResolverMock->method('getParentProduct')
            ->willReturnCallback(function ($product) use ($childOne, $parentOne, $parentTwo) {
                return $product === $childOne ? $parentOne : $parentTwo;
            });
        $this->parentVariantResolverMock->method('getChildProducts')
            ->willReturnCallback(function ($parent) use ($parentOne, $childOne, $childTwo) {
                return $parent === $parentOne ? [$childOne] : [$childTwo];
            });

        $this->stockProviderMock->expects($this->exactly(2))
            ->method('getStock')
            ->willReturnCallback(function (array $ids) {
                return $ids === [11]
                    ? [11 => ['qty' => 1.0, 'in_stock' => true, 'is_stock_managed' => true]]
                    : [21 => ['qty' => 9.0, 'in_stock' => true, 'is_stock_managed' => true]];
            });

        $result = $this->provider->getData(
            [['product_model' => $childOne], ['product_model' => $childTwo]],
            $this->createSpecificationMock()
        );

        $this->assertSame(1, $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['salable_quantity']);
        $this->assertSame(9, $result[1][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['salable_quantity']);
    }

    public function testMsiFlagFromSpecificationIsPassedToStockResolver(): void
    {
        $resolverMock = $this->createMock(StockResolverInterface::class);
        $resolverMock->expects($this->once())
            ->method('resolve')
            ->with(true)
            ->willReturn($this->stockProviderMock);
        $provider = new AllVariantsProvider(
            $this->loggerMock,
            $this->parentVariantResolverMock,
            $this->stockRegistryMock,
            $resolverMock
        );

        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);

        $provider->getData([['product_model' => $child]], $this->createSpecificationMock([], true, true));
    }

    public function testResetClearsCachedChildStock(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);

        $this->stockProviderMock->expects($this->exactly(2))
            ->method('getStock')
            ->willReturnOnConsecutiveCalls(
                [11 => ['qty' => 3.0, 'in_stock' => true, 'is_stock_managed' => true]],
                [11 => ['qty' => 0.0, 'in_stock' => false, 'is_stock_managed' => true]]
            );

        $specification = $this->createSpecificationMock();
        $first = $this->provider->getData([['product_model' => $child]], $specification);
        $this->provider->resetAfterFetchItems();
        $second = $this->provider->getData([['product_model' => $child]], $specification);

        $this->assertSame(3, $first[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['salable_quantity']);
        $this->assertSame(0, $second[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['salable_quantity']);
    }

    public function testStockIsNotLoadedWhenAllVariantsIsIgnored(): void
    {
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->stockResolverMock->expects($this->never())->method('resolve');
        $this->stockProviderMock->expects($this->never())->method('getStock');

        $products = [['product_model' => $child]];
        $result = $this->provider->getData(
            $products,
            $this->createSpecificationMock([AllVariantsProvider::FIELD_KEY_ALL_VARIANTS])
        );

        $this->assertSame($products, $result);
    }

    public function testStockIsNotLoadedWhenAllVariantsIsDisabled(): void
    {
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->stockResolverMock->expects($this->never())->method('resolve');
        $this->stockProviderMock->expects($this->never())->method('getStock');

        $products = [['product_model' => $child]];
        $result = $this->provider->getData($products, $this->createSpecificationMock([], false));

        $this->assertSame($products, $result);
    }

    public function testStockIsNotLoadedForRowsWithoutParent(): void
    {
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn(null);
        $this->stockProviderMock->expects($this->never())->method('getStock');

        $result = $this->provider->getData([['product_model' => $child]], $this->createSpecificationMock());

        $this->assertSame([], $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS]);
    }

    public function testStockIsNotLoadedForStandaloneOrNonSimpleRows(): void
    {
        $standalone = $this->createProductMock(11, 'simple', 'standalone');
        $configurable = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $this->parentVariantResolverMock->expects($this->never())->method('getParentProduct');
        $this->stockProviderMock->expects($this->never())->method('getStock');

        $result = $this->provider->getData(
            [
                ['product_model' => $standalone, Constant::IS_STANDALONE_PRODUCT_KEY => true],
                ['product_model' => $configurable],
            ],
            $this->createSpecificationMock()
        );

        $this->assertArrayNotHasKey(AllVariantsProvider::FIELD_KEY_ALL_VARIANTS, $result[0]);
        $this->assertArrayNotHasKey(AllVariantsProvider::FIELD_KEY_ALL_VARIANTS, $result[1]);
    }

    /**
     * @param array $ignoreFields
     * @param bool $includeAllVariants
     * @param bool $isMsiEnabled
     * @return FeedSpecificationInterface|MockObject
     */
    private function createSpecificationMock(
        array $ignoreFields = [],
        bool $includeAllVariants = true,
        bool $isMsiEnabled = false
    ) {
        $specificationMock = $this->createMock(FeedSpecificationInterface::class);
        $specificationMock->method('getIgnoreFields')->willReturn($ignoreFields);
        $specificationMock->method('getIncludeAllVariants')->willReturn($includeAllVariants);
        $specificationMock->method('getIsMsiEnabled')->willReturn($isMsiEnabled);

        return $specificationMock;
    }

    /**
     * @param int $id
     * @param string $typeId
     * @param string $sku
     * @param string $name
     * @return Product|MockObject
     */
    private function createProductMock(int $id, string $typeId, string $sku, string $name = '')
    {
        $productMock = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->addMethods(['getMsrp'])
            ->onlyMethods(['getId', 'getTypeId', 'getSku', 'getName', 'getPrice', 'getFinalPrice', 'getProductUrl'])
            ->getMock();
        $productMock->method('getId')->willReturn($id);
        $productMock->method('getTypeId')->willReturn($typeId);
        $productMock->method('getSku')->willReturn($sku);
        $productMock->method('getName')->willReturn($name);

        return $productMock;
    }
}
