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
 * Runs as one UPDATE statement per chunk instead of loading and saving every row: the worker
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
        $where = [
            IndexingEntity::SITE_ID . ' = ?' => $siteId,
            IndexingEntity::IS_INDEXABLE . ' = ?' => 1,
        ];
        try {
            // One statement, so the row cannot change between deciding and writing: the queued
            // action is cleared only when it is the one just sent; a row queued for another action
            // keeps it. Two separate UPDATEs (one per case) left a gap in which a row could be
            // re-queued and then cleared by the second statement, so it was never sent again.
            $connection = $this->indexingEntityResource->getConnection();
            $nextActionColumn = $connection->quoteIdentifier(IndexingEntity::NEXT_ACTION);
            if ($lastAction === Actions::DELETE) {
                // Only a row still queued for Delete becomes not indexable; a row re-queued for
                // Upsert while the delete was being sent stays indexable, or its upsert is never sent.
                // MySQL applies SET assignments left to right and later ones see earlier results, so
                // this one MUST come before the next_action assignment below, which clears the value
                // it checks.
                $data[IndexingEntity::IS_INDEXABLE] = new \Zend_Db_Expr(
                    $connection->quoteInto('CASE WHEN ' . $nextActionColumn . ' = ?', Actions::DELETE)
                    . ' THEN 0 ELSE ' . $connection->quoteIdentifier(IndexingEntity::IS_INDEXABLE) . ' END'
                );
            }
            $data[IndexingEntity::NEXT_ACTION] = new \Zend_Db_Expr(
                $connection->quoteInto('CASE WHEN ' . $nextActionColumn . ' = ?', $lastAction)
                . $connection->quoteInto(' THEN ?', Actions::NO_ACTION)
                . ' ELSE ' . $nextActionColumn . ' END'
            );
            $this->indexingEntityResource->updateRows($entityIds, $data, $where, $fieldIdentifier);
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
