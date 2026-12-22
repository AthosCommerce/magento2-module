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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace AthosCommerce\Feed\Model\ResourceModel;

use AthosCommerce\Feed\Model\IndexingEntity as IndexingEntityModel;
use AthosCommerce\Feed\Traits\CastIndexingEntityPropertiesToCorrectType;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\Context;
use Magento\Framework\Model\ResourceModel\Db\VersionControl\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\VersionControl\RelationComposite;
use Magento\Framework\Model\ResourceModel\Db\VersionControl\Snapshot;
use Magento\Framework\Serialize\SerializerInterface;
use AthosCommerce\Feed\Api\Data\TaskInterface;
use AthosCommerce\Feed\Model\ResourceModel\Task\Error\DeleteErrors;
use AthosCommerce\Feed\Model\ResourceModel\Task\Error\SaveError;
use AthosCommerce\Feed\Model\Task as TaskModel;

class IndexingEntity extends AbstractDb
{
    use CastIndexingEntityPropertiesToCorrectType;

    public const TABLE = 'athoscommerce_indexing_entity';
    public const ID_FIELD_NAME = 'entity_id';

    /**
     * Rows written per statement by the bulk methods.
     */
    public const BULK_CHUNK_SIZE = 500;

    /**
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init(
            static::TABLE,
            static::ID_FIELD_NAME,
        );
    }

    /**
     * @param IndexingEntity $object
     *
     * @return AbstractDb
     */
    protected function _beforeSave(AbstractModel $object)
    {
        $lastAction = $object->getData(IndexingEntityModel::LAST_ACTION);
        $object->setData(
            IndexingEntityModel::LAST_ACTION,
            $lastAction,
        );
        $nextAction = $object->getData(IndexingEntityModel::NEXT_ACTION);
        $object->setData(
            IndexingEntityModel::NEXT_ACTION,
            $nextAction,
        );
        $createdAt = $object->getData(IndexingEntityModel::CREATED_AT);
        if (!$createdAt) {
            $object->setData(
                IndexingEntityModel::CREATED_AT,
                (new \DateTime())->format('Y-m-d H:i:s'),
            );
        }
        $object->setData(
            IndexingEntityModel::UPDATED_AT,
            (new \DateTime())->format('Y-m-d H:i:s'),
        );

        return parent::_beforeSave($object);
    }

    /**
     * @param AbstractModel $object
     *
     * @return AbstractDb
     * @throws \Exception
     */
    protected function _afterLoad(AbstractModel $object)
    {
        if ($object->getId()) {
            $this->castPropertiesToCorrectType($object);
        }
        return $this;
    }

    /**
     * Set the same column values on many rows, in chunks of BULK_CHUNK_SIZE ids.
     *
     * Replaces a load/save per row in the indexing actions: one UPDATE per chunk instead of an
     * UPDATE plus a SELECT per row. updated_at is set like a model save does.
     *
     * @param int[] $entityIds indexing entity ids (entity_id)
     * @param array<string, mixed> $data column => value
     * @param array<string, mixed> $where extra conditions, e.g. ['next_action = ?' => 'Upsert']
     * @param string $idField column the ids are matched against
     * @return int affected rows
     */
    public function updateRows(
        array $entityIds,
        array $data,
        array $where = [],
        string $idField = IndexingEntityModel::ENTITY_ID
    ): int {
        $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds))));
        if (!$entityIds || !$data) {
            return 0;
        }
        $connection = $this->getConnection();
        $data[IndexingEntityModel::UPDATED_AT] = (new \DateTime())->format('Y-m-d H:i:s');
        $idCondition = $connection->quoteIdentifier($idField) . ' IN (?)';
        $affected = 0;
        foreach (array_chunk($entityIds, self::BULK_CHUNK_SIZE) as $chunk) {
            $affected += $connection->update(
                $this->getMainTable(),
                $data,
                [$idCondition => $chunk] + $where
            );
        }

        return $affected;
    }

    /**
     * Insert new indexing rows in chunks; a row that already exists (same unique key) is left as is.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return void
     */
    public function insertRows(array $rows): void
    {
        if (!$rows) {
            return;
        }
        $now = (new \DateTime())->format('Y-m-d H:i:s');
        foreach ($rows as &$row) {
            $row[IndexingEntityModel::CREATED_AT] = $row[IndexingEntityModel::CREATED_AT] ?? $now;
            $row[IndexingEntityModel::UPDATED_AT] = $now;
        }
        unset($row);
        foreach (array_chunk($rows, self::BULK_CHUNK_SIZE) as $chunk) {
            // Updating a unique-key column to its own value keeps an existing row unchanged, unlike
            // INSERT IGNORE this does not hide other errors.
            $this->getConnection()->insertOnDuplicate(
                $this->getMainTable(),
                $chunk,
                [IndexingEntityModel::TARGET_ENTITY_TYPE]
            );
        }
    }

    /**
     * @param AbstractModel $object
     *
     * @return AbstractDb
     * @throws \Exception
     */
    protected function _afterSave(AbstractModel $object)
    {
        return parent::_afterSave($object);
    }
}
