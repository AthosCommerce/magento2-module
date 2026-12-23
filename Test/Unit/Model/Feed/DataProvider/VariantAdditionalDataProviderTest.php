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
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\Constant;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\ParentVariantResolver;
use AthosCommerce\Feed\Model\Feed\DataProvider\Stock\StockProviderInterface;
use AthosCommerce\Feed\Model\Feed\DataProvider\Stock\StockResolverInterface;
use AthosCommerce\Feed\Model\Feed\DataProvider\VariantAdditionalDataProvider;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use PHPUnit\Framework\TestCase;

class VariantAdditionalDataProviderTest extends TestCase
{
    /**
     * @var ParentVariantResolver|\PHPUnit\Framework\MockObject\MockObject
     */
    private $parentVariantResolverMock;

    /**
     * @var MetadataPool|\PHPUnit\Framework\MockObject\MockObject
     */
    private $metadataPoolMock;

    /**
     * @var EntityMetadataInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $entityMetadataMock;

    /**
     * @var AthosCommerceLogger|\PHPUnit\Framework\MockObject\MockObject
     */
    private $loggerMock;

    /**
     * @var StockResolverInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $stockResolverMock;

    /**
     * @var StockProviderInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $stockProviderMock;

    /**
     * @var VariantAdditionalDataProvider
     */
    private $provider;

    protected function setUp(): void
    {
        $this->parentVariantResolverMock = $this->createMock(ParentVariantResolver::class);
        $this->metadataPoolMock = $this->createMock(MetadataPool::class);
        $this->entityMetadataMock = $this->createMock(EntityMetadataInterface::class);
        $this->loggerMock = $this->createMock(AthosCommerceLogger::class);
        $this->stockResolverMock = $this->createMock(StockResolverInterface::class);
        $this->stockProviderMock = $this->createMock(StockProviderInterface::class);
        $this->stockResolverMock->method('resolve')->willReturn($this->stockProviderMock);

        $this->metadataPoolMock->method('getMetadata')
            ->with(ProductInterface::class)
            ->willReturn($this->entityMetadataMock);

        $this->entityMetadataMock->method('getLinkField')
            ->willReturn('row_id');

        $this->provider = new VariantAdditionalDataProvider(
            $this->parentVariantResolverMock,
            $this->metadataPoolMock,
            $this->loggerMock,
            $this->stockResolverMock
        );
    }

    public function testGetDataReturnsOriginalProductsWhenFieldIgnored(): void
    {
        $specificationMock = $this->createSpecificationMock(
            [VariantAdditionalDataProvider::FIELD_KEY],
            [],
            200
        );

        $productMock = $this->createProductMock(11, 1011, 'simple', 'simple-sku');
        $products = [
            [
                'product_model' => $productMock,
                'entity_id' => 11,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);

        $this->assertSame($products, $result);
    }

    public function testGetDataReturnsEmptyArrayWhenParentCannotBeResolved(): void
    {
        $childProductMock = $this->createProductMock(12, 1012, 'simple', 'child-sku');

        $this->parentVariantResolverMock->expects($this->once())
            ->method('resolveParentProductForRow')
            ->willReturn(null);

        $specificationMock = $this->createSpecificationMock([], [], 200);
        $products = [
            [
                'product_model' => $childProductMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);

        $this->assertArrayNotHasKey(VariantAdditionalDataProvider::FIELD_KEY, $result[0]);
    }

    public function testGetDataBuildsVariantAdditionalDataForConfigurableParent(): void
    {
        $parentProductMock = $this->createProductMock(100, 1100, Constant::CONFIGURABLE_TYPE, 'parent-config');
        $childOneMock = $this->createChildProductMock(21, 2021, 'child-one', true, ['price' => '107.00']);
        $childTwoMock = $this->createChildProductMock(22, 2022, 'child-two', false, ['price' => '108.00']);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->with($parentProductMock)
            ->willReturn([$childOneMock, $childTwoMock]);

        $this->parentVariantResolverMock->expects($this->exactly(2))
            ->method('getVariantOptions')
            ->willReturnOnConsecutiveCalls(
                [
                    'color' => ['value' => 'Olive'],
                    'size' => ['value' => 'L'],
                ],
                [
                    'color' => ['value' => 'Navy'],
                    'size' => ['value' => 'M'],
                ]
            );

        $specificationMock = $this->createSpecificationMock([], ['price'], 200);

        $products = [
            [
                'product_model' => $parentProductMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);
        $rows = $result[0][VariantAdditionalDataProvider::FIELD_KEY];

        $this->assertCount(2, $rows);

        $this->assertSame('21', $rows[0]['variant_id']);
        $this->assertSame(
            [
                'color' => 'Olive',
                'size' => 'L',
            ],
            $rows[0]['options']
        );
        $this->assertTrue($rows[0]['available']);
        $this->assertSame('107.00', $rows[0]['price']);

        $this->assertSame('22', $rows[1]['variant_id']);
        $this->assertSame(
            [
                'color' => 'Navy',
                'size' => 'M',
            ],
            $rows[1]['options']
        );
        $this->assertFalse($rows[1]['available']);
        $this->assertSame('108.00', $rows[1]['price']);
    }

    public function testGetDataBuildsVariantAdditionalDataForGroupedParentWithEmptyOptions(): void
    {
        $parentProductMock = $this->createProductMock(200, 2200, Constant::GROUPED_TYPE, 'parent-grouped');
        $childProductMock = $this->createChildProductMock(31, 3031, 'grouped-child', true, []);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->with($parentProductMock)
            ->willReturn([$childProductMock]);

        $this->parentVariantResolverMock->expects($this->never())
            ->method('getVariantOptions');

        $specificationMock = $this->createSpecificationMock([], [], 200);

        $products = [
            [
                'product_model' => $parentProductMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);
        $rows = $result[0][VariantAdditionalDataProvider::FIELD_KEY];

        $this->assertCount(1, $rows);
        $this->assertSame('31', $rows[0]['variant_id']);
        $this->assertSame('{}', $rows[0]['options']);
        $this->assertTrue($rows[0]['available']);
    }

    public function testGetDataUsesVariantLimitFromSpecification(): void
    {
        $parentProductMock = $this->createProductMock(300, 3300, Constant::CONFIGURABLE_TYPE, 'parent-limit');
        $childOneMock = $this->createChildProductMock(41, 4041, 'child-1', true, []);
        $childTwoMock = $this->createChildProductMock(42, 4042, 'child-2', true, []);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->willReturn([$childOneMock, $childTwoMock]);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getVariantOptions')
            ->willReturn(['color' => ['value' => 'Olive']]);

        $specificationMock = $this->createSpecificationMock([], [], 1);

        $products = [
            [
                'product_model' => $parentProductMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);
        $rows = $result[0][VariantAdditionalDataProvider::FIELD_KEY];

        $this->assertCount(1, $rows);
        $this->assertSame('41', $rows[0]['variant_id']);
    }

    public function testGetDataFallsBackToDefaultVariantLimitWhenSpecificationLimitIsInvalid(): void
    {
        $parentProductMock = $this->createProductMock(400, 4400, Constant::CONFIGURABLE_TYPE, 'parent-default-limit');
        $childOneMock = $this->createChildProductMock(51, 5051, 'child-1', true, []);
        $childTwoMock = $this->createChildProductMock(52, 5052, 'child-2', true, []);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->willReturn([$childOneMock, $childTwoMock]);

        $this->parentVariantResolverMock->expects($this->exactly(2))
            ->method('getVariantOptions')
            ->willReturn(['color' => ['value' => 'Olive']]);

        $specificationMock = $this->createSpecificationMock([], [], 0);

        $products = [
            [
                'product_model' => $parentProductMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);
        $rows = $result[0][VariantAdditionalDataProvider::FIELD_KEY];

        $this->assertCount(2, $rows);
    }

    public function testGetDataLimitsAdditionalFieldsToFiveAndSkipsReservedFields(): void
    {
        $parentProductMock = $this->createProductMock(500, 5500, Constant::CONFIGURABLE_TYPE, 'parent-additional');
        $childProductMock = $this->createChildProductMock(
            61,
            6061,
            'child-additional',
            true,
            [
                'price' => '10.00',
                'special_price' => '9.00',
                'brand' => 'Athos',
                'material' => 'Cotton',
                'pattern' => 'Solid',
                'season' => 'Summer',
            ]
        );

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->willReturn([$childProductMock]);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getVariantOptions')
            ->willReturn(['color' => ['value' => 'Black']]);

        $specificationMock = $this->createSpecificationMock(
            [],
            ['variant_id', 'options', 'available', 'price', 'special_price', 'brand', 'material', 'pattern', 'season'],
            200
        );

        $products = [
            [
                'product_model' => $parentProductMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);
        $row = $result[0][VariantAdditionalDataProvider::FIELD_KEY][0];

        $this->assertArrayHasKey('price', $row);
        $this->assertArrayHasKey('special_price', $row);
        $this->assertArrayHasKey('brand', $row);
        $this->assertArrayHasKey('material', $row);
        $this->assertArrayHasKey('pattern', $row);
        $this->assertArrayNotHasKey('season', $row);

        $this->assertCount(8, $row);
    }

    /**
     * On Adobe Commerce the link field is row_id, a staging version id that changes with scheduled updates.
     * variant_id must be the child's entity_id, the id its own feed row, orders and tracking use.
     */
    public function testVariantIdIsChildEntityIdWhenRowIdDiffers(): void
    {
        $parentProductMock = $this->createProductMock(600, 6600, Constant::CONFIGURABLE_TYPE, 'parent-staged');
        $childProductMock = $this->createChildProductMock(71, 7072, 'child-staged', true, []);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->willReturn([$childProductMock]);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getVariantOptions')
            ->willReturn(['size' => ['value' => 'M']]);

        $specificationMock = $this->createSpecificationMock([], [], 200);

        $products = [
            [
                'product_model' => $parentProductMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);
        $row = $result[0][VariantAdditionalDataProvider::FIELD_KEY][0];

        $this->assertSame('71', $row['variant_id']);
    }

    public function testGetDataReturnsEmptyArrayWhenUnsupportedParentType(): void
    {
        $productMock = $this->createProductMock(700, 7700, 'simple', 'simple-unsupported');

        $this->parentVariantResolverMock->expects($this->once())
            ->method('resolveParentProductForRow')
            ->willReturn($productMock);

        $specificationMock = $this->createSpecificationMock([], [], 200);

        $products = [
            [
                'product_model' => $productMock,
            ]
        ];

        $result = $this->provider->getData($products, $specificationMock);

        $this->assertArrayNotHasKey(VariantAdditionalDataProvider::FIELD_KEY, $result[0]);
    }

    public function testGetDataCachesVariantRowsForRowsSharingSameParent(): void
    {
        $parentProductMock = $this->createProductMock(800, 8800, Constant::CONFIGURABLE_TYPE, 'parent-cached');
        $childProductMock = $this->createChildProductMock(81, 8081, 'child-cached', true, ['price' => '99.00']);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getChildProducts')
            ->with($parentProductMock)
            ->willReturn([$childProductMock]);

        $this->parentVariantResolverMock->expects($this->once())
            ->method('getVariantOptions')
            ->with($parentProductMock, $childProductMock)
            ->willReturn(['color' => ['value' => 'Green']]);

        $specificationMock = $this->createSpecificationMock([], ['price'], 200);

        $products = [
            ['product_model' => $parentProductMock],
            ['product_model' => $parentProductMock],
        ];

        $result = $this->provider->getData($products, $specificationMock);

        $this->assertSame(
            $result[0][VariantAdditionalDataProvider::FIELD_KEY],
            $result[1][VariantAdditionalDataProvider::FIELD_KEY]
        );
    }

    public function testAvailableFollowsVariantStockInsteadOfMagentoIsAvailable(): void
    {
        $parentProductMock = $this->createProductMock(900, 9900, Constant::CONFIGURABLE_TYPE, 'parent-stock');
        // isAvailable() says true (e.g. "display out of stock products" enabled) but the variant is out of stock
        $outOfStockChild = $this->createChildProductMock(91, 9091, 'child-oos', true, []);
        // isAvailable() says false but the stock provider reports the variant in stock
        $inStockChild = $this->createChildProductMock(92, 9092, 'child-in', false, []);

        $this->parentVariantResolverMock->method('getChildProducts')
            ->willReturn([$outOfStockChild, $inStockChild]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);

        $this->stockProviderMock->expects($this->once())
            ->method('getStock')
            ->with([91, 92])
            ->willReturn([
                91 => ['qty' => 0.0, 'in_stock' => false, 'is_stock_managed' => true],
                92 => ['qty' => 4.0, 'in_stock' => true, 'is_stock_managed' => true],
            ]);

        $result = $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock([], [], 200)
        );
        $rows = $result[0][VariantAdditionalDataProvider::FIELD_KEY];

        $this->assertFalse($rows[0]['available']);
        $this->assertTrue($rows[1]['available']);
    }

    public function testDisabledVariantIsNotAvailableEvenWhenInStock(): void
    {
        $parentProductMock = $this->createProductMock(901, 9901, Constant::CONFIGURABLE_TYPE, 'parent-disabled');
        $disabledChild = $this->createChildProductMock(93, 9093, 'child-disabled', true, [], Status::STATUS_DISABLED);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$disabledChild]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->stockProviderMock->method('getStock')->willReturn([
            93 => ['qty' => 10.0, 'in_stock' => true, 'is_stock_managed' => true],
        ]);

        $result = $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock([], [], 200)
        );

        $this->assertFalse($result[0][VariantAdditionalDataProvider::FIELD_KEY][0]['available']);
    }

    public function testStockAdditionalFieldsUseStockProviderValuesWithVariantRowCasting(): void
    {
        $parentProductMock = $this->createProductMock(902, 9902, Constant::CONFIGURABLE_TYPE, 'parent-fields');
        // raw model data is wrong/missing for computed stock fields; it must not be used
        $childMock = $this->createChildProductMock(94, 9094, 'child-fields', true, ['in_stock' => null]);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childMock]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->stockProviderMock->method('getStock')->willReturn([
            94 => ['qty' => 0.0, 'in_stock' => false, 'is_stock_managed' => true],
        ]);

        $result = $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock(
                [],
                ['in_stock', 'stock_qty', 'is_stock_managed', '__in_stock', 'is_in_stock'],
                200
            )
        );
        $row = $result[0][VariantAdditionalDataProvider::FIELD_KEY][0];

        // same casts StockProvider applies to the variant's own row
        $this->assertSame(0, $row['in_stock']);
        $this->assertSame(0.0, $row['stock_qty']);
        $this->assertSame(1, $row['is_stock_managed']);
        $this->assertFalse($row['__in_stock']);
        $this->assertSame(0, $row['is_in_stock']);
        $this->assertFalse($row['available']);
    }

    /**
     * @dataProvider nativeStockAliasProvider
     */
    public function testNativeStockAliasesResolveFromStockData(string $field, $expected): void
    {
        $parentProductMock = $this->createProductMock(903, 9903, Constant::CONFIGURABLE_TYPE, 'parent-alias');
        $childMock = $this->createChildProductMock(95, 9095, 'child-alias', true, []);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childMock]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->stockProviderMock->method('getStock')->willReturn([
            95 => ['qty' => 7.0, 'in_stock' => true, 'is_stock_managed' => false],
        ]);

        $result = $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock([], [$field], 200)
        );

        $this->assertSame($expected, $result[0][VariantAdditionalDataProvider::FIELD_KEY][0][$field]);
    }

    public static function nativeStockAliasProvider(): array
    {
        return [
            'is_in_stock' => ['is_in_stock', 1],
            'stock_status' => ['stock_status', 1],
            'quantity_and_stock_status' => ['quantity_and_stock_status', 1],
            'qty' => ['qty', 7.0],
        ];
    }

    public function testVariantStockMatchesVariantRowsAlreadyInBatch(): void
    {
        $parentProductMock = $this->createProductMock(904, 9904, Constant::CONFIGURABLE_TYPE, 'parent-batch');
        $childInBatch = $this->createChildProductMock(96, 9096, 'child-in-batch', true, []);
        $childNotInBatch = $this->createChildProductMock(97, 9097, 'child-not-in-batch', true, []);

        $this->parentVariantResolverMock->method('getChildProducts')
            ->willReturn([$childInBatch, $childNotInBatch]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->parentVariantResolverMock->method('resolveParentProductForRow')->willReturn($parentProductMock);

        // only the child without a row in this batch is looked up
        $this->stockProviderMock->expects($this->once())
            ->method('getStock')
            ->with([97])
            ->willReturn([97 => ['qty' => 2.0, 'in_stock' => true, 'is_stock_managed' => true]]);

        // variant row as StockProvider leaves it
        $variantRow = [
            'entity_id' => 96,
            'product_model' => $childInBatch,
            'in_stock' => 0,
            'stock_qty' => 0.0,
            'is_stock_managed' => 1,
        ];

        $result = $this->provider->getData(
            [$variantRow],
            $this->createSpecificationMock([], ['in_stock', 'stock_qty', 'is_stock_managed'], 200)
        );
        $rows = $result[0][VariantAdditionalDataProvider::FIELD_KEY];

        $this->assertSame($variantRow['in_stock'], $rows[0]['in_stock']);
        $this->assertSame($variantRow['stock_qty'], $rows[0]['stock_qty']);
        $this->assertSame($variantRow['is_stock_managed'], $rows[0]['is_stock_managed']);
        $this->assertFalse($rows[0]['available']);

        $this->assertSame(1, $rows[1]['in_stock']);
        $this->assertSame(2.0, $rows[1]['stock_qty']);
        $this->assertTrue($rows[1]['available']);
    }

    public function testStockIsFetchedOnceForAllParentsInBatch(): void
    {
        $parentOne = $this->createProductMock(905, 9905, Constant::CONFIGURABLE_TYPE, 'parent-one');
        $parentTwo = $this->createProductMock(906, 9906, Constant::GROUPED_TYPE, 'parent-two');
        $childOne = $this->createChildProductMock(98, 9098, 'child-one', true, []);
        $childTwo = $this->createChildProductMock(99, 9099, 'child-two', true, []);

        $this->parentVariantResolverMock->method('getChildProducts')
            ->willReturnCallback(function ($parent) use ($parentOne, $childOne, $childTwo) {
                return $parent === $parentOne ? [$childOne] : [$childTwo];
            });
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);

        $this->stockProviderMock->expects($this->once())
            ->method('getStock')
            ->with([98, 99])
            ->willReturn([
                98 => ['qty' => 1.0, 'in_stock' => true, 'is_stock_managed' => true],
                99 => ['qty' => 0.0, 'in_stock' => false, 'is_stock_managed' => true],
            ]);

        $result = $this->provider->getData(
            [['product_model' => $parentOne], ['product_model' => $parentTwo], ['product_model' => $parentOne]],
            $this->createSpecificationMock([], [], 200)
        );

        $this->assertTrue($result[0][VariantAdditionalDataProvider::FIELD_KEY][0]['available']);
        $this->assertFalse($result[1][VariantAdditionalDataProvider::FIELD_KEY][0]['available']);
    }

    public function testStockLookupOnlyCoversVariantsWithinLimit(): void
    {
        $parentProductMock = $this->createProductMock(907, 9907, Constant::CONFIGURABLE_TYPE, 'parent-limit-stock');
        $childOne = $this->createChildProductMock(101, 10101, 'child-1', true, []);
        $childTwo = $this->createChildProductMock(102, 10102, 'child-2', true, []);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childOne, $childTwo]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);

        $this->stockProviderMock->expects($this->once())
            ->method('getStock')
            ->with([101])
            ->willReturn([]);

        $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock([], [], 1)
        );
    }

    public function testMsiFlagFromSpecificationIsPassedToStockResolver(): void
    {
        $parentProductMock = $this->createProductMock(908, 9908, Constant::CONFIGURABLE_TYPE, 'parent-msi');
        $childMock = $this->createChildProductMock(103, 10103, 'child-msi', true, []);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childMock]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);

        $resolverMock = $this->createMock(StockResolverInterface::class);
        $resolverMock->expects($this->once())
            ->method('resolve')
            ->with(true)
            ->willReturn($this->stockProviderMock);
        $provider = new VariantAdditionalDataProvider(
            $this->parentVariantResolverMock,
            $this->metadataPoolMock,
            $this->loggerMock,
            $resolverMock
        );

        $specificationMock = $this->createSpecificationMock([], [], 200);
        $specificationMock->method('getIsMsiEnabled')->willReturn(true);

        $provider->getData([['product_model' => $parentProductMock]], $specificationMock);
    }

    public function testStockLookupFailureFallsBackToModelValuesAndLogs(): void
    {
        $parentProductMock = $this->createProductMock(909, 9909, Constant::CONFIGURABLE_TYPE, 'parent-fail');
        $childMock = $this->createChildProductMock(104, 10104, 'child-fail', true, ['in_stock' => null]);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childMock]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->stockProviderMock->method('getStock')->willThrowException(new \RuntimeException('stock down'));

        $this->loggerMock->expects($this->once())
            ->method('error')
            ->with('[VariantAdditionalDataProvider] Failed to load variant stock data', $this->anything());

        $result = $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock([], ['in_stock'], 200)
        );
        $row = $result[0][VariantAdditionalDataProvider::FIELD_KEY][0];

        $this->assertTrue($row['available']);
        $this->assertNull($row['in_stock']);
    }

    public function testVariantWithoutStockDataFallsBackToIsAvailable(): void
    {
        $parentProductMock = $this->createProductMock(910, 9910, Constant::CONFIGURABLE_TYPE, 'parent-missing');
        $childMock = $this->createChildProductMock(105, 10105, 'child-missing', false, []);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childMock]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->stockProviderMock->method('getStock')->willReturn([]);

        $result = $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock([], [], 200)
        );

        $this->assertFalse($result[0][VariantAdditionalDataProvider::FIELD_KEY][0]['available']);
    }

    public function testNonStockAdditionalFieldsStillReadFromChildModel(): void
    {
        $parentProductMock = $this->createProductMock(911, 9911, Constant::CONFIGURABLE_TYPE, 'parent-mixed');
        $childMock = $this->createChildProductMock(106, 10106, 'child-mixed', true, ['color_code' => 'RED']);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childMock]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->stockProviderMock->method('getStock')->willReturn([
            106 => ['qty' => 3.0, 'in_stock' => true, 'is_stock_managed' => true],
        ]);

        $result = $this->provider->getData(
            [['product_model' => $parentProductMock]],
            $this->createSpecificationMock([], ['color_code', 'in_stock'], 200)
        );
        $row = $result[0][VariantAdditionalDataProvider::FIELD_KEY][0];

        $this->assertSame('RED', $row['color_code']);
        $this->assertSame(1, $row['in_stock']);
    }

    public function testResetClearsVariantStockData(): void
    {
        $parentProductMock = $this->createProductMock(912, 9912, Constant::CONFIGURABLE_TYPE, 'parent-reset');
        $childMock = $this->createChildProductMock(107, 10107, 'child-reset', true, []);

        $this->parentVariantResolverMock->method('getChildProducts')->willReturn([$childMock]);
        $this->parentVariantResolverMock->method('getVariantOptions')->willReturn([]);
        $this->stockProviderMock->expects($this->exactly(2))
            ->method('getStock')
            ->willReturnOnConsecutiveCalls(
                [107 => ['qty' => 1.0, 'in_stock' => true, 'is_stock_managed' => true]],
                [107 => ['qty' => 0.0, 'in_stock' => false, 'is_stock_managed' => true]]
            );

        $specificationMock = $this->createSpecificationMock([], [], 200);
        $first = $this->provider->getData([['product_model' => $parentProductMock]], $specificationMock);
        $this->provider->reset();
        $second = $this->provider->getData([['product_model' => $parentProductMock]], $specificationMock);

        $this->assertTrue($first[0][VariantAdditionalDataProvider::FIELD_KEY][0]['available']);
        $this->assertFalse($second[0][VariantAdditionalDataProvider::FIELD_KEY][0]['available']);
    }

    /**
     * @param array $ignoreFields
     * @param array $additionalFields
     * @param int|null $variantLimit
     * @return FeedSpecificationInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createSpecificationMock(
        array $ignoreFields,
        array $additionalFields,
        ?int  $variantLimit
    )
    {
        $specificationMock = $this->createMock(FeedSpecificationInterface::class);

        $specificationMock->method('getIgnoreFields')
            ->willReturn($ignoreFields);

        $specificationMock->method('getVariantAdditionalFields')
            ->willReturn($additionalFields);

        $specificationMock->method('getVariantAdditionalDataLimit')
            ->willReturn($variantLimit);

        return $specificationMock;
    }

    /**
     * @param int $id
     * @param int|null $rowId
     * @param string $typeId
     * @param string $sku
     * @return Product|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createProductMock(
        int    $id,
               $rowId,
        string $typeId,
        string $sku
    )
    {
        $productMock = $this->createMock(Product::class);

        $productMock->method('getId')
            ->willReturn($id);

        $productMock->method('getTypeId')
            ->willReturn($typeId);

        $productMock->method('getSku')
            ->willReturn($sku);

        $productMock->method('getData')
            ->willReturnCallback(function ($field) use ($rowId) {
                if ($field === 'row_id') {
                    return $rowId;
                }

                return null;
            });

        return $productMock;
    }

    /**
     * @param int $id
     * @param int|null $rowId
     * @param string $sku
     * @param bool $available
     * @param array $data
     * @param int $status
     * @return Product|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createChildProductMock(
        int    $id,
               $rowId,
        string $sku,
        bool   $available,
        array  $data,
        int    $status = Status::STATUS_ENABLED
    )
    {
        $productMock = $this->createMock(Product::class);

        $productMock->method('getStatus')
            ->willReturn($status);

        $productMock->method('getId')
            ->willReturn($id);

        $productMock->method('getSku')
            ->willReturn($sku);

        $productMock->method('isAvailable')
            ->willReturn($available);

        $productMock->method('getData')
            ->willReturnCallback(function ($field) use ($rowId, $data) {
                if ($field === 'row_id') {
                    return $rowId;
                }

                return $data[$field] ?? null;
            });

        return $productMock;
    }
}
