<?php

namespace AthosCommerce\Feed\Service\Provider;

use AthosCommerce\Feed\Model\CollectionProcessor;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\DB\Select;

class MagentoEntityProvider
{
    /**
     * @var CollectionProcessor
     */
    private $collectionProcessor;

    /**
     * @param CollectionProcessor $collectionProcessor
     */
    public function __construct(
        CollectionProcessor $collectionProcessor
    )
    {
        $this->collectionProcessor = $collectionProcessor;
    }

    /**
     * @param mixed $feedSpecification
     * @param int $batchSize
     * @return \Generator|int[]
     */
    public function getMagentoEntityIds(
        $feedSpecification,
        int $batchSize = 1000
    ): \Generator
    {
        $lastEntityId = 0;

        while (true) {
            $collection = $this->collectionProcessor->getCollection($feedSpecification);
            $collection->addFieldToFilter('entity_id', ['gt' => $lastEntityId]);

            $entityIds = $this->fetchIdBatch($collection, $batchSize);
            if (!$entityIds) {
                break;
            }

            $lastEntityId = (int) end($entityIds);

            yield $entityIds;

            unset($collection, $entityIds);
            gc_collect_cycles();
        }
    }

    /**
     * Next batch of product ids, lowest first.
     *
     * The caller continues from the last id of each batch (entity_id > lastId), which only works
     * when the batch holds the lowest matching ids in ascending order. Collection::getAllIds()
     * cannot be used for this: it resets the ORDER BY, so with the stock and price index joins
     * MySQL may return any $batchSize matching ids, and every lower id it left out is skipped.
     * This builds the same id query as getAllIds() but keeps an explicit ORDER BY e.entity_id.
     *
     * @param Collection $collection
     * @param int $batchSize
     * @return string[]
     */
    private function fetchIdBatch(Collection $collection, int $batchSize): array
    {
        // The collection is created for this batch only, so its select can be changed in place.
        $select = $collection->getSelect();
        $select->reset(Select::ORDER);
        $select->reset(Select::LIMIT_COUNT);
        $select->reset(Select::LIMIT_OFFSET);
        $select->reset(Select::COLUMNS);
        $select->columns('e.entity_id');
        $select->resetJoinLeft();
        $select->order('e.entity_id ' . Select::SQL_ASC);
        $select->limit($batchSize);

        return $collection->getConnection()->fetchCol($select);
    }
}
