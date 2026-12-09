<?php
/**
 * Copyright (C) 2025 AthosCommerce <https://athoscommerce.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace AthosCommerce\Feed\Model;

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
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\EntityManager\MetadataPool;

class ItemsGenerator
{
    /**
     * @var DataProviderPool
     */
    private $dataProviderPool;
    /**
     * @var SystemFieldsList
     */
    private $systemFieldsList;
    /**
     * @var MetadataPool
     */
    private $metadataPool;
    /**
     * @var ParentRelationsContext
     */
    private $parentRelationsContext;
    /**
     * @var ProductTypeIdInterface
     */
    private $productTypeId;
    /**
     * @var FeedItemFilterPool
     */
    private $feedItemFilterPool;
    /**
     * @var RowResolverPool
     */
    private $rowResolverPool;
    /**
     * @var AthosCommerceLogger
     */
    private $logger;

    /**
     * @var ParentVariantResolver
     */
    private $parentVariantResolver;

    /**
     * @param DataProviderPool $dataProviderPool
     * @param SystemFieldsList $systemFieldsList
     * @param MetadataPool $metadataPool
     * @param ParentRelationsContext $parentRelationsContext
     * @param ProductTypeIdInterface $productTypeId
     * @param FeedItemFilterPool $feedItemFilterPool
     * @param RowResolverPool $rowResolverPool
     * @param AthosCommerceLogger $logger
     * @param ParentVariantResolver $parentVariantResolver
     */
    public function __construct(
        DataProviderPool       $dataProviderPool,
        SystemFieldsList       $systemFieldsList,
        MetadataPool           $metadataPool,
        ParentRelationsContext $parentRelationsContext,
        ProductTypeIdInterface $productTypeId,
        FeedItemFilterPool     $feedItemFilterPool,
        RowResolverPool        $rowResolverPool,
        AthosCommerceLogger    $logger,
        ParentVariantResolver  $parentVariantResolver
    ) {
        $this->dataProviderPool = $dataProviderPool;
        $this->systemFieldsList = $systemFieldsList;
        $this->metadataPool = $metadataPool;
        $this->parentRelationsContext = $parentRelationsContext;
        $this->productTypeId = $productTypeId;
        $this->feedItemFilterPool = $feedItemFilterPool;
        $this->rowResolverPool = $rowResolverPool;
        $this->logger = $logger;
        $this->parentVariantResolver = $parentVariantResolver;
    }

    /**
     * @param array $items
     * @param FeedSpecificationInterface $feedSpecification
     *
     * @return array
     */
    public function generate(
        array                      $items,
        FeedSpecificationInterface $feedSpecification
    ): array {
        if (empty($items)) {
            return [];
        }
        $childIds = [];
        $childTypeIds = $this->productTypeId->getChildTypeIdsList();
        foreach ($items as $item) {
            if (in_array($item->getTypeId(), $childTypeIds, true)) {
                $childIds[] = (int)$item->getId();
            }
        }
        if (!empty($childIds)) {
            $this->logger->info("Found " . count($childIds) . " items in child items");
            $this->parentRelationsContext->buildContext($childIds, $feedSpecification);
            $this->logger->debug(
                "[ItemsGenerator] ChildItems",
                ['childIdsChunk' => array_chunk($childIds, 100, true)]
            );
        }

        $items = $this->feedItemFilterPool->filterEntities(
            $items,
            $feedSpecification
        );

        $data = [];
        foreach ($items as $index => $item) {
            if ($this->feedItemFilterPool->shouldExcludeEntity($item, $feedSpecification)) {
                continue;
            }

            $data[$index] = [
                'entity_id' => $item->getEntityId(),
                'product_model' => $item,
            ];
        }

        $this->systemFieldsList->add('product_model');
        $ignoreFields = array_merge(
            $feedSpecification->getIgnoreFields(),
            $feedSpecification->getAdditionalIgnoreFieldsByMode()
        );
        $dataProviders = $this->dataProviderPool->get($ignoreFields);
        $this->logger->debug("Found " . count($dataProviders) . " data providers for feed specification",
            ['dataProviders' => array_keys($dataProviders)]
        );
        foreach ($dataProviders as $dataProvider) {
            $this->logger->debug("[DataProviderName]: " . get_class($dataProvider));
            $data = $dataProvider->getData($data, $feedSpecification);
        }

        $data = $this->feedItemFilterPool->filterRows(
            $data,
            $feedSpecification
        );

        $data = $this->rowResolverPool->process($data, $feedSpecification);

        /**
         * Apply row-level filters after all data providers have added their data,
         * so that filters can take into account all the data when deciding whether to exclude a row or not
         */
        foreach ($data as $index => $row) {
            $productModel = $row['product_model'] ?? null;
            if (!$productModel) {
                continue;
            }

            if ($this->feedItemFilterPool->shouldExcludeRow($row, $feedSpecification)) {
                unset($data[$index]);
            }
        }

        $systemFields = $this->systemFieldsList->get();
        foreach ($data as &$row) {
            foreach ($systemFields as $field) {
                unset($row[$field]);
            }
        }
        $this->parentRelationsContext->reset();

        return $data;
    }

    /**
     * @param FeedSpecificationInterface $feedSpecification
     */
    public function resetDataProvidersAfterFetchItems(
        FeedSpecificationInterface $feedSpecification
    ): void {
        $dataProviders = $this->getDataProviders($feedSpecification);
        foreach ($dataProviders as $dataProvider) {
            $dataProvider->resetAfterFetchItems();
        }
    }

    /**
     * @param FeedSpecificationInterface $feedSpecification
     */
    public function resetDataProviders(
        FeedSpecificationInterface $feedSpecification
    ): void {
        $dataProviders = $this->getDataProviders($feedSpecification);
        foreach ($dataProviders as $dataProvider) {
            $dataProvider->reset();
        }
        // Shared by several data providers; cleared here because providers for ignored fields are not reset.
        $this->parentVariantResolver->reset();
    }

    /**
     * @param FeedSpecificationInterface $feedSpecification
     *
     * @return DataProviderInterface[]
     */
    private function getDataProviders(
        FeedSpecificationInterface $feedSpecification
    ): array {
        return $this->dataProviderPool->get(
            $feedSpecification->getIgnoreFields()
        );
    }

    /**
     * @return string
     * @throws \Exception
     */
    public function getLinkField(): string
    {
        return $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
    }
}
