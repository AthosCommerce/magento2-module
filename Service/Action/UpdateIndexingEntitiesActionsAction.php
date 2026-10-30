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

use AthosCommerce\Feed\Service\Action\UpdateIndexingEntitiesActionsActionInterface;
use AthosCommerce\Feed\Model\IndexingEntity;
use AthosCommerce\Feed\Model\ResourceModel\IndexingEntity as IndexingEntityResource;
use AthosCommerce\Feed\Model\Source\Actions;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;

/**
 * Records that the given rows were sent (Upsert or Delete) by the sync worker.
 *
 * Runs as two UPDATE statements per chunk instead of loading and saving every row: the worker
 * marks up to a full run (hundreds of rows) every few minutes per store.
 */
class UpdateIndexingEntitiesActionsAction implements UpdateIndexingEntitiesActionsActionInterface
{
    /**
     * @var IndexingEntityResource
     */
    private $indexingEntityResource;
    /**
     * @var AthosCommerceLogger
     */
    private $logger;

    /**
     * @param IndexingEntityResource $indexingEntityResource
     * @param AthosCommerceLogger $logger
     */
    public function __construct(
        IndexingEntityResource $indexingEntityResource,
        AthosCommerceLogger $logger
    ) {
        $this->indexingEntityResource = $indexingEntityResource;
        $this->logger = $logger;
    }

    /**
     * @param array $entityIds
     * @param string $siteId
     * @param string $lastAction
     * @param string $fieldIdentifier
     *
     * @return void
     */
    public function execute(
        array $entityIds,
        string $siteId,
        string $lastAction,
        string $fieldIdentifier = IndexingEntity::ENTITY_ID
    ): void {
        $data = [
            IndexingEntity::LAST_ACTION => $lastAction,
            IndexingEntity::LAST_ACTION_TIMESTAMP => date('Y-m-d H:i:s'),
        ];
        if ($lastAction === Actions::DELETE) {
            $data[IndexingEntity::IS_INDEXABLE] = 0;
        }
        $where = [
            IndexingEntity::SITE_ID . ' = ?' => $siteId,
            IndexingEntity::IS_INDEXABLE . ' = ?' => 1,
        ];
        try {
            // Rows queued for another action since they were sent keep that next action. This runs
            // first so rows cleared by the second statement are not matched again.
            $this->indexingEntityResource->updateRows(
                $entityIds,
                $data,
                $where + [IndexingEntity::NEXT_ACTION . ' <> ?' => $lastAction],
                $fieldIdentifier
            );
            // The action just sent was the queued one: nothing left to do for these rows.
            $this->indexingEntityResource->updateRows(
                $entityIds,
                $data + [IndexingEntity::NEXT_ACTION => Actions::NO_ACTION],
                $where + [IndexingEntity::NEXT_ACTION . ' = ?' => $lastAction],
                $fieldIdentifier
            );
        } catch (\Exception $exception) {
            $this->logger->error(
                'Method: {method}, Error: {message}',
                [
                    'method' => __METHOD__,
                    'message' => $exception->getMessage(),
                ],
            );
        }
    }
}
