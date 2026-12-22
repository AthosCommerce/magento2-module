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
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\EntityManager\MetadataPool;

class VariantAdditionalDataProvider implements DataProviderInterface
{
    public const FIELD_KEY = '__variant_additional_data';
    private const MAX_ADDITIONAL_FIELDS = 5;
    private const DEFAULT_VARIANT_LIMIT = 200;

    /**
     * Stock fields resolved from the same stock provider as the variant's own feed row
     * (see StockProvider), instead of the raw child model data which never holds them.
     * field => [stock data key, cast]
     */
    private const STOCK_FIELD_MAP = [
        'in_stock' => ['in_stock', 'int'],
        '__in_stock' => ['in_stock', 'bool'],
        'stock_qty' => ['qty', 'float'],
        'is_stock_managed' => ['is_stock_managed', 'int'],
        // Magento native aliases
        'is_in_stock' => ['in_stock', 'int'],
        'stock_status' => ['in_stock', 'int'],
        'quantity_and_stock_status' => ['in_stock', 'int'],
        'qty' => ['qty', 'float'],
    ];

    /**
     * @var ParentVariantResolver
     */
    private $parentVariantResolver;

    /**
     * @var MetadataPool
     */
    private $metadataPool;

    /**
     * @var AthosCommerceLogger
     */
    private $logger;

    /**
     * @var StockResolverInterface
     */
    private $stockResolver;

    /**
     * @var array<string, array>
     */
    private $variantRowsCache = [];

    /**
     * Stock data of child products for the current batch, keyed by product id
     *
     * @var array<int, array>
     */
    private $childStockData = [];

    /**
     * Child products per parent for the current batch, so they are fetched once for stock and row building
     *
     * @var array<string, array>
     */
    private $childProductsCache = [];

    /**
     * @param ParentVariantResolver $parentVariantResolver
     * @param MetadataPool $metadataPool
     * @param AthosCommerceLogger $logger
     * @param StockResolverInterface $stockResolver
     */
    public function __construct(
        ParentVariantResolver $parentVariantResolver,
        MetadataPool $metadataPool,
        AthosCommerceLogger $logger,
        StockResolverInterface $stockResolver
    ) {
        $this->parentVariantResolver = $parentVariantResolver;
        $this->metadataPool = $metadataPool;
        $this->logger = $logger;
        $this->stockResolver = $stockResolver;
    }

    /**
     * @param array $products
     * @param FeedSpecificationInterface $feedSpecification
     * @return array
     * @throws \Exception
     */
    public function getData(array $products, FeedSpecificationInterface $feedSpecification): array
    {
        if ($this->shouldSkip($feedSpecification)) {
            return $products;
        }

        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $additionalFields = $this->getAdditionalFields($feedSpecification);
        $variantLimit = $this->getVariantLimit($feedSpecification);

        $this->logger->info('[VariantAdditionalDataProvider] Started', [
            'method' => __METHOD__,
            'linkField' => $linkField,
            'additionalFields' => $additionalFields,
            'variantLimit' => $variantLimit,
        ]);

        $resolvedParents = $this->loadChildStockData(
            $products,
            $feedSpecification,
            $linkField,
            $additionalFields,
            $variantLimit
        );

        foreach ($products as $index => &$product) {
            $productModel = $product['product_model'] ?? null;
            if (!$productModel instanceof Product) {
                continue;
            }

            $isStandaloneProduct = (bool)($product[Constant::IS_STANDALONE_PRODUCT_KEY] ?? false);
            if ($isStandaloneProduct) {
                continue;
            }

            $variantAdditionalData = $this->buildProductVariantAdditionalData(
                $product,
                $productModel,
                $linkField,
                $additionalFields,
                $variantLimit,
                array_key_exists($index, $resolvedParents) ? $resolvedParents[$index] : false
            );

            if ($variantAdditionalData !== []) {
                $product[self::FIELD_KEY] = $variantAdditionalData;
            }
        }
        unset($product);

        $this->logger->info('[VariantAdditionalDataProvider] Completed', ['method' => __METHOD__]);

        return $products;
    }

    /**
     * @param FeedSpecificationInterface $feedSpecification
     * @return bool
     */
    private function shouldSkip(FeedSpecificationInterface $feedSpecification): bool
    {
        return in_array(self::FIELD_KEY, $feedSpecification->getIgnoreFields(), true);
    }

    /**
     * @param array $row
     * @param Product $productModel
     * @param string $linkField
     * @param array $additionalFields
     * @param int $variantLimit
     * @param Product|null|false $resolvedParent parent already resolved by loadChildStockData(), false if not
     * @return array
     */
    private function buildProductVariantAdditionalData(
        array $row,
        Product $productModel,
        string $linkField,
        array $additionalFields,
        int $variantLimit,
        $resolvedParent = false
    ): array {
        try {
            $parentProduct = $resolvedParent !== false
                ? $resolvedParent
                : $this->resolveParentProduct($row, $productModel);

            if (!$parentProduct instanceof Product || !$this->isSupportedParentType($parentProduct)) {
                return [];
            }

            return $this->buildVariantRows($parentProduct, $linkField, $additionalFields, $variantLimit);
        } catch (\Throwable $exception) {
            $this->logger->error('[VariantAdditionalDataProvider] Failed to build variant additional data', [
                'method' => __METHOD__,
                'message' => $exception->getMessage(),
                'productId' => (int)$productModel->getId(),
                'sku' => (string)$productModel->getSku(),
            ]);

            return [];
        }
    }

    /**
     * @param array $row
     * @param Product $productModel
     * @return Product|null
     */
    private function resolveParentProduct(array $row, Product $productModel): ?Product
    {
        return $this->isSupportedParentType($productModel)
            ? $productModel
            : $this->parentVariantResolver->resolveParentProductForRow($row, $productModel);
    }

    /**
     * @param Product $product
     * @return bool
     */
    private function isSupportedParentType(Product $product): bool
    {
        return in_array(
            $product->getTypeId(),
            [Constant::CONFIGURABLE_TYPE, Constant::GROUPED_TYPE],
            true
        );
    }

    /**
     * @param Product $parentProduct
     * @param string $linkField
     * @param array $additionalFields
     * @param int $variantLimit
     * @return array
     */
    private function buildVariantRows(
        Product $parentProduct,
        string $linkField,
        array $additionalFields,
        int $variantLimit
    ): array {
        $result = [];
        $cacheKey = $this->getVariantCacheKey($parentProduct, $linkField, $additionalFields, $variantLimit);
        if (isset($this->variantRowsCache[$cacheKey])) {
            return $this->variantRowsCache[$cacheKey];
        }

        $childProducts = $this->getLimitedChildProducts($parentProduct, $variantLimit);

        foreach ($childProducts as $childProduct) {
            if ($childProduct instanceof Product) {
                $result[] = $this->buildChildRow($childProduct, $parentProduct, $additionalFields);
            }
        }

        $this->variantRowsCache[$cacheKey] = $result;

        return $result;
    }

    /**
     * @param Product $childProduct
     * @param Product $parentProduct
     * @param array $additionalFields
     * @return array
     */
    private function buildChildRow(
        Product $childProduct,
        Product $parentProduct,
        array $additionalFields
    ): array {
        $options = $this->getOptions($childProduct, $parentProduct);
        $stockData = $this->childStockData[(int)$childProduct->getId()] ?? null;

        $row = [
            'variant_id' => $this->getVariantId($childProduct),
            'options'    => $options === [] ? '{}' : $options,
            'available'  => $this->isVariantAvailable($childProduct, $stockData),
        ];

        foreach ($additionalFields as $field) {
            if (!array_key_exists($field, $row)) {
                $row[$field] = $this->getAdditionalFieldValue($childProduct, $field, $stockData);
            }
        }

        return $row;
    }

    /**
     * A variant is available when it is in stock (same value as its own feed row in_stock) and not disabled.
     * Falls back to Magento's isAvailable() only when no stock data could be resolved for the child.
     *
     * @param Product $childProduct
     * @param array|null $stockData
     * @return bool
     */
    private function isVariantAvailable(Product $childProduct, ?array $stockData): bool
    {
        if ($stockData === null || !array_key_exists('in_stock', $stockData)) {
            return (bool)$childProduct->isAvailable();
        }

        if ((int)$childProduct->getStatus() === Status::STATUS_DISABLED) {
            return false;
        }

        return (bool)$stockData['in_stock'];
    }

    /**
     * Prefetch stock for every child that will be rendered in this batch, so variant stock values come from
     * the same source as the variant's own feed row. Children already present in the batch reuse the values
     * StockProvider put on their row; the rest are fetched with a single stock provider call.
     *
     * @param array $products
     * @param FeedSpecificationInterface $feedSpecification
     * @param string $linkField
     * @param array $additionalFields
     * @param int $variantLimit
     * @return array<int|string, Product|null> resolved parent per row index, reused when building rows
     */
    private function loadChildStockData(
        array $products,
        FeedSpecificationInterface $feedSpecification,
        string $linkField,
        array $additionalFields,
        int $variantLimit
    ): array {
        $this->childStockData = [];
        $this->childProductsCache = [];
        $childIds = [];
        $visitedParents = [];
        $resolvedParents = [];

        foreach ($products as $index => $product) {
            $productModel = $product['product_model'] ?? null;
            if (!$productModel instanceof Product
                || (bool)($product[Constant::IS_STANDALONE_PRODUCT_KEY] ?? false)
            ) {
                continue;
            }

            try {
                $parentProduct = $this->resolveParentProduct($product, $productModel);
                $resolvedParents[$index] = $parentProduct;
                if (!$parentProduct instanceof Product || !$this->isSupportedParentType($parentProduct)) {
                    continue;
                }

                $parentId = (int)$parentProduct->getId();
                $cacheKey = $this->getVariantCacheKey($parentProduct, $linkField, $additionalFields, $variantLimit);
                if (isset($visitedParents[$parentId]) || isset($this->variantRowsCache[$cacheKey])) {
                    continue;
                }
                $visitedParents[$parentId] = true;

                foreach ($this->getLimitedChildProducts($parentProduct, $variantLimit) as $childProduct) {
                    if ($childProduct instanceof Product && (int)$childProduct->getId() > 0) {
                        $childIds[(int)$childProduct->getId()] = (int)$childProduct->getId();
                    }
                }
            } catch (\Throwable $exception) {
                // buildProductVariantAdditionalData() logs the same failure for this row
                continue;
            }
        }

        if (!$childIds) {
            return $resolvedParents;
        }

        $this->childStockData = $this->getStockFromRows($products, $childIds);
        $missingIds = array_values(array_diff_key($childIds, $this->childStockData));
        if (!$missingIds) {
            return $resolvedParents;
        }

        try {
            $stockProvider = $this->stockResolver->resolve((bool)$feedSpecification->getIsMsiEnabled());
            $this->childStockData += $stockProvider->getStock($missingIds);
        } catch (\Throwable $exception) {
            $this->logger->error('[VariantAdditionalDataProvider] Failed to load variant stock data', [
                'method' => __METHOD__,
                'message' => $exception->getMessage(),
                'childIds' => $missingIds,
            ]);
        }

        return $resolvedParents;
    }

    /**
     * Reuse stock values StockProvider already set on child rows that are part of this batch
     *
     * @param array $products
     * @param array<int, int> $childIds
     * @return array<int, array>
     */
    private function getStockFromRows(array $products, array $childIds): array
    {
        $result = [];
        foreach ($products as $product) {
            $productId = isset($product['entity_id']) ? (int)$product['entity_id'] : 0;
            if (!isset($childIds[$productId])
                || !array_key_exists('in_stock', $product)
                || !array_key_exists('stock_qty', $product)
                || !array_key_exists('is_stock_managed', $product)
            ) {
                continue;
            }

            $result[$productId] = [
                'in_stock' => $product['in_stock'],
                'qty' => $product['stock_qty'],
                'is_stock_managed' => $product['is_stock_managed'],
            ];
        }

        return $result;
    }

    /**
     * @param Product $parentProduct
     * @param int $variantLimit
     * @return array
     */
    private function getLimitedChildProducts(Product $parentProduct, int $variantLimit): array
    {
        $cacheKey = $parentProduct->getId() . ':' . $variantLimit;
        if (!isset($this->childProductsCache[$cacheKey])) {
            $childProducts = $this->parentVariantResolver->getChildProducts($parentProduct);
            if (count($childProducts) > $variantLimit) {
                $childProducts = array_slice($childProducts, 0, $variantLimit);
            }
            $this->childProductsCache[$cacheKey] = $childProducts;
        }

        return $this->childProductsCache[$cacheKey];
    }

    /**
     * The child's entity_id, the id its own feed row, orders and tracking use. Not the link field: on Adobe
     * Commerce that is row_id, a staging version id that changes when a scheduled update is created.
     *
     * @param Product $childProduct
     * @return string
     */
    private function getVariantId(Product $childProduct): string
    {
        return (string)$childProduct->getId();
    }

    /**
     * @param Product $childProduct
     * @param Product $parentProduct
     * @return array
     */
    private function getOptions(Product $childProduct, Product $parentProduct): array
    {
        if ($parentProduct->getTypeId() === Constant::GROUPED_TYPE) {
            return [];
        }

        $result = [];
        $variantOptions = $this->parentVariantResolver->getVariantOptions($parentProduct, $childProduct);

        foreach ($variantOptions as $code => $optionData) {
            $result[$code] = $optionData['value'] ?? null;
        }

        return $result;
    }

    /**
     * @param FeedSpecificationInterface $feedSpecification
     * @return array
     */
    private function getAdditionalFields(FeedSpecificationInterface $feedSpecification): array
    {
        $reservedFields = ['variant_id', 'options', 'available'];
        $fields = $feedSpecification->getVariantAdditionalFields();

        // Using PHP 7.4 arrow function for a clean filter
        $validFields = array_filter(
            array_unique($fields),
            fn($field) => is_string($field)
                && trim($field) !== ''
                && !in_array(trim($field), $reservedFields, true)
        );

        return array_slice(array_values($validFields), 0, self::MAX_ADDITIONAL_FIELDS);
    }

    /**
     * @param FeedSpecificationInterface $feedSpecification
     * @return int
     */
    private function getVariantLimit(FeedSpecificationInterface $feedSpecification): int
    {
        $limit = (int)$feedSpecification->getVariantAdditionalDataLimit();
        return $limit > 0 ? $limit : self::DEFAULT_VARIANT_LIMIT;
    }

    /**
     * @param Product $childProduct
     * @param string $field
     * @param array|null $stockData
     * @return mixed
     */
    private function getAdditionalFieldValue(Product $childProduct, string $field, ?array $stockData = null)
    {
        if ($stockData !== null && isset(self::STOCK_FIELD_MAP[$field])) {
            [$stockKey, $cast] = self::STOCK_FIELD_MAP[$field];
            if (array_key_exists($stockKey, $stockData) && $stockData[$stockKey] !== null) {
                return $this->castStockValue($stockData[$stockKey], $cast);
            }
        }

        $value = $childProduct->getData($field);

        if (is_scalar($value) || $value === null || is_array($value)) {
            return $value;
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string)$value;
        }

        return null;
    }

    /**
     * Cast the same way StockProvider does for the variant's own row
     *
     * @param mixed $value
     * @param string $cast
     * @return bool|float|int
     */
    private function castStockValue($value, string $cast)
    {
        switch ($cast) {
            case 'bool':
                return (bool)$value;
            case 'float':
                return (float)$value;
            default:
                return (int)$value;
        }
    }

    public function reset(): void {
        $this->variantRowsCache = [];
        $this->childStockData = [];
        $this->childProductsCache = [];
    }

    public function resetAfterFetchItems(): void {
        $this->reset();
    }

    /**
     * @param Product $parentProduct
     * @param string $linkField
     * @param array $additionalFields
     * @param int $variantLimit
     * @return string
     */
    private function getVariantCacheKey(
        Product $parentProduct,
        string $linkField,
        array $additionalFields,
        int $variantLimit
    ): string {
        return implode(':', [
            (string)$parentProduct->getId(),
            $linkField,
            (string)$variantLimit,
            hash('sha256', (string)json_encode(array_values($additionalFields))),
        ]);
    }
}
