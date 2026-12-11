<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model;

use DateTime;
use Exception;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable as ConfigurableType;
use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class FeedGenerator
{
    private const PRODUCT_ATTRIBUTES = [
        'name',
        'sku',
        'description',
        'image',
        'price',
        'special_price',
        'status',
        'url_key',
        'weight',
        'manufacturer',
    ];

    private const FEED_DIR = 'feeds';
    private const FEED_FILENAME = 'feed.json';
    private const FEED_BATCH_SIZE = 100;

    public function __construct(
        private readonly CollectionFactory $productCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly DirectoryList $directoryList,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly FileDriver $fileDriver
    ) {
    }

    /**
     * Generate the single product feed JSON file in pub/feeds.
     *
     * Products are collected in batches of FEED_BATCH_SIZE items, serialized
     * to a single in-memory string, then written to disk with a single
     * filePutContents call. This produces an atomic, well-formed JSON file
     * without streaming-write quirks across large catalogs.
     *
     * @return bool
     */
    public function generate(): bool
    {
        $store        = $this->storeManager->getStore();
        $baseMediaUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);

        $feedPath = $this->directoryList->getPath('pub') . '/' . self::FEED_DIR;

        if (!$this->fileDriver->isDirectory($feedPath)) {
            $this->fileDriver->createDirectory($feedPath, 0755);
        }

        $feedFile = $feedPath . '/' . self::FEED_FILENAME;

        $products = $this->productCollectionFactory->create();
        $products->addAttributeToSelect(self::PRODUCT_ATTRIBUTES);
        $products->addAttributeToFilter('status', Status::STATUS_ENABLED);

        $buffer      = "[\n";
        $isFirstItem = true;
        $batchBuffer = [];

        foreach ($products as $product) {
            $batchBuffer[] = $this->buildProductFeed($product, $baseMediaUrl);

            if (count($batchBuffer) >= self::FEED_BATCH_SIZE) {
                [$buffer, $isFirstItem] = $this->encodeBatch($batchBuffer, $buffer, $isFirstItem);
                $batchBuffer = [];
            }
        }

        if (!empty($batchBuffer)) {
            [$buffer, $isFirstItem] = $this->encodeBatch($batchBuffer, $buffer, $isFirstItem);
        }

        $buffer .= "\n]\n";

        // Write to a temp file then atomically rename onto the target path.
        // The Docker bind-mount on macOS can interleave parallel page-cache
        // writes to a shared filename, so a rename(2) on the directory entry
        // is the only way to guarantee readers see a complete file.
        $tempFile = $feedPath . '/feed.' . getmypid() . '.' . uniqid('', true) . '.tmp';
        $this->fileDriver->filePutContents($tempFile, $buffer);

        if ($this->fileDriver->isFile($feedFile)) {
            $this->fileDriver->deleteFile($feedFile);
        }

        if (!$this->fileDriver->rename($tempFile, $feedFile)) {
            // Fallback: copy then remove if rename fails (e.g. across mounts)
            $this->fileDriver->copy($tempFile, $feedFile);
            $this->fileDriver->deleteFile($tempFile);
        }

        return true;
    }

    /**
     * Encode a batch of product entries and append them to the in-memory buffer.
     *
     * @param array $batch
     * @param string $buffer
     * @param bool $isFirstItem
     * @return array{0: string, 1: bool}
     */
    private function encodeBatch(array $batch, string $buffer, bool $isFirstItem): array
    {
        foreach ($batch as $product) {
            $separator     = $isFirstItem ? "\n  " : ",\n  ";
            $buffer       .= $separator . $this->encodeProduct($product);
            $isFirstItem   = false;
        }

        return [$buffer, $isFirstItem];
    }

    /**
     * Encode a single product array as a single-line JSON string.
     *
     * Producing each product on a single line keeps the comma/bracket
     * separators straightforward when batches are concatenated into one file.
     *
     * @param array $product
     * @return string
     */
    private function encodeProduct(array $product): string
    {
        return (string)json_encode(
            $product,
            JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Build the feed data array for a single product.
     *
     * @param Product $product
     * @param string $baseMediaUrl
     * @return array
     */
    private function buildProductFeed(Product $product, string $baseMediaUrl): array
    {
        $categoryIds     = $product->getCategoryIds() ?: [];
        $collectionNames = $this->loadCollectionNames($categoryIds);
        $categoryName    = $collectionNames[0] ?? '';
        $productPrice    = (float)$product->getPrice();
        $specialPrice    = (float)$product->getData('special_price');
        $currencyCode    = $this->storeManager->getStore()->getCurrentCurrencyCode();

        return [
            'id'             => (string)$product->getId(),
            'name'           => (string)$product->getName(),
            'description'    => strip_tags((string)$product->getDescription()),
            'sku'            => (string)$product->getSku(),
            'status'         => $this->mapStatus((int)$product->getData('status')),
            'price'          => $this->formatPrice($productPrice, $specialPrice),
            'prevPrice'      => $this->getPreviousPrice($productPrice, $specialPrice),
            'currency'       => $currencyCode,
            'giftcard'       => false,
            'image'          => $baseMediaUrl . 'catalog/product' . (string)$product->getImage(),
            'tags'           => [],
            'vendor'         => $this->getVendor($product),
            'productHandle'  => (string)$product->getUrlKey(),
            'parentId'       => (string)$product->getId(),
            'parentName'     => (string)$product->getName(),
            'collections'    => array_values(array_unique($collectionNames)),
            'category'       => $categoryName,
            'stock'          => $this->getStockQty((int)$product->getId()),
            'available'      => $product->isAvailable(),
            'updatedAt'      => $this->formatUpdatedAt((string)$product->getUpdatedAt()),
            'url'            => (string)$product->getProductUrl(),
            'type'           => (string)$product->getTypeId(),
            'variantOptions' => $this->buildVariantOptions($product),
            'variants'       => $this->buildVariants($product, $baseMediaUrl),
        ];
    }

    /**
     * Load category names for a list of category IDs.
     *
     * @param array $categoryIds
     * @return array
     */
    private function loadCollectionNames(array $categoryIds): array
    {
        $names = [];
        foreach ($categoryIds as $categoryId) {
            try {
                $names[] = $this->categoryRepository->get($categoryId)->getName();
            } catch (Exception $e) {
                continue;
            }
        }
        return $names;
    }

    /**
     * Map a numeric product status to an ACTIVE/INACTIVE string.
     *
     * @param int $status
     * @return string
     */
    private function mapStatus(int $status): string
    {
        return $status === Status::STATUS_ENABLED ? 'ACTIVE' : 'INACTIVE';
    }

    /**
     * Return the vendor name from the manufacturer attribute or fall back to store name.
     *
     * @param Product $product
     * @return string
     */
    private function getVendor(Product $product): string
    {
        $vendor = (string)$product->getAttributeText('manufacturer');
        return $vendor !== '' ? $vendor : $this->storeManager->getStore()->getName();
    }

    /**
     * Format a product updated-at date string to ISO 8601.
     *
     * @param string $updatedAt
     * @return string
     */
    private function formatUpdatedAt(string $updatedAt): string
    {
        if ($updatedAt === '') {
            return '';
        }
        try {
            return (new DateTime($updatedAt))->format('Y-m-d\TH:i:s\Z');
        } catch (Exception $e) {
            return $updatedAt;
        }
    }

    /**
     * Return the effective display price (special price if lower, otherwise regular price).
     *
     * @param float $price
     * @param float $specialPrice
     * @return string
     */
    private function formatPrice(float $price, float $specialPrice): string
    {
        $effective = ($specialPrice > 0 && $specialPrice < $price) ? $specialPrice : $price;
        return number_format($effective, 2, '.', '');
    }

    /**
     * Return the original price when a special price is active, otherwise zero.
     *
     * @param float $price
     * @param float $specialPrice
     * @return string
     */
    private function getPreviousPrice(float $price, float $specialPrice): string
    {
        if ($specialPrice > 0 && $specialPrice < $price) {
            return number_format($price, 2, '.', '');
        }
        return '0';
    }

    /**
     * Return the stock quantity for a product by ID.
     *
     * @param int $productId
     * @return int|null
     */
    private function getStockQty(int $productId): ?int
    {
        try {
            return (int)$this->stockRegistry->getStockItem($productId)->getQty();
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Build a map of variant option labels to their available values for a configurable product.
     *
     * @param Product $product
     * @return array
     */
    private function buildVariantOptions(Product $product): array
    {
        if ($product->getTypeId() !== ConfigurableType::TYPE_CODE) {
            return [];
        }

        $typeInstance           = $product->getTypeInstance();
        $configurableAttributes = $typeInstance->getConfigurableAttributes($product);
        $usedProducts           = $typeInstance->getUsedProducts($product);
        $variantOptions         = [];

        foreach ($configurableAttributes as $attribute) {
            $attributeCode  = $attribute->getProductAttribute()->getAttributeCode();
            $attributeLabel = $attribute->getProductAttribute()->getDefaultFrontendLabel();
            $optionValues   = [];

            foreach ($usedProducts as $child) {
                $value = $child->getAttributeText($attributeCode) ?: $child->getData($attributeCode);
                if ($value) {
                    $optionValues[] = (string)$value;
                }
            }

            if (!empty($optionValues)) {
                $variantOptions[(string)$attributeLabel] = array_values(array_unique($optionValues));
            }
        }

        return $variantOptions;
    }

    /**
     * Build variant data for all child products of a configurable product.
     *
     * @param Product $product
     * @param string $baseMediaUrl
     * @return array
     */
    private function buildVariants(Product $product, string $baseMediaUrl): array
    {
        if ($product->getTypeId() !== ConfigurableType::TYPE_CODE) {
            return [];
        }

        $variants     = [];
        $usedProducts = $product->getTypeInstance()->getUsedProducts($product);

        foreach ($usedProducts as $child) {
            $variants[] = $this->buildVariant($child, $product, $baseMediaUrl);
        }

        return $variants;
    }

    /**
     * Build the data array for a single configurable product variant.
     *
     * @param Product $child
     * @param Product $parentProduct
     * @param string $baseMediaUrl
     * @return array
     */
    private function buildVariant(Product $child, Product $parentProduct, string $baseMediaUrl): array
    {
        $childPrice   = (float)$child->getPrice();
        $specialPrice = (float)$child->getData('special_price');
        $currencyCode = $this->storeManager->getStore()->getCurrentCurrencyCode();

        return [
            'id'        => (string)$child->getId(),
            'name'      => (string)$child->getName(),
            'sku'       => (string)$child->getSku(),
            'price'     => $this->formatPrice($childPrice, $specialPrice),
            'prevPrice' => $this->getPreviousPrice($childPrice, $specialPrice),
            'stock'     => $this->getStockQty((int)$child->getId()),
            'available' => $child->isAvailable(),
            'url'       => (string)$child->getProductUrl(),
            'image'     => $baseMediaUrl . 'catalog/product' . (string)$child->getImage(),
            'options'   => $this->extractVariantOptions($child, $parentProduct),
            'allPrices' => $this->formatPrice($childPrice, $specialPrice) . ' ' . $currencyCode,
            'updatedAt' => $this->formatUpdatedAt((string)$child->getUpdatedAt()),
        ];
    }

    /**
     * Extract the selected option values for a variant child product.
     *
     * @param Product $child
     * @param Product $parentProduct
     * @return array
     */
    private function extractVariantOptions(Product $child, Product $parentProduct): array
    {
        $options                = [];
        $configurableAttributes = $parentProduct->getTypeInstance()
            ->getConfigurableAttributes($parentProduct);

        foreach ($configurableAttributes as $attribute) {
            $attributeCode  = $attribute->getProductAttribute()->getAttributeCode();
            $attributeLabel = $attribute->getProductAttribute()->getDefaultFrontendLabel();
            $value          = $child->getAttributeText($attributeCode)
                ?: $child->getData($attributeCode);

            if ($value) {
                $options[] = [
                    'name'  => (string)$attributeLabel,
                    'value' => (string)$value,
                ];
            }
        }

        return $options;
    }
}
