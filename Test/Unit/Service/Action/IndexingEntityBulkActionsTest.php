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
     * Marking sent rows: rows queued for another action keep it; rows whose queued action was sent
     * are cleared. Both statements are limited to the site's indexable rows.
     */
    public function testMarkSentUpdatesInTwoStatements(): void
    {
        $action = new UpdateIndexingEntitiesActionsAction($this->resource, $this->createMock(AthosCommerceLogger::class));

        $action->execute([5, 6], 'site', Actions::UPSERT);

        $this->assertCount(2, $this->updates);
        [$ids, $data, $where, $idField] = $this->updates[0];
        $this->assertSame([5, 6], $ids);
        $this->assertSame('entity_id', $idField);
        $this->assertSame(Actions::UPSERT, $data[IndexingEntity::LAST_ACTION]);
        $this->assertArrayNotHasKey(IndexingEntity::NEXT_ACTION, $data);
        $this->assertArrayNotHasKey(IndexingEntity::IS_INDEXABLE, $data);
        $this->assertSame(
            ['site_id = ?' => 'site', 'is_indexable = ?' => 1, 'next_action <> ?' => Actions::UPSERT],
            $where
        );
        [, $data, $where] = $this->updates[1];
        $this->assertSame(Actions::NO_ACTION, $data[IndexingEntity::NEXT_ACTION]);
        $this->assertSame(Actions::UPSERT, $where['next_action = ?']);
    }

    /**
     * A sent Delete also makes the rows not indexable.
     */
    public function testMarkSentDeleteMakesRowsNotIndexable(): void
    {
        $action = new UpdateIndexingEntitiesActionsAction($this->resource, $this->createMock(AthosCommerceLogger::class));

        $action->execute([7], 'site', Actions::DELETE, IndexingEntity::TARGET_ID);

        foreach ($this->updates as [$ids, $data, , $idField]) {
            $this->assertSame(0, $data[IndexingEntity::IS_INDEXABLE]);
            $this->assertSame(IndexingEntity::TARGET_ID, $idField);
        }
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
