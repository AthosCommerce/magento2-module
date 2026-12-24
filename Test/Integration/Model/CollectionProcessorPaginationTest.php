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

namespace AthosCommerce\Feed\Test\Integration\Model;

use AthosCommerce\Feed\Api\Data\FeedSpecificationInterface;
use AthosCommerce\Feed\Model\CollectionProcessor;
use AthosCommerce\Feed\Model\Feed\CollectionProvider;
use AthosCommerce\Feed\Model\Feed\CollectionProviderInterface;
use AthosCommerce\Feed\Model\Feed\SpecificationBuilderInterface;
use AthosCommerce\Feed\Service\Provider\MagentoEntityProvider;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\ObjectManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Feed export and entity discovery must return every product exactly once, even when many
 * products share the value of another sort key.
 *
 * Customer case: a bulk import gave 7,322 products the same created_at. The export paged over a
 * query whose effective order was created_at, so MySQL returned the tied rows in a different order
 * for each LIMIT/OFFSET page: thousands of products were exported twice and others never.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoAppArea crontab
 */
class CollectionProcessorPaginationTest extends TestCase
{
    private const SKU_PREFIX = 'athos-tie-';
    private const PRODUCT_COUNT = 120;
    private const PAGE_SIZE = 7;
    private const SHARED_CREATED_AT = '2021-03-16 10:00:00';

    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var int[]
     */
    private $expectedIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->objectManager = Bootstrap::getObjectManager();
        $this->expectedIds = $this->createProductsWithSharedCreatedAt();
    }

    public function testPagedExportReturnsEveryProductOnceWhenSortKeyTies(): void
    {
        $collectionProcessor = $this->createCollectionProcessor();
        $specification = $this->buildSpecification();

        $collection = $collectionProcessor->getCollection($specification);
        $collection->setPageSize(self::PAGE_SIZE);
        $lastPage = $collection->getLastPageNumber();

        // Same loop as GenerateFeed: one collection, setCurPage + load + clear per page.
        $exportedIds = [];
        for ($page = 1; $page <= $lastPage; $page++) {
            $collection->setCurPage($page);
            $collection->load();
            foreach ($collection->getItems() as $product) {
                $exportedIds[] = (int)$product->getId();
            }
            $collection->clear();
        }

        $this->assertIdsExportedExactlyOnce($exportedIds);
    }

    public function testSelectEndsWithUniqueEntityIdOrder(): void
    {
        $collection = $this->createCollectionProcessor()->getCollection($this->buildSpecification());
        $orders = $collection->getSelect()->getPart(\Magento\Framework\DB\Select::ORDER);

        $this->assertNotEmpty($orders, 'Feed collection must have an ORDER BY');
        $last = end($orders);
        $this->assertSame(['e.entity_id', 'ASC'], $last, 'entity_id must break ties of any earlier sort');
    }

    public function testEntityDiscoveryBatchesReturnEveryProductOnce(): void
    {
        /** @var MagentoEntityProvider $entityProvider */
        $entityProvider = $this->objectManager->create(
            MagentoEntityProvider::class,
            ['collectionProcessor' => $this->createCollectionProcessor()]
        );

        $discoveredIds = [];
        foreach ($entityProvider->getMagentoEntityIds($this->buildSpecification(), self::PAGE_SIZE) as $batch) {
            $this->assertLessThanOrEqual(self::PAGE_SIZE, count($batch));
            foreach ($batch as $id) {
                $discoveredIds[] = (int)$id;
            }
        }

        $this->assertIdsExportedExactlyOnce($discoveredIds);
    }

    /**
     * @param int[] $ids
     * @return void
     */
    private function assertIdsExportedExactlyOnce(array $ids): void
    {
        $counts = array_count_values($ids);
        $duplicates = array_keys(array_filter($counts, static function (int $count): bool {
            return $count > 1;
        }));
        $missing = array_values(array_diff($this->expectedIds, array_keys($counts)));
        $unexpected = array_values(array_diff(array_keys($counts), $this->expectedIds));

        $this->assertSame([], $duplicates, 'Products exported more than once');
        $this->assertSame([], $missing, 'Products never exported');
        $this->assertSame([], $unexpected, 'Products outside the fixture were exported');
        $this->assertCount(self::PRODUCT_COUNT, $ids);
    }

    /**
     * Collection processor whose collection is limited to the fixture products and sorted by
     * created_at first, like a third-party modifier or a created_at index would do.
     *
     * @return CollectionProcessor
     */
    private function createCollectionProcessor(): CollectionProcessor
    {
        $innerProvider = $this->objectManager->get(CollectionProvider::class);
        $tieSortProvider = new class($innerProvider, self::SKU_PREFIX) implements CollectionProviderInterface {
            /**
             * @var CollectionProviderInterface
             */
            private $inner;

            /**
             * @var string
             */
            private $skuPrefix;

            /**
             * @param CollectionProviderInterface $inner
             * @param string $skuPrefix
             */
            public function __construct(CollectionProviderInterface $inner, string $skuPrefix)
            {
                $this->inner = $inner;
                $this->skuPrefix = $skuPrefix;
            }

            /**
             * @param FeedSpecificationInterface $specification
             * @return Collection
             */
            public function getCollection(FeedSpecificationInterface $specification): Collection
            {
                $collection = $this->inner->getCollection($specification);
                $collection->addAttributeToFilter('sku', ['like' => $this->skuPrefix . '%']);
                $collection->getSelect()->order('e.created_at ASC');

                return $collection;
            }
        };

        return $this->objectManager->create(
            CollectionProcessor::class,
            ['collectionProvider' => $tieSortProvider]
        );
    }

    /**
     * @return FeedSpecificationInterface
     */
    private function buildSpecification(): FeedSpecificationInterface
    {
        return $this->objectManager->get(SpecificationBuilderInterface::class)->build([]);
    }

    /**
     * @return int[]
     */
    private function createProductsWithSharedCreatedAt(): array
    {
        /** @var ProductRepositoryInterface $productRepository */
        $productRepository = $this->objectManager->get(ProductRepositoryInterface::class);
        /** @var ProductInterfaceFactory $productFactory */
        $productFactory = $this->objectManager->get(ProductInterfaceFactory::class);

        $ids = [];
        for ($i = 1; $i <= self::PRODUCT_COUNT; $i++) {
            /** @var ProductInterface $product */
            $product = $productFactory->create();
            $product->setTypeId(Type::TYPE_SIMPLE)
                ->setAttributeSetId(4)
                ->setWebsiteIds([1])
                ->setName('Athos tie product ' . $i)
                ->setSku(self::SKU_PREFIX . $i)
                ->setPrice(10 + $i)
                ->setVisibility(Visibility::VISIBILITY_BOTH)
                ->setStatus(Status::STATUS_ENABLED)
                ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
            $ids[] = (int)$productRepository->save($product)->getId();
        }

        $resource = $this->objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->update(
            $resource->getTableName('catalog_product_entity'),
            ['created_at' => self::SHARED_CREATED_AT],
            ['sku LIKE ?' => self::SKU_PREFIX . '%']
        );

        sort($ids);
        $this->reindex($ids);

        return $ids;
    }

    /**
     * The test runs inside a DB transaction, so save-time reindexing (run on commit) never happens.
     * The feed collection joins the price and stock indexes, so build them for the fixture.
     *
     * @param int[] $ids
     * @return void
     */
    private function reindex(array $ids): void
    {
        /** @var IndexerRegistry $indexerRegistry */
        $indexerRegistry = $this->objectManager->get(IndexerRegistry::class);
        foreach (['cataloginventory_stock', 'inventory', 'catalog_product_price'] as $indexerId) {
            try {
                $indexer = $indexerRegistry->get($indexerId);
            } catch (\InvalidArgumentException $e) {
                continue; // e.g. "inventory" when MSI is not installed
            }
            if ($indexerId === 'inventory') {
                // The MSI indexer's list reindex takes stock ids, not product ids.
                $indexer->reindexAll();
                continue;
            }
            $indexer->reindexList($ids);
        }
    }
}
