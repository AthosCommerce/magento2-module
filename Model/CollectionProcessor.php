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
use AthosCommerce\Feed\Model\Feed\CollectionProviderInterface;
use AthosCommerce\Feed\Model\Feed\CollectionConfigInterface;
use AthosCommerce\Feed\Model\Feed\Collection\ProcessorPool;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\DB\Select;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;

class CollectionProcessor
{
    /**
     * @var CollectionProviderInterface
     */
    private $collectionProvider;
    /**
     * @var ProcessorPool
     */
    private $afterLoadProcessorPool;
    /**
     * @var CollectionConfigInterface
     */
    private $collectionConfig;
    /**
     * @var AthosCommerceLogger
     */
    private $logger;

    /**
     * @param CollectionProviderInterface $collectionProvider
     * @param ProcessorPool $afterLoadProcessorPool
     * @param CollectionConfigInterface $collectionConfig
     * @param AthosCommerceLogger $logger
     */
    public function __construct(
        CollectionProviderInterface $collectionProvider,
        ProcessorPool $afterLoadProcessorPool,
        CollectionConfigInterface $collectionConfig,
        AthosCommerceLogger $logger
    ) {
        $this->collectionProvider = $collectionProvider;
        $this->afterLoadProcessorPool = $afterLoadProcessorPool;
        $this->collectionConfig = $collectionConfig;
        $this->logger = $logger;
    }

    /**
     * Build the feed product collection.
     *
     * The feed is read page by page with LIMIT/OFFSET (GenerateFeed, and the
     * parallel feed module, which splits page numbers across worker processes).
     * That is only correct when every page query returns rows in the same total
     * order. Without an ORDER BY on a unique column MySQL may return rows in a
     * different order for each page query, especially with the price and stock
     * joins, and on large sets of rows that tie on any other sort key (e.g. a
     * bulk import with one created_at). Products then repeat across page
     * boundaries and others are never exported, while the row count still looks
     * right. Ordering by the unique e.entity_id makes the paging deterministic;
     * if anything else has added an ORDER BY, entity_id breaks the ties.
     *
     * @param FeedSpecificationInterface $feedSpecification
     *
     * @return Collection
     */
    public function getCollection(FeedSpecificationInterface $feedSpecification): Collection
    {
        $collection = $this->collectionProvider->getCollection($feedSpecification);
        $collection->getSelect()->order('e.entity_id ' . Select::SQL_ASC);
        $collection->setPageSize($this->collectionConfig->getPageSize());

        return $collection;
    }

    /**
     * @param Collection $collection
     * @param FeedSpecificationInterface $feedSpecification
     *
     * @return void
     */
    public function processAfterLoad(
        Collection $collection,
        FeedSpecificationInterface $feedSpecification
    ): void {
        foreach ($this->afterLoadProcessorPool->getAll() as $processor) {
            $processor->processAfterLoad($collection, $feedSpecification);
        }
    }

    /**
     * @param Collection $collection
     * @param FeedSpecificationInterface $feedSpecification
     *
     * @return void
     */
    public function processAfterFetchItems(
        Collection $collection,
        FeedSpecificationInterface $feedSpecification
    ): void {
        foreach ($this->afterLoadProcessorPool->getAll() as $processor) {
            $processor->processAfterFetchItems($collection, $feedSpecification);
        }
    }
}
