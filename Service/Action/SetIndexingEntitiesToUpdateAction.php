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

use AthosCommerce\Feed\Api\IndexingEntityRepositoryInterface;
use AthosCommerce\Feed\Model\IndexingEntity;
use AthosCommerce\Feed\Model\Source\Actions;
use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\FilterBuilderFactory;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\Search\FilterGroupBuilderFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\ResourceModel\IndexingEntity as IndexingEntityResource;

class SetIndexingEntitiesToUpdateAction implements SetIndexingEntitiesToUpdateActionInterface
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
        $this->searchCriteriaBuilderFactory = $searchCriteriaBuilderFactory;
        $this->indexingEntityRepository = $indexingEntityRepository;
        $this->filterBuilderFactory = $filterBuilderFactory;
        $this->filterGroupBuilderFactory = $filterGroupBuilderFactory;
        $this->logger = $logger;
        $this->indexingEntityResource = $indexingEntityResource;
    }

    /**
     * @param array $entityIds
     * @param bool $forceIndexable
    * @param array $siteIds
    * @return void
    */
    public function execute(array $entityIds, bool $forceIndexable = false, array $siteIds = []): void
    {
       $indexingEntities = $this->getIndexingEntities(iterator_to_array($entityIds), $siteIds);
       $indexingEntityIds = [];
       $nonIndexableEntityIds = [];
       $changedEntityIds = [];
       foreach ($indexingEntities as $indexingEntity) {
           if (!$indexingEntity->getIsIndexable() && !$forceIndexable) {
               $nonIndexableEntityIds[] = $indexingEntity->getId();
               continue;
           }
           $indexingEntityIds[] = $indexingEntity->getId();
           // Rows already queued are left untouched, as a model save of unchanged data did.
           if ($indexingEntity->getNextAction() !== Actions::UPSERT
               || ($forceIndexable && !$indexingEntity->getIsIndexable())
           ) {
               $changedEntityIds[] = (int)$indexingEntity->getId();
           }
       }
       try {
           $data = [IndexingEntity::NEXT_ACTION => Actions::UPSERT];
           if ($forceIndexable) {
               $data[IndexingEntity::IS_INDEXABLE] = 1;
           }
           // One UPDATE per chunk instead of a save and reload per row.
           $this->indexingEntityResource->updateRows($changedEntityIds, $data);
        } catch (\Exception $exception) {
            $this->logger->error(
                'Method: {method} - Error: {exception}',
                [
                    'method' => __METHOD__,
                    'exception' => $exception->getMessage(),
                    'indexingEntityIds' => $indexingEntityIds
                ],
            );
        }
        $this->logger->debug(
            'Indexing Entities Set to Update',
            [
                'entityIds' => $entityIds,
                'indexingEntityIds' => $indexingEntityIds,
                'nonIndexableEntityIds' => $nonIndexableEntityIds,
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
