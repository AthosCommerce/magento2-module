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

namespace AthosCommerce\Feed\Model;

use AthosCommerce\Feed\Api\Data\FeedSpecificationInterface;
use AthosCommerce\Feed\Api\EntityDiscoveryInterface;
use AthosCommerce\Feed\Helper\Constants;
use AthosCommerce\Feed\Model\Api\MagentoEntityInterface;
use AthosCommerce\Feed\Model\Api\MagentoEntityInterfaceFactory;
use AthosCommerce\Feed\Model\Config as ConfigModel;
use AthosCommerce\Feed\Model\CollectionProcessor;
use AthosCommerce\Feed\Model\Feed\ContextManagerInterface;
use AthosCommerce\Feed\Model\Feed\SpecificationBuilderInterface;
use AthosCommerce\Feed\Service\Action\AddIndexingEntitiesActionInterface;
use AthosCommerce\Feed\Service\Action\SetIndexingEntitiesToDeleteActionInterface;
use AthosCommerce\Feed\Service\Action\SetIndexingEntitiesToUpdateActionInterface;
use AthosCommerce\Feed\Service\Action\SyncSiteAssignmentAction;
use AthosCommerce\Feed\Service\Provider\LiveIndexingSiteProvider;
use AthosCommerce\Feed\Model\LiveIndexing\StoreLock;
use AthosCommerce\Feed\Exception\LiveIndexingStoresFailedException;
use AthosCommerce\Feed\Service\Provider\Api\IndexingEntityProviderInterface;
use AthosCommerce\Feed\Service\Provider\MagentoEntityProvider;
use Exception;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\RelationsProvider as ProductRelationsProvider;

class EntityDiscovery implements EntityDiscoveryInterface
{
    private array $childParentCache = [];

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;
    /**
     * @var ConfigModel
     */
    private $configModel;
    /**
     * @var AthosCommerceLogger
     */
    private $logger;
    /**
     * @var AddIndexingEntitiesActionInterface
     */
    private $addIndexingEntitiesAction;
    /**
     * @var MagentoEntityInterface
     */
    private $magentoEntityInterfaceFactory;
    /**
     * @var CollectionProcessor
     */
    private $collectionProcessor;
    /**
     * @var SpecificationBuilderInterface
     */
    private $specificationBuilder;
    /**
     * @var ContextManagerInterface
     */
    private $contextManager;
    /**
     * @var LiveIndexingSiteProvider
     */
    private $siteProvider;
    /**
     * @var SyncSiteAssignmentAction
     */
    private $syncSiteAssignmentAction;
    /**
     * @var StoreLock
     */
    private $storeLock;
    /**
     * @var SerializerInterface
     */
    private $serializer;
    /**
     * @var ProductRelationsProvider
     */
    private $productRelationProvider;
    /**
     * @var MagentoEntityProvider
     */
    private $magentoEntityProvider;
    /**
     * @var IndexingEntityProviderInterface
     */
    private $indexingEntityProvider;

    /**
     * @var \Magento\Framework\App\ResourceConnection
     */
    private $resource;
    private $connection;
    /**
     * @var SetIndexingEntitiesToDeleteActionInterface
     */
    private $setIndexingEntitiesToDeleteAction;
    /**
     * @var SetIndexingEntitiesToUpdateActionInterface
     */
    private $setIndexingEntitiesToUpdateAction;

    /**
     * @param StoreManagerInterface $storeManager
     * @param Config $configModel
     * @param AthosCommerceLogger $logger
     * @param AddIndexingEntitiesActionInterface $addIndexingEntitiesAction
     * @param MagentoEntityInterfaceFactory $magentoEntityInterfaceFactory
     * @param CollectionProcessor $collectionProcessor
     * @param SpecificationBuilderInterface $specificationBuilder
     * @param SerializerInterface $serializer
     * @param ContextManagerInterface $contextManager
     * @param ProductRelationsProvider $productRelationProvider
     * @param MagentoEntityProvider $magentoEntityProvider
     * @param IndexingEntityProviderInterface $indexingEntityProvider
     * @param \Magento\Framework\App\ResourceConnection $resource
     * @param SetIndexingEntitiesToDeleteActionInterface $setIndexingEntitiesToDeleteAction
     * @param SetIndexingEntitiesToUpdateActionInterface $setIndexingEntitiesToUpdateAction
     * @param LiveIndexingSiteProvider $siteProvider
     * @param SyncSiteAssignmentAction $syncSiteAssignmentAction
     * @param StoreLock $storeLock
     */
    public function __construct(
        StoreManagerInterface                      $storeManager,
        ConfigModel                                $configModel,
        AthosCommerceLogger                        $logger,
        AddIndexingEntitiesActionInterface         $addIndexingEntitiesAction,
        MagentoEntityInterfaceFactory              $magentoEntityInterfaceFactory,
        CollectionProcessor                        $collectionProcessor,
        SpecificationBuilderInterface              $specificationBuilder,
        SerializerInterface                        $serializer,
        ContextManagerInterface                    $contextManager,
        ProductRelationsProvider                   $productRelationProvider,
        MagentoEntityProvider                      $magentoEntityProvider,
        IndexingEntityProviderInterface            $indexingEntityProvider,
        \Magento\Framework\App\ResourceConnection  $resource,
        SetIndexingEntitiesToDeleteActionInterface $setIndexingEntitiesToDeleteAction,
        SetIndexingEntitiesToUpdateActionInterface $setIndexingEntitiesToUpdateAction,
        LiveIndexingSiteProvider                   $siteProvider,
        SyncSiteAssignmentAction                   $syncSiteAssignmentAction,
        StoreLock                                  $storeLock
    )
    {
        $this->storeManager = $storeManager;
        $this->configModel = $configModel;
        $this->logger = $logger;
        $this->addIndexingEntitiesAction = $addIndexingEntitiesAction;
        $this->magentoEntityInterfaceFactory = $magentoEntityInterfaceFactory;
        $this->collectionProcessor = $collectionProcessor;
        $this->specificationBuilder = $specificationBuilder;
        $this->serializer = $serializer;
        $this->contextManager = $contextManager;
        $this->productRelationProvider = $productRelationProvider;
        $this->magentoEntityProvider = $magentoEntityProvider;
        $this->indexingEntityProvider = $indexingEntityProvider;
        $this->resource = $resource;
        $this->connection = $resource->getConnection();
        $this->setIndexingEntitiesToDeleteAction = $setIndexingEntitiesToDeleteAction;
        $this->setIndexingEntitiesToUpdateAction = $setIndexingEntitiesToUpdateAction;
        $this->siteProvider = $siteProvider;
        $this->syncSiteAssignmentAction = $syncSiteAssignmentAction;
        $this->storeLock = $storeLock;
    }

    /**
     * @param array|null $storeCodes
     * @return array
     */
    public function execute(?array $storeCodes = null): array
    {
        $response = [];
        $failures = [];
        $firstFailure = null;
        foreach ($this->resolveStores($storeCodes) as $store) {

            $storeId = (int)$store->getId();
            $storeCode = $store->getCode();

            $isValid = $this->validateLiveIndexingConfig($storeId);
            $siteId = trim((string)$this->configModel->getSiteIdByStoreId($storeId));
            if ($isValid === false) {
                $this->logger->info(
                    "[Discovery] Configuration incomplete for store: " . $storeCode,
                    [
                        'endpoint' => $this->configModel->getEndpointByStoreId($storeId),
                        'status' => $this->configModel->isLiveIndexingEnabled($storeId),
                        'siteId' => $siteId,
                    ]
                );
                continue;
            }

            $payload = $this->configModel->getPayloadByStoreId($storeId);
            if (!$payload) {
                $this->logger->info("[Discovery] Task Payload is not found for store: $storeId");
                continue;
            }
            if (is_string($payload)) {
                try {
                    $payload = $this->serializer->unserialize($payload);
                } catch (\Throwable $e) {
                    // A broken payload fails this store only; the other stores still run.
                    $this->logger->error("[Discovery] invalid task payload for $storeCode/$siteId: " . $e->getMessage());
                    $failures[$storeCode] = 'Invalid task payload: ' . $e->getMessage();
                    $firstFailure = $firstFailure ?? $e;
                    continue;
                }
            }

            if (!is_array($payload)) {
                $this->logger->info(
                    "Invalid Task Payload type found for store: " . $store->getCode(),
                    [
                        'payload_type' => gettype($payload),//phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                        'payload_value' => $payload
                    ]
                );
                continue;
            }

            // One discovery run per store at a time, whoever started it (cron worker or CLI).
            if (!$this->storeLock->acquire(StoreLock::TYPE_DISCOVERY, $storeCode)) {
                $this->logger->info("[Discovery] skipped for $storeCode/$siteId: already running");
                continue;
            }
            try {
                $feedSpecification = $this->buildFeedSpecification($payload, $storeCode);
                $this->contextManager->setContextFromSpecification($feedSpecification);

                $this->logger->info(
                    "[Discovery] started for $storeCode/$siteId"
                );

                $this->discoverDeletions($siteId, $storeCode);
                //TODO:: check with observer if updates are needed
                //$this->discoverUpdates($siteId, $storeCode);
                $this->discoverAdditions($siteId, $storeCode, $feedSpecification);

                $this->logger->info(
                    "[Discovery] finished for $storeCode/$siteId"
                );
            } catch (\Throwable $e) {
                $this->logger->error(
                    "[Discovery] error for $storeCode/$siteId: " . $e->getMessage()
                );
                // Keep going with the other stores; the run is reported as failed after the loop.
                $failures[$storeCode] = $e->getMessage();
                $firstFailure = $firstFailure ?? $e;
                continue;
            } finally {
                $this->contextManager->resetContext();
                $this->storeLock->release(StoreLock::TYPE_DISCOVERY, $storeCode);
            }
            $response[$storeId] = $storeCode;
        }
        if ($failures) {
            throw new LiveIndexingStoresFailedException('Discovery', $failures, $firstFailure);
        }

        return $response;
    }

    /**
     * @param array|null $storeCodes
     * @return \Generator
     */
    private function resolveStores(?array $storeCodes): \Generator
    {
        if ($storeCodes) {
            foreach ($storeCodes as $code) {
                try {
                    yield $this->storeManager->getStore($code);
                } catch (\Exception $e) {
                    $this->logger->warning("[Discovery] Invalid store code: {$code}");
                }
            }
            return;
        }

        foreach ($this->storeManager->getStores(false) as $store) {
            yield $store;
        }
    }

    /**
     * @param string $siteId
     * @return \Generator|int[]
     */
    public function getIndexedAthosIds(string $siteId): \Generator
    {
        $table = $this->resource->getTableName('athoscommerce_indexing_entity');
        $lastId = 0;

        do {
            $select = $this->connection->select()
                ->from($table, ['target_id'])
                ->where('target_entity_type = ?', Constants::PRODUCT_KEY)
                ->where('site_id = ?', $siteId)
                ->where('target_id > ?', $lastId)
                ->order('target_id ASC')
                ->limit(1000);

            $athosIds = $this->connection->fetchCol($select);
            if (!$athosIds) {
                break;
            }

            yield $athosIds;
            $lastId = (int)end($athosIds);

        } while (true);
    }

    /**
     * @param string $siteId
     * @param string $storeCode
     * @param FeedSpecificationInterface $feedSpecification
     * @return void
     */
    private function discoverAdditions(
        string $siteId,
        string $storeCode,
        FeedSpecificationInterface $feedSpecification
    ): void
    {
        foreach ($this->magentoEntityProvider->getMagentoEntityIds($feedSpecification) as $magentoIds) {
            if (!is_array($magentoIds)) {
                throw new \LogicException(
                    'Expected batch of Magento IDs, got single ID'
                );
            }
            $indexedIds = $this->getExistingIndexedIds($magentoIds, $siteId);
            $entityIdsToAdd = array_diff($magentoIds, $indexedIds);
            if (!$entityIdsToAdd) {
                $this->logger->info(
                    "[Discovery] No ids found for ADD $storeCode: "
                );
                continue;
            }
            $this->logger->info(
                sprintf('[Discovery] ADD %s: %d ids', $storeCode, count($entityIdsToAdd))
            );
            $this->logger->debug(
                "[Discovery] ADD $storeCode ids: " . implode(',', $entityIdsToAdd)
            );

            $this->saveIdsToAthosEntities($entityIdsToAdd, $siteId);
        }
    }

    /**
     * Returns IDs that already exist in athoscommerce_indexing_entity
     *
     * @param int[] $targetIds Magento product IDs
     * @param string $siteId
     * @return int[] existing indexed IDs
     */
    private function getExistingIndexedIds(
        array  $targetIds,
        string $siteId
    ): array
    {
        if (empty($targetIds)) {
            return [];
        }

        $table = $this->resource->getTableName('athoscommerce_indexing_entity');
        $existing = [];

        foreach (array_chunk($targetIds, 500) as $chunk) {

            $select = $this->connection->select()
                ->from($table, ['target_id'])
                ->where('target_entity_type = ?', Constants::PRODUCT_KEY)
                ->where('site_id = ?', $siteId)
                ->where('target_id IN (?)', $chunk);

            $rows = $this->connection->fetchCol($select);

            if ($rows) {
                // ensure ints, avoid duplicates
                foreach ($rows as $id) {
                    $existing[(int)$id] = (int)$id;
                }
            }
        }

        return array_values($existing);
    }

    /**
     * Ids of products that exist and, when websites are given, are assigned to one of them.
     *
     * @param int[] $ids
     * @param int[] $websiteIds when given, only products assigned to one of these websites count
     * @return int[] existing Magento Entity IDs
     */
    private function filterMagentoEntityIds(array $ids, array $websiteIds = []): array
    {
        if (!$ids) {
            return [];
        }

        $table = $this->resource->getTableName('catalog_product_entity');
        $existingEntityIds = [];
        $chunkIds = array_chunk($ids, 500);
        foreach ($chunkIds as $chunk) {
            $select = $this->connection->select()
                ->from(['e' => $table], ['entity_id'])
                ->where('e.entity_id IN (?)', $chunk);
            if ($websiteIds) {
                $select->join(
                    ['w' => $this->resource->getTableName('catalog_product_website')],
                    'w.product_id = e.entity_id',
                    []
                )
                    ->where('w.website_id IN (?)', $websiteIds)
                    ->distinct();
            }

            $existingEntityIds[] = $this->connection->fetchCol($select);
        }

        return array_map('intval', array_merge([], ...$existingEntityIds));
    }

    /**
     * @param string $siteId
     * @param string $storeCode
     * @return void
     */
    private function discoverDeletions(string $siteId, string $storeCode): void
    {
        // Products deleted from Magento, or no longer assigned to any website of this site.
        $websiteIds = null;
        foreach ($this->getIndexedAthosIds($siteId) as $athosIndexedIds) {
            $websiteIds = $websiteIds ?? $this->siteProvider->getWebsiteIdsForSite($siteId);
            $athosIndexedIds = array_map('intval', $athosIndexedIds);
            $existingMagentoIds = $this->filterMagentoEntityIds($athosIndexedIds, $websiteIds);

            $idsToDelete = $this->syncSiteAssignmentAction->filterPendingDeletions(
                array_values(array_diff($athosIndexedIds, $existingMagentoIds)),
                $siteId
            );
            if (!$idsToDelete) {
                $this->logger->info(
                    "[Discovery] No ids found for DELETE $storeCode: "
                );
                continue;
            }

            $this->logger->info(
                sprintf('[Discovery] DELETE %s: %d ids', $storeCode, count($idsToDelete))
            );
            $this->logger->debug(
                "[Discovery] DELETE $storeCode ids: " . implode(',', $idsToDelete)
            );

            $this->setIndexingEntitiesToDeleteAction->execute($idsToDelete, [$siteId]);
        }
    }

    /**
     * @param string $siteId
     * @param string $storeCode
     * @return void
     */
    private function discoverUpdates(string $siteId, string $storeCode): void
    {
        $tableProduct = $this->resource->getTableName('catalog_product_entity');
        $tableIndex = $this->resource->getTableName('athoscommerce_indexing_entity');

        //TODO:: Check against entity_id vs row_id pending
        $select = $this->connection->select()
            ->from(['p' => $tableProduct], ['entity_id'])
            ->join(
                ['i' => $tableIndex],
                'i.target_id = p.entity_id AND i.site_id = ' . $this->connection->quote($siteId),
                []
            )
            ->where('i.target_entity_type = ?', Constants::PRODUCT_KEY)
            ->where('p.updated_at > i.last_action_timestamp');

        $idsUpdate = $this->connection->fetchCol($select);

        if ($idsUpdate) {
            $this->setIndexingEntitiesToUpdateAction->execute($idsUpdate);
            $this->logger->info(
                sprintf('[Discovery] UPDATE %s: %d ids', $storeCode, count($idsUpdate))
            );
            $this->logger->debug(
                "[Discovery] UPDATE $storeCode ids: " . implode(',', $idsUpdate)
            );
        } else {
            $this->logger->info(
                "[Discovery] No ids found for UPDATE $storeCode: "
            );
        }
    }

    /**
     * @param array $entityIds
     * @param string $siteId
     *
     * @return void
     */
    private function saveIdsToAthosEntities(
        array  $entityIds,
        string $siteId
    )
    {
        if (empty($entityIds)) {
            return;
        }

        $magentoEntities = [];
        $childToParentMap = [];
        foreach ($entityIds as $childId) {
            if (isset($this->childParentCache[$childId])) {
                $childToParentMap[$childId] = $this->childParentCache[$childId];
            }
        }

        $missingChildIds = array_diff($entityIds, array_keys($childToParentMap));
        if (!empty($missingChildIds)) {
            $configRelations = $this->productRelationProvider->getConfigurableRelationIds($missingChildIds);
            $groupedRelations = $this->productRelationProvider->getGroupRelationIds($missingChildIds);

            $relations = array_merge($configRelations, $groupedRelations);

            foreach ($relations as $relation) {
                $parentId = $this->resolveParentEntityId($relation);
                $childId = (int)$relation['product_id'];

                if ($parentId <= 0 || $childId <= 0) {
                    continue;
                }

                $childToParentMap[$childId] = $parentId;
                $this->childParentCache[$childId] = $parentId;
            }
        }

        foreach ($entityIds as $id) {
            $magentoEntities[$id] = $this->magentoEntityInterfaceFactory->create([
                'entityId' => $id,
                'entityParentId' => $childToParentMap[$id] ?? 0,
                'siteId' => $siteId,
                'isIndexable' => false, //will set to indexable false, so let's the observer do the rest
            ]);
        }
        $this->addIndexingEntitiesAction->execute(
            Constants::PRODUCT_KEY,
            $magentoEntities
        );
    }
    /**
     * @param int $storeId
     *
     * @return bool
     */
    private function validateLiveIndexingConfig(int $storeId): bool
    {
        return $this->configModel->getEndpointByStoreId($storeId)
            && $this->configModel->isLiveIndexingEnabled($storeId)
            && $this->configModel->getSiteIdByStoreId($storeId);
    }

    /**
     * @param array $payload
     * @param string $storeCode
     * @return FeedSpecificationInterface
     */
    private function buildFeedSpecification(array $payload, string $storeCode): FeedSpecificationInterface
    {
        $payload['store'] = $storeCode;
        $feedSpecification = $this->specificationBuilder->build($payload);
        $feedSpecification->setStoreCode($storeCode);

        return $feedSpecification;
    }

    /**
     * Configurable relation queries return both the parent entity_id and the link-field parent_id.
     * Discovery must persist the entity identifier so live indexing matches full-sync parent references.
     *
     * @param array $relation
     * @return int
     */
    private function resolveParentEntityId(array $relation): int
    {
        if (isset($relation['parent_entity_id'])) {
            return (int)$relation['parent_entity_id'];
        }
        if (isset($relation['entity_id'])) {
            return (int)$relation['entity_id'];
        }

        return (int)($relation['parent_id'] ?? 0);
    }
}
