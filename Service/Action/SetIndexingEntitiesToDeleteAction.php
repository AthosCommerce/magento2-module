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

namespace AthosCommerce\Feed\Service\Action;

use AthosCommerce\Feed\Model\IndexingEntity;
use AthosCommerce\Feed\Api\IndexingEntityRepositoryInterface;
use AthosCommerce\Feed\Model\Source\Actions;
use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\FilterBuilderFactory;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\Search\FilterGroupBuilderFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use AthosCommerce\Feed\Service\Action\SetIndexingEntitiesToDeleteActionInterface;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\ResourceModel\IndexingEntity as IndexingEntityResource;

class SetIndexingEntitiesToDeleteAction implements SetIndexingEntitiesToDeleteActionInterface
{
    /**
     * @var IndexingEntityRepositoryInterface
     */
    private $indexingEntityRepository;
    /**
     * @var SearchCriteriaBuilderFactory
     */
    private $searchCriteriaBuilderFactory;
    /**
     * @var FilterBuilderFactory
     */
    private $filterBuilderFactory;
    /**
     * @var FilterGroupBuilderFactory
     */
    private $filterGroupBuilderFactory;
    /**
     * @var AthosCommerceLogger
     */
    private $logger;
    /**
     * @var IndexingEntityResource
     */
    private $indexingEntityResource;

    /**
     * @param IndexingEntityRepositoryInterface $indexingEntityRepository
     * @param SearchCriteriaBuilderFactory $searchCriteriaBuilderFactory
     * @param FilterBuilderFactory $filterBuilderFactory
     * @param FilterGroupBuilderFactory $filterGroupBuilderFactory
     * @param AthosCommerceLogger $logger
     * @param IndexingEntityResource $indexingEntityResource
     */
    public function __construct(
        IndexingEntityRepositoryInterface $indexingEntityRepository,
        SearchCriteriaBuilderFactory      $searchCriteriaBuilderFactory,
        FilterBuilderFactory              $filterBuilderFactory,
        FilterGroupBuilderFactory         $filterGroupBuilderFactory,
        AthosCommerceLogger               $logger,
        IndexingEntityResource            $indexingEntityResource
    )
    {
        $this->indexingEntityResource = $indexingEntityResource;
        $this->searchCriteriaBuilderFactory = $searchCriteriaBuilderFactory;
        $this->indexingEntityRepository = $indexingEntityRepository;
        $this->filterBuilderFactory = $filterBuilderFactory;
        $this->filterGroupBuilderFactory = $filterGroupBuilderFactory;
        $this->logger = $logger;
    }

    /**
     * @param array $entityIds
    * @param array $siteIds
    *
    * @return void
    */
    public function execute(array $entityIds, array $siteIds = []): void
    {
       $indexingEntities = $this->getIndexingEntities(iterator_to_array($entityIds), $siteIds);
       $indexingEntityIds = [];
       // Never sent: nothing to delete remotely, the row is simply parked. Sent before: queue a Delete.
       $neverSentIds = [];
       $toDeleteIds = [];
       foreach ($indexingEntities as $indexingEntity) {
           $indexingEntityIds[] = $indexingEntity->getId();
           if ($indexingEntity->getLastAction() === Actions::NO_ACTION) {
               // Rows already parked are left untouched, as a model save of unchanged data did.
               if ($indexingEntity->getNextAction() !== Actions::NO_ACTION || $indexingEntity->getIsIndexable()) {
                   $neverSentIds[] = (int)$indexingEntity->getId();
               }
           } elseif ($indexingEntity->getNextAction() !== Actions::DELETE) {
               $toDeleteIds[] = (int)$indexingEntity->getId();
           }
       }
       try {
           // One UPDATE per chunk and group instead of a save and reload per row.
           $this->indexingEntityResource->updateRows(
               $neverSentIds,
               [IndexingEntity::NEXT_ACTION => Actions::NO_ACTION, IndexingEntity::IS_INDEXABLE => 0]
           );
           $this->indexingEntityResource->updateRows(
               $toDeleteIds,
               [IndexingEntity::NEXT_ACTION => Actions::DELETE]
           );
        } catch (\Exception $exception) {
            $this->logger->error(
                'Method: {method} - Error: {exception}',
                [
                    'method' => __METHOD__,
                    'exception' => $exception->getMessage(),
                    'indexingEntityIds' => $indexingEntityIds,
                ],
            );
        }
        $this->logger->debug(
            'Indexing Entities Set to Delete',
            [
                'entityIds' => $entityIds,
                'indexingEntityIds' => $indexingEntityIds,
                'siteIds' => $siteIds,
            ],
        );
        foreach ($indexingEntities as $indexingEntity) {
            if (method_exists($indexingEntity, 'clearInstance')) {
                $indexingEntity->clearInstance();
            }
        }
        unset($indexingEntities);
    }

    /**
     * @param array $entityIds
    * @param array $siteIds
    *
    * @return array
    */
    private function getIndexingEntities(array $entityIds, array $siteIds = []): array
    {
       $indexingEntities = [];
       $entityIds = array_filter($entityIds);
       $siteIds = array_values(array_unique(array_filter($siteIds)));

       if (!empty($entityIds)) {
            /** @var SearchCriteriaBuilder $searchCriteriaBuilder */
            $searchCriteriaBuilder = $this->searchCriteriaBuilderFactory->create();
            /** @var FilterBuilder $filterBuilder */
            $filterBuilder = $this->filterBuilderFactory->create();
            /** @var FilterGroupBuilder $filterGroupBuilder */
            $filterGroupBuilder = $this->filterGroupBuilderFactory->create();

            $targetIdFilter = $filterBuilder
                ->setField(IndexingEntity::TARGET_ID)
                ->setConditionType('in')
                ->setValue($entityIds)
                ->create();

            $targetParentIdFilter = $filterBuilder
                ->setField(IndexingEntity::TARGET_PARENT_ID)
                ->setConditionType('in')
                ->setValue($entityIds)
                ->create();

            /**
             * @var FilterGroup $filterGroup
             */
            $filterGroup = $filterGroupBuilder->addFilter($targetIdFilter)
                ->addFilter($targetParentIdFilter)
                ->create();

            $searchCriteriaBuilder->setFilterGroups([$filterGroup]);

            if (!empty($siteIds)) {
                $searchCriteriaBuilder->addFilter(
                    IndexingEntity::SITE_ID,
                    $siteIds,
                    'in'
                );
            }

            $searchCriteria = $searchCriteriaBuilder->create();

            $searchResult = $this->indexingEntityRepository->getList($searchCriteria);
            $indexingEntities = $searchResult->getItems();
        }

        return $indexingEntities;
    }
}
