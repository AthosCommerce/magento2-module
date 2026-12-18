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
use AthosCommerce\Feed\Service\Action\AddIndexingEntitiesActionInterface;
use AthosCommerce\Feed\Api\Data\IndexingEntityInterface;
use AthosCommerce\Feed\Model\Api\MagentoEntityInterface;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\ResourceModel\IndexingEntity as IndexingEntityResource;
use AthosCommerce\Feed\Validator\IndexingEntityValidator;

class AddIndexingEntitiesAction implements AddIndexingEntitiesActionInterface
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
     * @var AthosCommerceLogger
     */
    private $logger;
    /**
     * @var IndexingEntityResource
     */
    private $indexingEntityResource;
    /**
     * @var IndexingEntityValidator
     */
    private $indexingEntityValidator;

    /**
     * @param IndexingEntityRepositoryInterface $indexingEntityRepository
     * @param SearchCriteriaBuilderFactory $searchCriteriaBuilderFactory
     * @param AthosCommerceLogger $logger
     * @param IndexingEntityResource $indexingEntityResource
     * @param IndexingEntityValidator $indexingEntityValidator
     */
    public function __construct(
        IndexingEntityRepositoryInterface $indexingEntityRepository,
        SearchCriteriaBuilderFactory      $searchCriteriaBuilderFactory,
        AthosCommerceLogger               $logger,
        IndexingEntityResource            $indexingEntityResource,
        IndexingEntityValidator           $indexingEntityValidator
    )
    {
        $this->searchCriteriaBuilderFactory = $searchCriteriaBuilderFactory;
        $this->indexingEntityRepository = $indexingEntityRepository;
        $this->logger = $logger;
        $this->indexingEntityResource = $indexingEntityResource;
        $this->indexingEntityValidator = $indexingEntityValidator;
    }

    /**
     * @param string $type
     * @param $magentoEntities
     *
     * @return void
     */
    public function execute(string $type, $magentoEntities): void
    {
        $magentoEntityIds = [];
        try {
            $rows = [];
            foreach ($magentoEntities as $magentoEntity) {
                $magentoEntityIds[] = $magentoEntity->getEntityId();

                $indexingEntity = $this->createIndexingEntity($type, $magentoEntity);
                if (!$this->indexingEntityValidator->isValid($indexingEntity)) {
                    $this->logger->error(
                        'Method: {method} - Invalid indexing entity: {messages}',
                        [
                            'method' => __METHOD__,
                            'messages' => implode('; ', $this->indexingEntityValidator->getMessages()),
                            'targetId' => $magentoEntity->getEntityId(),
                        ],
                    );
                    continue;
                }
                $rows[] = $this->toRow($indexingEntity, $magentoEntity->getEntityParentId());
                // Write each full chunk right away: only one chunk of rows is held in memory.
                if (count($rows) >= IndexingEntityResource::BULK_CHUNK_SIZE) {
                    $this->indexingEntityResource->insertRows($rows);
                    $rows = [];
                }
            }
            // Multi-row INSERT instead of a save and reload per row. A row that exists already
            // (e.g. added meanwhile by another process) is kept and no longer aborts the batch.
            $this->indexingEntityResource->insertRows($rows);
        } catch (\Exception $exception) {
            $this->logger->error(
                'Method: {method} - Error: {exception}',
                [
                    'method' => __METHOD__,
                    'exception' => $exception->getMessage(),
                    'indexingEntityIds' => $magentoEntityIds,
                ],
            );
        }
    }

    /**
     * Table row for a new indexing entity; every row has the same columns, as a multi-row insert needs.
     *
     * A product without parent is stored with parent id 0, the value the entity generators and existing
     * rows use. IndexingEntity::getTargetParentId() turns 0 into null, and NULL never matches in the
     * unique key (target_entity_type, target_id, target_parent_id, site_id), so a NULL here would let
     * insertOnDuplicate() add the same product again next to its existing row; null is therefore
     * written as 0.
     *
     * @param IndexingEntityInterface $indexingEntity
     * @param int|null $targetParentId
     * @return array<string, mixed>
     */
    private function toRow(IndexingEntityInterface $indexingEntity, ?int $targetParentId): array
    {
        return [
            IndexingEntity::TARGET_ENTITY_TYPE => $indexingEntity->getTargetEntityType(),
            IndexingEntity::TARGET_ENTITY_SUBTYPE => $indexingEntity->getTargetEntitySubtype(),
            IndexingEntity::TARGET_ID => (int)$indexingEntity->getTargetId(),
            IndexingEntity::TARGET_PARENT_ID => $targetParentId ?? 0,
            IndexingEntity::SITE_ID => $indexingEntity->getSiteId(),
            IndexingEntity::IS_INDEXABLE => $indexingEntity->getIsIndexable() ? 1 : 0,
            IndexingEntity::NEXT_ACTION => (string)$indexingEntity->getNextAction(),
            IndexingEntity::LAST_ACTION => (string)$indexingEntity->getLastAction(),
        ];
    }

    /**
     * @param string $type
     * @param MagentoEntityInterface $magentoEntity
     *
     * @return IndexingEntityInterface
     */
    private function createIndexingEntity(
        string                 $type,
        MagentoEntityInterface $magentoEntity
    ): IndexingEntityInterface
    {
        $isIndexable = $magentoEntity->isIndexable();
        $indexingEntity = $this->indexingEntityRepository->create();
        $indexingEntity->setTargetEntityType($type);
        $indexingEntity->setTargetEntitySubtype($magentoEntity->getEntitySubtype());
        $indexingEntity->setTargetId($magentoEntity->getEntityId());
        $indexingEntity->setTargetParentId($magentoEntity->getEntityParentId());
        $indexingEntity->setSiteId($magentoEntity->getSiteId());
        $indexingEntity->setIsIndexable($isIndexable);
        $indexingEntity->setNextAction(
            $isIndexable
                ? \AthosCommerce\Feed\Model\Source\Actions::UPSERT
                : Actions::NO_ACTION,
        );
        $indexingEntity->setLastAction(Actions::NO_ACTION);

        return $indexingEntity;
    }

}
