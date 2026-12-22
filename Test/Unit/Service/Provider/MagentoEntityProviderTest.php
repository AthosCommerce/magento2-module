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

namespace AthosCommerce\Feed\Test\Unit\Service\Provider;

use AthosCommerce\Feed\Api\Data\FeedSpecificationInterface;
use AthosCommerce\Feed\Model\CollectionProcessor;
use AthosCommerce\Feed\Service\Provider\MagentoEntityProvider;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class MagentoEntityProviderTest extends TestCase
{
    public function testBatchesAreOrderedByEntityIdAndContinueFromLastId(): void
    {
        $batches = [['3', '7'], ['9', '12'], []];
        $filters = [];
        $selects = [];

        $collectionProcessor = $this->createMock(CollectionProcessor::class);
        $collectionProcessor->method('getCollection')->willReturnCallback(
            function () use (&$batches, &$filters, &$selects) {
                $select = $this->createMock(Select::class);
                $select->method('reset')->willReturnSelf();
                $select->method('columns')->willReturnSelf();
                $select->method('resetJoinLeft')->willReturnSelf();
                $select->method('limit')->willReturnSelf();
                $select->expects($this->once())->method('order')
                    ->with('e.entity_id ASC')->willReturnSelf();
                $selects[] = $select;

                $connection = $this->createMock(AdapterInterface::class);
                $connection->expects($this->once())->method('fetchCol')
                    ->with($select)->willReturn(array_shift($batches));

                $collection = $this->createMock(Collection::class);
                $collection->method('getSelect')->willReturn($select);
                $collection->method('getConnection')->willReturn($connection);
                $collection->method('addFieldToFilter')->willReturnCallback(
                    function ($field, $condition) use (&$filters, $collection) {
                        $filters[] = [$field, $condition];
                        return $collection;
                    }
                );
                // getAllIds() drops the ORDER BY, so it must not be used for keyset batches.
                $collection->expects($this->never())->method('getAllIds');

                return $collection;
            }
        );

        $provider = new MagentoEntityProvider($collectionProcessor);
        $spec = $this->createMock(FeedSpecificationInterface::class);

        $result = iterator_to_array($provider->getMagentoEntityIds($spec, 2), false);

        $this->assertSame([['3', '7'], ['9', '12']], $result);
        $this->assertSame(
            [
                ['entity_id', ['gt' => 0]],
                ['entity_id', ['gt' => 7]],
                ['entity_id', ['gt' => 12]],
            ],
            $filters
        );
        $this->assertCount(3, $selects);
    }
}
