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

namespace AthosCommerce\Feed\Test\Unit\Service\Action;

use AthosCommerce\Feed\Api\Data\IndexingEntityInterface;
use AthosCommerce\Feed\Api\Data\IndexingEntitySearchResultsInterface;
use AthosCommerce\Feed\Api\IndexingEntityRepositoryInterface;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\IndexingEntity;
use AthosCommerce\Feed\Model\ResourceModel\IndexingEntity as IndexingEntityResource;
use AthosCommerce\Feed\Model\Source\Actions;
use AthosCommerce\Feed\Service\Action\SetIndexingEntitiesToDeleteAction;
use AthosCommerce\Feed\Service\Action\SetIndexingEntitiesToUpdateAction;
use AthosCommerce\Feed\Service\Action\UpdateIndexingEntitiesActionsAction;
use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\FilterBuilderFactory;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\Search\FilterGroupBuilderFactory;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The indexing actions write in bulk (one UPDATE per chunk), changing only rows whose values differ.
 *
 * @covers \AthosCommerce\Feed\Service\Action\SetIndexingEntitiesToUpdateAction
 * @covers \AthosCommerce\Feed\Service\Action\SetIndexingEntitiesToDeleteAction
 * @covers \AthosCommerce\Feed\Service\Action\UpdateIndexingEntitiesActionsAction
 */
class IndexingEntityBulkActionsTest extends TestCase
{
    /**
     * @var IndexingEntityResource|MockObject
     */
    private $resource;
    /**
     * @var array<int, array>
     */
    private $updates = [];

    protected function setUp(): void
    {
        $this->updates = [];
        $this->resource = $this->createMock(IndexingEntityResource::class);
        $this->resource->method('updateRows')->willReturnCallback(
            function (array $ids, array $data, array $where = [], string $idField = 'entity_id'): int {
                $this->updates[] = [$ids, $data, $where, $idField];
                return count($ids);
            }
        );
    }

    /**
     * Upsert: indexable rows not yet queued are updated in one statement; queued and non-indexable
     * rows are left alone.
     */
    public function testSetToUpdateQueuesOnlyChangedIndexableRows(): void
    {
        $action = new SetIndexingEntitiesToUpdateAction(
            $this->repositoryReturning([
                $this->entity(1, true, Actions::NO_ACTION, Actions::UPSERT),
                $this->entity(2, true, Actions::UPSERT, Actions::UPSERT),
                $this->entity(3, false, Actions::NO_ACTION, Actions::NO_ACTION),
                $this->entity(4, true, Actions::DELETE, Actions::UPSERT),
            ]),
            $this->searchCriteriaBuilderFactory(),
            $this->filterBuilderFactory(),
            $this->filterGroupBuilderFactory(),
            $this->createMock(AthosCommerceLogger::class),
            $this->resource
        );

        $action->execute([10, 11, 12, 13], false, ['site']);

        $this->assertSame([[[1, 4], [IndexingEntity::NEXT_ACTION => Actions::UPSERT], [], 'entity_id']], $this->updates);
    }

    /**
     * With forceIndexable, non-indexable rows are made indexable and queued as well.
     */
    public function testSetToUpdateWithForceIndexableIncludesNonIndexableRows(): void
    {
        $action = new SetIndexingEntitiesToUpdateAction(
            $this->repositoryReturning([
                $this->entity(2, true, Actions::UPSERT, Actions::UPSERT),
                $this->entity(3, false, Actions::UPSERT, Actions::NO_ACTION),
            ]),
            $this->searchCriteriaBuilderFactory(),
            $this->filterBuilderFactory(),
            $this->filterGroupBuilderFactory(),
            $this->createMock(AthosCommerceLogger::class),
            $this->resource
        );

        $action->execute([10, 11], true, ['site']);

        $this->assertSame(
            [[[3], [IndexingEntity::NEXT_ACTION => Actions::UPSERT, IndexingEntity::IS_INDEXABLE => 1], [], 'entity_id']],
            $this->updates
        );
    }

    /**
     * Delete: never-sent rows are parked (no action, not indexable), sent rows are queued for Delete;
     * rows already in that state are not written.
     */
    public function testSetToDeleteParksNeverSentRowsAndQueuesSentRows(): void
    {
        $action = new SetIndexingEntitiesToDeleteAction(
            $this->repositoryReturning([
                $this->entity(1, true, Actions::UPSERT, Actions::NO_ACTION),
                $this->entity(2, false, Actions::NO_ACTION, Actions::NO_ACTION),
                $this->entity(3, true, Actions::NO_ACTION, Actions::UPSERT),
                $this->entity(4, true, Actions::DELETE, Actions::UPSERT),
            ]),
            $this->searchCriteriaBuilderFactory(),
            $this->filterBuilderFactory(),
            $this->filterGroupBuilderFactory(),
            $this->createMock(AthosCommerceLogger::class),
            $this->resource
        );

        $action->execute([10, 11, 12, 13], ['site']);

        $this->assertSame(
            [
                [[1], [IndexingEntity::NEXT_ACTION => Actions::NO_ACTION, IndexingEntity::IS_INDEXABLE => 0], [], 'entity_id'],
                [[3], [IndexingEntity::NEXT_ACTION => Actions::DELETE], [], 'entity_id'],
            ],
            $this->updates
        );
    }

    /**
     * Marking sent rows is one conditional UPDATE limited to the site's indexable rows: the queued
     * action is cleared only when it is the one just sent, a row queued for another action keeps it.
     * One statement leaves no gap in which a row re-queued meanwhile could be cleared.
     */
    public function testMarkSentUpdatesInOneConditionalStatement(): void
    {
        $this->resource->method('getConnection')->willReturn($this->connection());
        $action = new UpdateIndexingEntitiesActionsAction($this->resource, $this->createMock(AthosCommerceLogger::class));

        $action->execute([5, 6], 'site', Actions::UPSERT);

        $this->assertCount(1, $this->updates);
        [$ids, $data, $where, $idField] = $this->updates[0];
        $this->assertSame([5, 6], $ids);
        $this->assertSame('entity_id', $idField);
        $this->assertSame(Actions::UPSERT, $data[IndexingEntity::LAST_ACTION]);
        $this->assertArrayNotHasKey(IndexingEntity::IS_INDEXABLE, $data);
        $this->assertInstanceOf(\Zend_Db_Expr::class, $data[IndexingEntity::NEXT_ACTION]);
        $this->assertSame(
            "CASE WHEN `next_action` = 'Upsert' THEN '' ELSE `next_action` END",
            (string)$data[IndexingEntity::NEXT_ACTION]
        );
        $this->assertSame(['site_id = ?' => 'site', 'is_indexable = ?' => 1], $where);
    }

    /**
     * A sent Delete makes only the rows still queued for Delete not indexable; a row re-queued for
     * Upsert meanwhile stays indexable. MySQL applies SET assignments left to right, so is_indexable
     * must be assigned before next_action is cleared.
     */
    public function testMarkSentDeleteMakesOnlyRowsStillQueuedForDeleteNotIndexable(): void
    {
        $this->resource->method('getConnection')->willReturn($this->connection());
        $action = new UpdateIndexingEntitiesActionsAction($this->resource, $this->createMock(AthosCommerceLogger::class));

        $action->execute([7], 'site', Actions::DELETE, IndexingEntity::TARGET_ID);

        $this->assertCount(1, $this->updates);
        [, $data, , $idField] = $this->updates[0];
        $this->assertInstanceOf(\Zend_Db_Expr::class, $data[IndexingEntity::IS_INDEXABLE]);
        $this->assertSame(
            "CASE WHEN `next_action` = 'Delete' THEN 0 ELSE `is_indexable` END",
            (string)$data[IndexingEntity::IS_INDEXABLE]
        );
        $columns = array_keys($data);
        $this->assertLessThan(
            array_search(IndexingEntity::NEXT_ACTION, $columns, true),
            array_search(IndexingEntity::IS_INDEXABLE, $columns, true),
            'is_indexable must be assigned before next_action'
        );
        $this->assertSame(IndexingEntity::TARGET_ID, $idField);
        $this->assertSame(
            "CASE WHEN `next_action` = 'Delete' THEN '' ELSE `next_action` END",
            (string)$data[IndexingEntity::NEXT_ACTION]
        );
    }

    /**
     * @return AdapterInterface|MockObject
     */
    private function connection()
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(
            static function ($identifier): string {
                return '`' . $identifier . '`';
            }
        );
        $connection->method('quoteInto')->willReturnCallback(
            static function (string $text, $value): string {
                return str_replace('?', "'" . addslashes((string)$value) . "'", $text);
            }
        );

        return $connection;
    }

    /**
     * @param int $id
     * @param bool $isIndexable
     * @param string $nextAction
     * @param string $lastAction
     * @return IndexingEntityInterface|MockObject
     */
    private function entity(int $id, bool $isIndexable, string $nextAction, string $lastAction)
    {
        $entity = $this->createMock(IndexingEntityInterface::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('getIsIndexable')->willReturn($isIndexable);
        $entity->method('getNextAction')->willReturn($nextAction);
        $entity->method('getLastAction')->willReturn($lastAction);

        return $entity;
    }

    /**
     * @param IndexingEntityInterface[] $entities
     * @return IndexingEntityRepositoryInterface|MockObject
     */
    private function repositoryReturning(array $entities)
    {
        $result = $this->createMock(IndexingEntitySearchResultsInterface::class);
        $result->method('getItems')->willReturn($entities);
        $repository = $this->createMock(IndexingEntityRepositoryInterface::class);
        $repository->method('getList')->willReturn($result);
        $repository->expects($this->never())->method('save');

        return $repository;
    }

    /**
     * @return SearchCriteriaBuilderFactory|MockObject
     */
    private function searchCriteriaBuilderFactory()
    {
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('setFilterGroups')->willReturnSelf();
        $builder->method('addFilter')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $factory = $this->createMock(SearchCriteriaBuilderFactory::class);
        $factory->method('create')->willReturn($builder);

        return $factory;
    }

    /**
     * @return FilterBuilderFactory|MockObject
     */
    private function filterBuilderFactory()
    {
        $builder = $this->createMock(FilterBuilder::class);
        $builder->method('setField')->willReturnSelf();
        $builder->method('setConditionType')->willReturnSelf();
        $builder->method('setValue')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(Filter::class));
        $factory = $this->createMock(FilterBuilderFactory::class);
        $factory->method('create')->willReturn($builder);

        return $factory;
    }

    /**
     * @return FilterGroupBuilderFactory|MockObject
     */
    private function filterGroupBuilderFactory()
    {
        $builder = $this->createMock(FilterGroupBuilder::class);
        $builder->method('addFilter')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(FilterGroup::class));
        $factory = $this->createMock(FilterGroupBuilderFactory::class);
        $factory->method('create')->willReturn($builder);

        return $factory;
    }
}
