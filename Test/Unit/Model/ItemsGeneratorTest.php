<?php
/**
 * Copyright (C) 2025 AthosCommerce <https://athoscommerce.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 */

declare(strict_types=1);

namespace AthosCommerce\Feed\Test\Unit\Model;

use AthosCommerce\Feed\Api\Data\FeedSpecificationInterface;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\Feed\DataProvider\Context\ParentRelationsContext;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\ParentVariantResolver;
use AthosCommerce\Feed\Model\Feed\DataProviderInterface;
use AthosCommerce\Feed\Model\Feed\DataProviderPool;
use AthosCommerce\Feed\Model\Feed\Filter\FeedItemFilterPool;
use AthosCommerce\Feed\Model\Feed\ProductTypeIdInterface;
use AthosCommerce\Feed\Model\Feed\Resolver\RowResolverPool;
use AthosCommerce\Feed\Model\Feed\SystemFieldsList;
use AthosCommerce\Feed\Model\ItemsGenerator;
use Magento\Framework\EntityManager\MetadataPool;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ItemsGeneratorTest extends TestCase
{
    /**
     * @var DataProviderPool|MockObject
     */
    private $dataProviderPoolMock;

    /**
     * @var ParentVariantResolver|MockObject
     */
    private $parentVariantResolverMock;

    /**
     * @var ItemsGenerator
     */
    private $itemsGenerator;

    protected function setUp(): void
    {
        $this->dataProviderPoolMock = $this->createMock(DataProviderPool::class);
        $this->parentVariantResolverMock = $this->createMock(ParentVariantResolver::class);

        $this->itemsGenerator = new ItemsGenerator(
            $this->dataProviderPoolMock,
            $this->createMock(SystemFieldsList::class),
            $this->createMock(MetadataPool::class),
            $this->createMock(ParentRelationsContext::class),
            $this->createMock(ProductTypeIdInterface::class),
            $this->createMock(FeedItemFilterPool::class),
            $this->createMock(RowResolverPool::class),
            $this->createMock(AthosCommerceLogger::class),
            $this->parentVariantResolverMock
        );
    }

    public function testResetDataProvidersResetsProvidersAndResolverCache(): void
    {
        $providerMock = $this->createMock(DataProviderInterface::class);
        $providerMock->expects($this->once())->method('reset');
        $this->dataProviderPoolMock->method('get')->willReturn([$providerMock]);
        $this->parentVariantResolverMock->expects($this->once())->method('reset');

        $this->itemsGenerator->resetDataProviders($this->createSpecificationMock(['__all_variants']));
    }

    public function testResolverCacheIsResetEvenWhenNoProviderIsActive(): void
    {
        // e.g. __all_variants and __variant_additional_data both ignored: their providers are not in the pool
        $this->dataProviderPoolMock->method('get')->willReturn([]);
        $this->parentVariantResolverMock->expects($this->once())->method('reset');

        $this->itemsGenerator->resetDataProviders(
            $this->createSpecificationMock(['__all_variants', '__variant_additional_data'])
        );
    }

    public function testResetAfterFetchItemsKeepsResolverCacheForTheRun(): void
    {
        $providerMock = $this->createMock(DataProviderInterface::class);
        $providerMock->expects($this->once())->method('resetAfterFetchItems');
        $this->dataProviderPoolMock->method('get')->willReturn([$providerMock]);
        $this->parentVariantResolverMock->expects($this->never())->method('reset');

        $this->itemsGenerator->resetDataProvidersAfterFetchItems($this->createSpecificationMock([]));
    }

    /**
     * @param array $ignoreFields
     * @return FeedSpecificationInterface|MockObject
     */
    private function createSpecificationMock(array $ignoreFields)
    {
        $specificationMock = $this->createMock(FeedSpecificationInterface::class);
        $specificationMock->method('getIgnoreFields')->willReturn($ignoreFields);

        return $specificationMock;
    }
}
