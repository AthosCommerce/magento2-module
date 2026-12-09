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
use Magento\CatalogInventory\Api\Data\StockItemCollectionInterface;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockItemCriteriaInterface;
use Magento\CatalogInventory\Api\StockItemCriteriaInterfaceFactory;
use Magento\CatalogInventory\Api\StockItemRepositoryInterface;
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
     * @var StockItemCriteriaInterfaceFactory|MockObject
     */
    private $stockItemCriteriaFactoryMock;

    /**
     * @var StockItemCriteriaInterface|MockObject
     */
    private $stockItemCriteriaMock;

    /**
     * @var StockItemRepositoryInterface|MockObject
     */
    private $stockItemRepositoryMock;

    /**
     * @var StockConfigurationInterface|MockObject
     */
    private $stockConfigurationMock;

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
        $this->stockItemCriteriaFactoryMock = $this->createMock(StockItemCriteriaInterfaceFactory::class);
        $this->stockItemCriteriaMock = $this->createMock(StockItemCriteriaInterface::class);
        $this->stockItemRepositoryMock = $this->createMock(StockItemRepositoryInterface::class);
        $this->stockConfigurationMock = $this->createMock(StockConfigurationInterface::class);
        $this->stockResolverMock = $this->createMock(StockResolverInterface::class);
        $this->stockProviderMock = $this->createMock(StockProviderInterface::class);

        $this->stockResolverMock->method('resolve')->willReturn($this->stockProviderMock);
        $this->stockItemCriteriaFactoryMock->method('create')->willReturn($this->stockItemCriteriaMock);
        $this->stockConfigurationMock->method('getDefaultScopeId')->willReturn(0);
        // legacy cataloginventory_stock_item rows for inventory_quantity, filtered by the requested product IDs
        $requestedIds = [];
        $this->stockItemCriteriaMock->method('setProductsFilter')
            ->willReturnCallback(function ($ids) use (&$requestedIds) {
                $requestedIds = $ids;
                return $this->stockItemCriteriaMock;
            });
        $this->stockItemRepositoryMock->method('getList')
            ->willReturnCallback(function () use (&$requestedIds) {
                $items = [];
                foreach ($requestedIds as $productId) {
                    if (!isset($this->legacyQty[$productId])) {
                        continue;
                    }
                    $stockItem = $this->createMock(StockItemInterface::class);
                    $stockItem->method('getProductId')->willReturn($productId);
                    $stockItem->method('getQty')->willReturn($this->legacyQty[$productId]);
                    $items[] = $stockItem;
                }
                $collection = $this->createMock(StockItemCollectionInterface::class);
                $collection->method('getItems')->willReturn($items);

                return $collection;
            });
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);

        $this->provider = $this->createProvider($this->stockResolverMock);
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

    public function testStockIsLoadedOnceForAllParentsInBatch(): void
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

        $this->legacyQty = [11 => 4.0, 21 => 8.0];
        $this->stockProviderMock->expects($this->once())
            ->method('getStock')
            ->with([11, 21])
            ->willReturn([
                11 => ['qty' => 1.0, 'in_stock' => true, 'is_stock_managed' => true],
                21 => ['qty' => 9.0, 'in_stock' => true, 'is_stock_managed' => true],
            ]);
        $this->stockItemRepositoryMock->expects($this->once())->method('getList');

        $result = $this->provider->getData(
            [['product_model' => $childOne], ['product_model' => $childTwo]],
            $this->createSpecificationMock()
        );

        $this->assertSame(1, $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['salable_quantity']);
        $this->assertSame(9, $result[1][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['salable_quantity']);
        $this->assertSame(4, $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['inventory_quantity']);
        $this->assertSame(8, $result[1][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['inventory_quantity']);
    }

    public function testMsiFlagFromSpecificationIsPassedToStockResolver(): void
    {
        $resolverMock = $this->createMock(StockResolverInterface::class);
        $resolverMock->expects($this->once())
            ->method('resolve')
            ->with(true)
            ->willReturn($this->stockProviderMock);
        $provider = $this->createProvider($resolverMock);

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

    public function testVariantListIsBuiltOncePerParentNotPerSiblingRow(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $children = [
            $this->createProductMock(11, 'simple', 'child-1'),
            $this->createProductMock(12, 'simple', 'child-2'),
            $this->createProductMock(13, 'simple', 'child-3'),
        ];
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);

        // 3 sibling rows used to rebuild 3 x 3 variants; now the family is built once
        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->willReturn($children);
        $resolverMock = $this->parentVariantResolverMock;
        $resolverMock->expects($this->exactly(3))->method('getVariantOptions');
        $this->stockItemRepositoryMock->expects($this->once())->method('getList');

        $result = $this->provider->getData(
            array_map(static function ($child) {
                return ['product_model' => $child];
            }, $children),
            $this->createSpecificationMock()
        );

        $this->assertCount(3, $result[2][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS]);
        $this->assertSame(
            $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS],
            $result[2][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS]
        );
    }

    public function testVariantListIsReusedAcrossBatchesUntilFetchReset(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $childOne = $this->createProductMock(11, 'simple', 'child-1');
        $childTwo = $this->createProductMock(12, 'simple', 'child-2');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->willReturn([$childOne, $childTwo]);
        $this->stockProviderMock->expects($this->once())->method('getStock')->willReturn([]);

        $specification = $this->createSpecificationMock();
        $first = $this->provider->getData([['product_model' => $childOne]], $specification);
        // sibling arrives in the next batch of the same fetch
        $second = $this->provider->getData([['product_model' => $childTwo]], $specification);

        $this->assertSame(
            $first[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS],
            $second[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS]
        );
    }

    public function testInventoryQuantityIsLoadedInOneQueryForDefaultScope(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $childOne = $this->createProductMock(11, 'simple', 'child-1');
        $childTwo = $this->createProductMock(12, 'simple', 'child-2');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childOne, $childTwo]);
        $this->legacyQty = [11 => 6.0, 12 => 1.0];

        $this->stockItemCriteriaFactoryMock->expects($this->once())->method('create');
        $this->stockItemCriteriaMock->expects($this->once())->method('setScopeFilter')->with(0);
        $this->stockItemRepositoryMock->expects($this->once())->method('getList');

        $result = $this->provider->getData([['product_model' => $childOne]], $this->createSpecificationMock());
        $variants = $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS];

        $this->assertSame(6, $variants[0]['attributes']['inventory_quantity']);
        $this->assertSame(1, $variants[1]['attributes']['inventory_quantity']);
    }

    public function testInventoryQuantityIsZeroForChildWithoutStockItem(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);
        $this->legacyQty = [];

        $result = $this->provider->getData([['product_model' => $child]], $this->createSpecificationMock());

        $this->assertSame(0, $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes']['inventory_quantity']);
    }

    public function testSalableStockFailureIsLoggedAndDoesNotFailTheBatch(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);
        $this->legacyQty = [11 => 5.0];
        $this->stockProviderMock->method('getStock')->willThrowException(new \RuntimeException('msi down'));

        $this->loggerMock->expects($this->once())
            ->method('error')
            ->with('[AllVariantsProvider] Could not load variant salable stock', $this->anything());

        $result = $this->provider->getData([['product_model' => $child]], $this->createSpecificationMock());
        $attributes = $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes'];

        $this->assertSame(5, $attributes['inventory_quantity']);
        $this->assertSame(0, $attributes['salable_quantity']);
    }

    public function testInventoryQuantityFailureIsLoggedAndDoesNotFailTheBatch(): void
    {
        $parent = $this->createProductMock(100, Constant::CONFIGURABLE_TYPE, 'parent');
        $child = $this->createProductMock(11, 'simple', 'child-1');
        $this->parentVariantResolverMock->method('getParentProduct')->willReturn($parent);
        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$child]);
        $this->stockProviderMock->method('getStock')->willReturn([
            11 => ['qty' => 3.0, 'in_stock' => true, 'is_stock_managed' => true],
        ]);

        $repositoryMock = $this->createMock(StockItemRepositoryInterface::class);
        $repositoryMock->method('getList')->willThrowException(new \RuntimeException('db down'));
        $provider = new AllVariantsProvider(
            $this->loggerMock,
            $this->parentVariantResolverMock,
            $this->stockResolverMock,
            $this->stockItemCriteriaFactoryMock,
            $repositoryMock,
            $this->stockConfigurationMock
        );

        $this->loggerMock->expects($this->once())
            ->method('error')
            ->with('[AllVariantsProvider] Could not load variant inventory quantity', $this->anything());

        $result = $provider->getData([['product_model' => $child]], $this->createSpecificationMock());
        $attributes = $result[0][AllVariantsProvider::FIELD_KEY_ALL_VARIANTS][0]['attributes'];

        $this->assertSame(0, $attributes['inventory_quantity']);
        $this->assertSame(3, $attributes['salable_quantity']);
    }

    public function testResetClearsVariantRowsAndResolverOptionLabels(): void
    {
        $this->parentVariantResolverMock->expects($this->once())->method('reset');

        $this->provider->reset();
    }

    /**
     * @param StockResolverInterface|MockObject $stockResolver
     * @return AllVariantsProvider
     */
    private function createProvider($stockResolver): AllVariantsProvider
    {
        return new AllVariantsProvider(
            $this->loggerMock,
            $this->parentVariantResolverMock,
            $stockResolver,
            $this->stockItemCriteriaFactoryMock,
            $this->stockItemRepositoryMock,
            $this->stockConfigurationMock
        );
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
