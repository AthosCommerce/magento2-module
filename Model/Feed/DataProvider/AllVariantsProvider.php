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
use AthosCommerce\Feed\Model\Feed\DataProvider\Stock\StockProviderInterface;
use AthosCommerce\Feed\Model\Feed\DataProvider\Stock\StockResolverInterface;
use AthosCommerce\Feed\Model\Feed\DataProviderInterface;
use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\LocalizedException;

class AllVariantsProvider implements DataProviderInterface
{
    public const FIELD_KEY_ALL_VARIANTS = 'all_variants';

    /**
     * @var StockRegistryInterface
     */
    private $stockRegistry;

    /**
     * @var StockResolverInterface
     */
    private $stockResolver;

    /**
     * Child stock data keyed by parent ID, then child ID.
     *
     * @var array<int, array<int, array>>
     */
    private $childStockCache = [];

    /**
     * @var AthosCommerceLogger
     */
    private $logger;

    /**
     * @var ParentVariantResolver
     */
    private $parentVariantResolver;

    public function __construct(
        AthosCommerceLogger    $logger,
        ParentVariantResolver  $parentVariantResolver,
        StockRegistryInterface $stockRegistry,
        StockResolverInterface $stockResolver
    )
    {
        $this->logger = $logger;
        $this->parentVariantResolver = $parentVariantResolver;
        $this->stockRegistry = $stockRegistry;
        $this->stockResolver = $stockResolver;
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

        $stockProvider = $this->stockResolver->resolve($feedSpecification->getIsMsiEnabled());

        foreach ($products as &$product) {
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
                $product[self::FIELD_KEY_ALL_VARIANTS] = [];
                continue;
            }

            $allVariants = [];
            $childProducts = $this->parentVariantResolver->getChildProducts($parentProduct);
            $childStock = $this->getChildStock($parentProduct, $childProducts, $stockProvider);

            foreach ($childProducts as $child) {
                $variantOptions = $this->parentVariantResolver->getVariantOptions($parentProduct, $child);

                $allVariants[] = $this->buildVariantRow(
                    $child,
                    $childStock[(int)$child->getId()] ?? [],
                    $variantOptions
                );
            }

            $product[self::FIELD_KEY_ALL_VARIANTS] = $allVariants;
        }
        unset($product);
        $this->logger->info('[AllVariantsProvider] Completed');

        return $products;
    }

    /**
     * Loads stock for all children of a parent in one call, using the same
     * MSI/legacy stock provider as StockProvider so salable_quantity matches stock_qty.
     *
     * @param Product $parentProduct
     * @param Product[] $childProducts
     * @param StockProviderInterface $stockProvider
     * @return array<int, array>
     */
    private function getChildStock(
        Product                $parentProduct,
        array                  $childProducts,
        StockProviderInterface $stockProvider
    ): array
    {
        $parentId = (int)$parentProduct->getId();
        if (isset($this->childStockCache[$parentId])) {
            return $this->childStockCache[$parentId];
        }

        $childIds = [];
        foreach ($childProducts as $child) {
            $childId = (int)$child->getId();
            if ($childId > 0) {
                $childIds[$childId] = $childId;
            }
        }

        $this->childStockCache[$parentId] = $childIds
            ? $stockProvider->getStock(array_values($childIds))
            : [];

        return $this->childStockCache[$parentId];
    }

    /**
     * @param Product $child
     * @param array $stockData
     * @param array $variantOptions
     * @return array
     */
    private function buildVariantRow(
        Product $child,
        array   $stockData,
        array   $variantOptions = []
    ): array
    {
        $stockItem = $this->stockRegistry->getStockItem((int)$child->getId());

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
                'inventory_quantity' => (int)$stockItem->getQty(),
                'salable_quantity' => (int)($stockData['qty'] ?? 0),
                'title' => !empty($variantOptions)
                    ? implode(' / ', array_column($variantOptions, 'value'))
                    : (string)$child->getName(),
                'sku' => (string)$child->getSku(),
            ]
        ];
    }

    public function reset(): void
    {
        $this->childStockCache = [];
    }

    public function resetAfterFetchItems(): void
    {
        $this->reset();
    }
}
