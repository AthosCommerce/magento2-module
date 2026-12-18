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
use AthosCommerce\Feed\Api\IndexingEntityRepositoryInterface;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\IndexingEntity;
use AthosCommerce\Feed\Model\MagentoEntity;
use AthosCommerce\Feed\Model\ResourceModel\IndexingEntity as IndexingEntityResource;
use AthosCommerce\Feed\Service\Action\AddIndexingEntitiesAction;
use AthosCommerce\Feed\Validator\IndexingEntityValidator;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AthosCommerce\Feed\Service\Action\AddIndexingEntitiesAction
 */
class AddIndexingEntitiesActionTest extends TestCase
{
    /**
     * @var array<int, array<int, array<string, mixed>>>
     */
    private $inserts = [];

    /**
     * A product without parent is stored with target_parent_id 0, whether it comes as 0 or null:
     * NULL would not match the existing row in the unique key and the product could be added twice.
     */
    public function testMissingParentIdIsWrittenAsZero(): void
    {
        $this->action()->execute('product', [
            new MagentoEntity(10, 'site', true, 0),
            new MagentoEntity(11, 'site', true, 20),
            new MagentoEntity(12, 'site', true, null),
        ]);

        $this->assertCount(1, $this->inserts);
        $this->assertSame(
            [0, 20, 0],
            array_column($this->inserts[0], IndexingEntity::TARGET_PARENT_ID)
        );
        $this->assertSame([10, 11, 12], array_column($this->inserts[0], IndexingEntity::TARGET_ID));
    }

    /**
     * Rows are written per chunk while the input is read, so only one chunk is held in memory.
     */
    public function testRowsAreWrittenPerChunk(): void
    {
        $entities = (function () {
            for ($id = 1; $id <= IndexingEntityResource::BULK_CHUNK_SIZE * 2 + 1; $id++) {
                yield new MagentoEntity($id, 'site', true, 0);
            }
        })();

        $this->action()->execute('product', $entities);

        $this->assertSame(
            [IndexingEntityResource::BULK_CHUNK_SIZE, IndexingEntityResource::BULK_CHUNK_SIZE, 1],
            array_map('count', $this->inserts)
        );
    }

    /**
     * @return AddIndexingEntitiesAction
     */
    private function action(): AddIndexingEntitiesAction
    {
        $this->inserts = [];
        $resource = $this->createMock(IndexingEntityResource::class);
        $resource->method('insertRows')->willReturnCallback(function (array $rows): void {
            if ($rows) {
                $this->inserts[] = $rows;
            }
        });
        $repository = $this->createMock(IndexingEntityRepositoryInterface::class);
        $repository->method('create')->willReturnCallback(function () {
            return $this->indexingEntity();
        });
        $validator = $this->createMock(IndexingEntityValidator::class);
        $validator->method('isValid')->willReturn(true);

        return new AddIndexingEntitiesAction(
            $repository,
            $this->createMock(SearchCriteriaBuilderFactory::class),
            $this->createMock(AthosCommerceLogger::class),
            $resource,
            $validator
        );
    }

    /**
     * Indexing entity mock that keeps what is set on it; getTargetParentId() turns 0 into null like
     * the model does.
     *
     * @return IndexingEntityInterface
     */
    private function indexingEntity(): IndexingEntityInterface
    {
        $data = new \ArrayObject();
        $entity = $this->createMock(IndexingEntityInterface::class);
        foreach (['TargetEntityType', 'TargetEntitySubtype', 'TargetId', 'SiteId', 'IsIndexable',
                     'NextAction', 'LastAction'] as $field) {
            $entity->method('set' . $field)->willReturnCallback(function ($value) use ($data, $field): void {
                $data[$field] = $value;
            });
            $entity->method('get' . $field)->willReturnCallback(function () use ($data, $field) {
                return $data[$field] ?? null;
            });
        }
        $entity->method('setTargetParentId')->willReturnCallback(function ($value) use ($data): void {
            $data['TargetParentId'] = $value;
        });
        $entity->method('getTargetParentId')->willReturnCallback(function () use ($data): ?int {
            return !empty($data['TargetParentId']) ? (int)$data['TargetParentId'] : null;
        });

        return $entity;
    }
}
