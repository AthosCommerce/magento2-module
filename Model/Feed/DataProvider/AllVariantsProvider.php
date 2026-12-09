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
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace AthosCommerce\Feed\Model\Feed\DataProvider;

use AthosCommerce\Feed\Api\Data\FeedSpecificationInterface;
use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\Constant;
use AthosCommerce\Feed\Model\Feed\DataProvider\Parent\ParentVariantResolver;
use AthosCommerce\Feed\Model\Feed\DataProvider\Stock\StockResolverInterface;
use AthosCommerce\Feed\Model\Feed\DataProviderInterface;
use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockItemCriteriaInterfaceFactory;
use Magento\CatalogInventory\Api\StockItemRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;

class AllVariantsProvider implements DataProviderInterface
{
    public const FIELD_KEY_ALL_VARIANTS = 'all_variants';

    /**
     * @var AthosCommerceLogger
     */
    private $logger;

    /**
     * @var ParentVariantResolver
     */
    private $parentVariantResolver;

    /**
     * @var StockResolverInterface
     */
    private $stockResolver;

    /**
     * @var StockItemCriteriaInterfaceFactory
     */
    private $stockItemCriteriaFactory;

    /**
     * @var StockItemRepositoryInterface
     */
    private $stockItemRepository;

    /**
     * @var StockConfigurationInterface
     */
    private $stockConfiguration;

    /**
     * Variant rows by parent ID for the current fetch. Every sibling of a family gets the same list,
     * so it is built once per parent instead of once per sibling row.
     *
     * @var array<int, array>
     */
    private $variantRowsCache = [];

    /**
     * @param AthosCommerceLogger $logger
     * @param ParentVariantResolver $parentVariantResolver
     * @param StockResolverInterface $stockResolver
     * @param StockItemCriteriaInterfaceFactory $stockItemCriteriaFactory
     * @param StockItemRepositoryInterface $stockItemRepository
     * @param StockConfigurationInterface $stockConfiguration
     */
    public function __construct(
        AthosCommerceLogger               $logger,
        ParentVariantResolver             $parentVariantResolver,
        StockResolverInterface            $stockResolver,
        StockItemCriteriaInterfaceFactory $stockItemCriteriaFactory,
        StockItemRepositoryInterface      $stockItemRepository,
        StockConfigurationInterface       $stockConfiguration
    )
    {
        $this->logger = $logger;
        $this->parentVariantResolver = $parentVariantResolver;
        $this->stockResolver = $stockResolver;
        $this->stockItemCriteriaFactory = $stockItemCriteriaFactory;
        $this->stockItemRepository = $stockItemRepository;
        $this->stockConfiguration = $stockConfiguration;
    }

    /**
     * @param array $products
     * @param FeedSpecificationInterface $feedSpecification
     * @return array
     * @throws LocalizedException
     */
    public function getData(
        array                      $products,
        FeedSpecificationInterface $feedSpecification
    ): array
    {
        $this->logger->info('[AllVariantsProvider] Started');

        $ignoredFields = $feedSpecification->getIgnoreFields();
        if (
            in_array(self::FIELD_KEY_ALL_VARIANTS, $ignoredFields, true)
            || !$feedSpecification->getIncludeAllVariants()
        ) {
            return $products;
        }

        $parentIdByRow = [];
        $parentsToBuild = [];
        foreach ($products as $index => $product) {
            /** @var Product|null $productModel */
            $productModel = $product['product_model'] ?? null;

            if (!$productModel || !in_array($productModel->getTypeId(), ['simple', 'virtual'], true)) {
                continue;
            }

            $isStandaloneProduct = (bool)($product[Constant::IS_STANDALONE_PRODUCT_KEY] ?? false);
            if ($isStandaloneProduct) {
                continue;
            }

            $parentProduct = $this->parentVariantResolver->getParentProduct($productModel);
            if (!$parentProduct) {
                $parentIdByRow[$index] = null;
                continue;
            }

            $parentId = (int)$parentProduct->getId();
            $parentIdByRow[$index] = $parentId;
            if (!isset($this->variantRowsCache[$parentId])) {
                $parentsToBuild[$parentId] = $parentProduct;
            }
        }

        $this->buildVariantRows($parentsToBuild, $feedSpecification);

        foreach ($parentIdByRow as $index => $parentId) {
            $products[$index][self::FIELD_KEY_ALL_VARIANTS] = $parentId !== null
                ? ($this->variantRowsCache[$parentId] ?? [])
                : [];
        }
        $this->logger->info('[AllVariantsProvider] Completed');

        return $products;
    }

    /**
     * Build the variant list once per parent, with one stock lookup of each kind for all children in the batch.
     *
     * @param Product[] $parents
     * @param FeedSpecificationInterface $feedSpecification
     * @return void
     */
    private function buildVariantRows(array $parents, FeedSpecificationInterface $feedSpecification): void
    {
        if (!$parents) {
            return;
        }

        $childrenByParent = [];
        $childIds = [];
        foreach ($parents as $parentId => $parentProduct) {
            $childrenByParent[$parentId] = $this->parentVariantResolver->getChildProducts($parentProduct);
            foreach ($childrenByParent[$parentId] as $child) {
                $childId = (int)$child->getId();
                if ($childId > 0) {
                    $childIds[$childId] = $childId;
                }
            }
        }

        $childIds = array_values($childIds);
        $salableStock = $this->getSalableStock($childIds, $feedSpecification);
        $inventoryQty = $this->getInventoryQty($childIds);

        foreach ($parents as $parentId => $parentProduct) {
            $allVariants = [];
            foreach ($childrenByParent[$parentId] as $child) {
                $childId = (int)$child->getId();
                $allVariants[] = $this->buildVariantRow(
                    $child,
                    $this->parentVariantResolver->getVariantOptions($parentProduct, $child),
                    (int)($inventoryQty[$childId] ?? 0),
                    (int)($salableStock[$childId]['qty'] ?? 0)
                );
            }
            $this->variantRowsCache[$parentId] = $allVariants;
        }
    }

    /**
     * Stock from the same provider (MSI or legacy) that fills the variant row stock_qty,
     * so salable_quantity matches stock_qty (reservation adjusted on MSI).
     *
     * @param int[] $productIds
     * @param FeedSpecificationInterface $feedSpecification
     * @return array<int, array>
     */
    private function getSalableStock(array $productIds, FeedSpecificationInterface $feedSpecification): array
    {
        if (!$productIds) {
            return [];
        }

        try {
            return $this->stockResolver
                ->resolve((bool)$feedSpecification->getIsMsiEnabled())
                ->getStock($productIds);
        } catch (\Throwable $exception) {
            $this->logger->error('[AllVariantsProvider] Could not load variant salable stock', [
                'method' => __METHOD__,
                'message' => $exception->getMessage(),
                'productIds' => $productIds,
            ]);

            return [];
        }
    }

    /**
     * Raw cataloginventory_stock_item qty (no reservations) for inventory_quantity, loaded in one query.
     * Same value StockRegistryInterface::getStockItem()->getQty() returned per child before.
     *
     * @param int[] $productIds
     * @return array<int, float>
     */
    private function getInventoryQty(array $productIds): array
    {
        if (!$productIds) {
            return [];
        }

        try {
            $criteria = $this->stockItemCriteriaFactory->create();
            $criteria->setScopeFilter($this->stockConfiguration->getDefaultScopeId());
            $criteria->setProductsFilter($productIds);

            $result = [];
            foreach ($this->stockItemRepository->getList($criteria)->getItems() as $stockItem) {
                $result[(int)$stockItem->getProductId()] = (float)$stockItem->getQty();
            }

            return $result;
        } catch (\Throwable $exception) {
            $this->logger->error('[AllVariantsProvider] Could not load variant inventory quantity', [
                'method' => __METHOD__,
                'message' => $exception->getMessage(),
                'productIds' => $productIds,
            ]);

            return [];
        }
    }

    /**
     * @param Product $child
     * @param array $variantOptions
     * @param int $inventoryQuantity
     * @param int $salableQuantity
     * @return array
     */
    private function buildVariantRow(
        Product $child,
        array   $variantOptions,
        int     $inventoryQuantity,
        int     $salableQuantity
    ): array
    {
        return [
            'mappings' => [
                'core' => [
                    'uid' => (int)$child->getId(),
                    'msrp' => $child->getMsrp(),
                    'price' => $child->getPrice(),
                    'final_price' => $child->getFinalPrice(),
                    'url' => $child->getProductUrl(),
                ]
            ],
            'options' => $variantOptions,
            'attributes' => [
                'inventory_quantity' => $inventoryQuantity,
                'salable_quantity' => $salableQuantity,
                'title' => !empty($variantOptions)
                    ? implode(' / ', array_column($variantOptions, 'value'))
                    : (string)$child->getName(),
                'sku' => (string)$child->getSku(),
            ]
        ];
    }

    public function reset(): void
    {
        $this->variantRowsCache = [];
        $this->parentVariantResolver->reset();
    }

    public function resetAfterFetchItems(): void
    {
        $this->variantRowsCache = [];
    }
}
