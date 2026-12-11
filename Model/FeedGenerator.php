<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model;

use DateTime;
use DateTimeZone;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Exception;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Link as ProductLink;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable as ConfigurableType;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Filesystem\DirectoryList as AppDirectoryList;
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

    /**
     * Feed folder under pub/media. pub/media is writable on every Magento
     * host, including Adobe Commerce Cloud, where the rest of pub/ is read-only.
     */
    private const FEED_DIR = 'elxchatbot/feeds';

    /**
     * Folder under pub/ that releases before 1.0.7 wrote to. The ELX service
     * may still poll its feed.json until the store sends the new URL.
     */
    private const LEGACY_FEED_DIR = 'feeds';
    private const FEED_FILENAME = 'feed.json';
    private const PRODUCTS_PER_FILE = 1000;
    private const COLLECTION_PAGE_SIZE = 100;
    private const SALE_QTY_ATTRIBUTE_PATH = 'elxchatbot/feed/sale_qty_attribute';

    /**
     * Linked product entity IDs keyed by parent product ID, then link type.
     *
     * @var array<string, array<int, string[]>>
     */
    private array $linkedProductIds = [];

    private bool $linkedProductIdsLoaded = false;

    /**
     * Product attribute that stores how many catalog units are sold together.
     * Empty when the store's catalog price is already the selling price.
     */
    private string $saleQtyAttributeCode = '';

    private ?AbstractAttribute $saleQtyAttribute = null;

    /**
     * Resolved sale quantities keyed by product ID.
     *
     * @var array<int, float>
     */
    private array $saleQuantityByProductId = [];

    public function __construct(
        private readonly CollectionFactory $productCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly DirectoryList $directoryList,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly FileDriver $fileDriver,
        private readonly ResourceConnection $resourceConnection,
        private readonly SettingsRepository $settingsRepository,
        private readonly EavConfig $eavConfig
    ) {
    }

    /**
     * Generate the product feed index and its page files in pub/feeds.
     *
     * feed.json is the index. Each feed-N.json file is a JSON array of at most
     * PRODUCTS_PER_FILE products. The catalog is read in smaller collection
     * pages so a large catalog is not held in memory all at once.
     *
     * @return bool
     */
    public function generate(): bool
    {
        $this->loadLinkedProductIds();
        $this->prepareSaleQuantityAttribute();

        $store        = $this->storeManager->getStore();
        $baseMediaUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);
        $feedBaseUrl  = rtrim($baseMediaUrl, '/') . '/' . self::FEED_DIR;

        $feedPath = $this->directoryList->getPath(AppDirectoryList::MEDIA) . '/' . self::FEED_DIR;

        if (!$this->fileDriver->isDirectory($feedPath)) {
            $this->fileDriver->createDirectory($feedPath, 0775);
        }

        $page = [];
        $pageNumber = 0;
        $totalProducts = 0;
        $feeds = [];
        $seenProductIds = [];
        $lastPage = max(1, (int)$this->newProductCollection()->setPageSize(self::COLLECTION_PAGE_SIZE)->getLastPageNumber());

        for ($collectionPage = 1; $collectionPage <= $lastPage; $collectionPage++) {
            $products = $this->newProductCollection();
            $products->setPageSize(self::COLLECTION_PAGE_SIZE);
            $products->setCurPage($collectionPage);

            foreach ($products as $product) {
                $productId = (int)$product->getId();
                if (isset($seenProductIds[$productId])) {
                    continue;
                }
                $seenProductIds[$productId] = true;

                $page[] = $this->buildProductFeed($product, $baseMediaUrl);
                $totalProducts++;

                if (count($page) >= self::PRODUCTS_PER_FILE) {
                    $pageNumber++;
                    $this->writeProductPage($feedPath, $feedBaseUrl, $pageNumber, $page, $feeds);
                    $page = [];
                }
            }
        }

        if ($page !== []) {
            $pageNumber++;
            $this->writeProductPage($feedPath, $feedBaseUrl, $pageNumber, $page, $feeds);
        }

        $this->deleteStalePages($feedPath, $pageNumber);
        $index = $this->buildFeedIndex((string)$store->getBaseUrl(), (string)$store->getName(), $totalProducts, $pageNumber, $feeds);
        $this->writeJsonFile($feedPath . '/' . self::FEED_FILENAME, $index, true);
        $this->refreshLegacyIndex($index);

        return true;
    }

    /**
     * Public URL of the feed index.
     *
     * @return string
     */
    public function getFeedUrl(): string
    {
        $baseMediaUrl = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);

        return rtrim($baseMediaUrl, '/') . '/' . self::FEED_DIR . '/' . self::FEED_FILENAME;
    }

    /**
     * Absolute path of the feed index.
     *
     * @return string
     */
    public function getFeedFilePath(): string
    {
        return $this->directoryList->getPath(AppDirectoryList::MEDIA) . '/' . self::FEED_DIR . '/' . self::FEED_FILENAME;
    }

    /**
     * Keep an index written by an older release up to date.
     *
     * Older releases published pub/feeds/feed.json. Until the store sends the
     * new URL with Update Product Feed, the ELX service keeps reading that one,
     * so it gets the same index. Only an existing file is touched, and a
     * read-only pub/ is not an error.
     *
     * @param array $index
     * @return void
     */
    private function refreshLegacyIndex(array $index): void
    {
        try {
            $legacyDir = $this->directoryList->getPath(AppDirectoryList::PUB) . '/' . self::LEGACY_FEED_DIR;
            $legacyFile = $legacyDir . '/' . self::FEED_FILENAME;
            if (!$this->fileDriver->isFile($legacyFile)) {
                return;
            }
            $this->writeJsonFile($legacyFile, $index, true);
            $this->deleteStalePages($legacyDir, 0);
        } catch (Exception $e) {
            return;
        }
    }

    /**
     * A new enabled-product collection, ordered by id so each page is stable.
     *
     * Magento keeps the previous page's SQL limit on a reused collection, so
     * every page has to be a new collection.
     *
     * @return ProductCollection
     */
    private function newProductCollection(): ProductCollection
    {
        $products = $this->productCollectionFactory->create();
        $attributeCodes = self::PRODUCT_ATTRIBUTES;
        if ($this->saleQtyAttributeCode !== '') {
            $attributeCodes[] = $this->saleQtyAttributeCode;
        }
        $products->addAttributeToSelect($attributeCodes);
        $products->addAttributeToFilter('status', Status::STATUS_ENABLED);
        // Configurable children and other products that are not sold on their
        // own have no product page. Children still appear under `variants`.
        $products->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $products->setOrder('entity_id', 'asc');

        return $products;
    }

    /**
     * Write one product page and record it on the index.
     *
     * @param string $feedPath
     * @param string $feedBaseUrl
     * @param int $pageNumber
     * @param array $page
     * @param array $feeds
     * @return void
     */
    private function writeProductPage(
        string $feedPath,
        string $feedBaseUrl,
        int $pageNumber,
        array $page,
        array &$feeds
    ): void {
        $filename = 'feed-' . $pageNumber . '.json';
        $this->writeJsonFile($feedPath . '/' . $filename, $page);

        $feeds[] = [
            'url' => $feedBaseUrl . '/' . $filename,
            'products' => count($page),
        ];
    }

    /**
     * The index that lists every product page.
     *
     * @param string $baseUrl
     * @param string $storeName
     * @param int $totalProducts
     * @param int $totalFiles
     * @param array $feeds
     * @return array
     */
    private function buildFeedIndex(
        string $baseUrl,
        string $storeName,
        int $totalProducts,
        int $totalFiles,
        array $feeds
    ): array {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $feedName = 'Product Feed - ' . (is_string($host) && $host !== '' ? $host : $storeName);

        return [
            'feed_name' => $feedName,
            'products_per_file' => self::PRODUCTS_PER_FILE,
            'total_products' => $totalProducts,
            'total_files' => $totalFiles,
            'generated_at' => (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:sP'),
            'feeds' => $feeds,
        ];
    }

    /**
     * Remove page files left over from a larger previous catalog.
     *
     * @param string $directory
     * @param int $pageCount
     * @return void
     */
    private function deleteStalePages(string $directory, int $pageCount): void
    {
        try {
            $files = $this->fileDriver->readDirectory($directory);
        } catch (Exception $e) {
            return;
        }

        foreach ($files as $file) {
            if (preg_match('/feed-(\d+)\.json$/', (string)$file, $match) !== 1) {
                continue;
            }
            if ((int)$match[1] <= $pageCount) {
                continue;
            }
            try {
                $this->fileDriver->deleteFile($file);
            } catch (Exception $e) {
                continue;
            }
        }
    }

    /**
     * Write JSON to a temp file, then rename it onto the target path.
     *
     * A rename on the directory entry is the only way readers see a complete
     * file when the pub directory is a Docker bind mount.
     *
     * @param string $path
     * @param mixed $payload
     * @param bool $pretty
     * @return void
     * @throws Exception
     */
    private function writeJsonFile(string $path, mixed $payload, bool $pretty = false): void
    {
        $flags = JSON_UNESCAPED_SLASHES;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $json = json_encode($payload, $flags);
        if ($json === false) {
            throw new Exception('Could not encode the product feed.');
        }

        $tempFile = dirname($path) . '/feed.' . getmypid() . '.' . uniqid('', true) . '.tmp';
        $this->fileDriver->filePutContents($tempFile, $json . "\n");

        if ($this->fileDriver->isFile($path)) {
            $this->fileDriver->deleteFile($path);
        }

        if (!$this->fileDriver->rename($tempFile, $path)) {
            $this->fileDriver->copy($tempFile, $path);
            $this->fileDriver->deleteFile($tempFile);
        }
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
        $saleQuantity    = $this->resolveSaleQuantity($product);
        $productPrice    = $this->scalePrice((float)$product->getPrice(), $saleQuantity);
        $specialPrice    = $this->scalePrice((float)$product->getData('special_price'), $saleQuantity);
        $currencyCode    = $this->storeManager->getStore()->getCurrentCurrencyCode();
        $variants        = $this->buildVariants($product, $baseMediaUrl);
        $productId       = (string)$product->getId();

        return [
            'id'                   => $productId,
            'name'                 => (string)$product->getName(),
            'description'          => strip_tags((string)$product->getDescription()),
            'sku'                  => (string)$product->getSku(),
            'status'               => $this->mapStatus((int)$product->getData('status')),
            'price'                => $this->resolvePrice($product, $productPrice, $specialPrice, $variants, $currencyCode),
            'prevPrice'            => $this->getPreviousPrice($productPrice, $specialPrice),
            'currency'             => $currencyCode,
            'giftcard'             => false,
            'image'                => $this->imageUrl($product, $baseMediaUrl),
            'tags'                 => [],
            'vendor'               => $this->getVendor($product),
            'productHandle'        => (string)$product->getUrlKey(),
            'parentId'             => $productId,
            'parentName'           => (string)$product->getName(),
            'collections'          => array_values(array_unique($collectionNames)),
            'category'             => $categoryName,
            'stock'                => $this->getStockQty((int)$product->getId()),
            'available'            => $product->isAvailable(),
            'updatedAt'            => $this->formatUpdatedAt((string)$product->getUpdatedAt()),
            'url'                  => (string)$product->getProductUrl(),
            'type'                 => (string)$product->getTypeId(),
            'cross_sell_ids'       => $this->getLinkedIds($productId, ProductLink::LINK_TYPE_CROSSSELL),
            'related_product_ids'  => $this->getLinkedIds($productId, ProductLink::LINK_TYPE_RELATED),
            'up_sell_ids'          => $this->getLinkedIds($productId, ProductLink::LINK_TYPE_UPSELL),
            'variantOptions'       => $this->buildVariantOptions($product),
            'variants'             => $variants,
        ];
    }

    /**
     * Product image URL, or an empty string when the product has no image.
     *
     * @param Product $product
     * @param string $baseMediaUrl
     * @return string
     */
    private function imageUrl(Product $product, string $baseMediaUrl): string
    {
        $image = trim((string)$product->getImage());
        if ($image === '' || $image === 'no_selection') {
            return '';
        }

        return $baseMediaUrl . 'catalog/product/' . ltrim($image, '/');
    }

    /**
     * Load related, upsell, and cross-sell links once for the whole catalog.
     *
     * IDs match the feed `id` field (Magento entity ID as a string).
     *
     * @return void
     */
    private function loadLinkedProductIds(): void
    {
        if ($this->linkedProductIdsLoaded) {
            return;
        }

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('catalog_product_link');
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['product_id', 'linked_product_id', 'link_type_id'])
                ->order('link_id ASC')
        );

        foreach ($rows as $row) {
            $productId = (string)$row['product_id'];
            $linkTypeId = (int)$row['link_type_id'];
            $linkedId = (string)$row['linked_product_id'];
            $this->linkedProductIds[$productId][$linkTypeId][] = $linkedId;
        }

        $this->linkedProductIdsLoaded = true;
    }

    /**
     * Linked product IDs for one product and link type.
     *
     * @param string $productId
     * @param int $linkTypeId
     * @return string[]
     */
    private function getLinkedIds(string $productId, int $linkTypeId): array
    {
        $ids = $this->linkedProductIds[$productId][$linkTypeId] ?? [];

        return array_values(array_unique($ids));
    }

    /**
     * Display price. Configurable products use the child price span in `price`
     * (for example "USD9.75 - USD106.25") instead of a separate price_range field.
     *
     * @param Product $product
     * @param float $productPrice
     * @param float $specialPrice
     * @param array $variants
     * @param string $currencyCode
     * @return string
     */
    private function resolvePrice(
        Product $product,
        float $productPrice,
        float $specialPrice,
        array $variants,
        string $currencyCode
    ): string {
        if ($product->getTypeId() !== ConfigurableType::TYPE_CODE) {
            return $this->formatPrice($productPrice, $specialPrice);
        }

        $prices = [];
        foreach ($variants as $variant) {
            $value = $variant['price'] ?? '';
            if (is_numeric($value)) {
                $prices[] = (float)$value;
            }
        }

        if ($prices === []) {
            return $this->formatPrice($productPrice, $specialPrice);
        }

        $min = number_format(min($prices), 2, '.', '');
        $max = number_format(max($prices), 2, '.', '');

        if ($min === $max) {
            return $min;
        }

        return $currencyCode . $min . ' - ' . $currencyCode . $max;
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
     * Load the optional attribute that stores how many catalog units one sale includes.
     *
     * The Magento price attribute is a unit price. Some catalogs sell that unit in a
     * pack, roll, or other quantity stored on a product attribute. The attribute code
     * is store configuration, so a catalog whose price is already the selling price
     * leaves it empty and the feed price stays the catalog price.
     *
     * @return void
     */
    private function prepareSaleQuantityAttribute(): void
    {
        $this->saleQtyAttributeCode = '';
        $this->saleQtyAttribute = null;
        $this->saleQuantityByProductId = [];

        $code = strtolower(trim($this->settingsRepository->getValue(self::SALE_QTY_ATTRIBUTE_PATH)));
        if ($code === '' || !preg_match('/^[a-z][a-z0-9_]{0,59}$/', $code)) {
            return;
        }

        try {
            $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);
        } catch (Exception $e) {
            return;
        }

        if (!$attribute || !$attribute->getAttributeId()) {
            return;
        }

        $this->saleQtyAttributeCode = $code;
        $this->saleQtyAttribute = $attribute;
    }

    /**
     * How many catalog units are included in one sale of this product.
     *
     * A missing, empty, or non-numeric value means the catalog price is the selling price.
     *
     * @param Product $product
     * @return float
     */
    private function resolveSaleQuantity(Product $product): float
    {
        $productId = (int)$product->getId();
        if (array_key_exists($productId, $this->saleQuantityByProductId)) {
            return $this->saleQuantityByProductId[$productId];
        }

        $quantity = 1.0;
        $parsed = $this->parseSaleQuantity($this->rawSaleQuantity($product));
        if ($parsed !== null) {
            $quantity = $parsed;
        }

        $this->saleQuantityByProductId[$productId] = $quantity;

        return $quantity;
    }

    /**
     * Raw sale-quantity value for a product, using the option label for dropdown attributes.
     *
     * @param Product $product
     * @return mixed
     */
    private function rawSaleQuantity(Product $product): mixed
    {
        $code = $this->saleQtyAttributeCode;
        if ($code === '' || $this->saleQtyAttribute === null) {
            return null;
        }

        if ($product->hasData($code)) {
            $raw = $product->getData($code);
        } else {
            try {
                $raw = $product->getResource()->getAttributeRawValue(
                    (int)$product->getId(),
                    $code,
                    (int)$this->storeManager->getStore()->getId()
                );
            } catch (Exception $e) {
                return null;
            }
        }

        if ($raw === null || $raw === false || $raw === '' || is_array($raw)) {
            return null;
        }

        if ($this->saleQtyAttribute->usesSource()) {
            $text = $this->saleQtyAttribute->getSource()->getOptionText($raw);
            if ($text === false || is_array($text)) {
                return null;
            }
            return $text;
        }

        return $raw;
    }

    /**
     * Accept only a positive number as a sale quantity.
     *
     * @param mixed $raw
     * @return float|null
     */
    private function parseSaleQuantity(mixed $raw): ?float
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if (!is_numeric($raw)) {
            return null;
        }

        $quantity = (float)$raw;
        if ($quantity <= 0) {
            return null;
        }

        return $quantity;
    }

    /**
     * Turn a unit amount into the selling amount for one sale.
     *
     * @param float $amount
     * @param float $saleQuantity
     * @return float
     */
    private function scalePrice(float $amount, float $saleQuantity): float
    {
        if ($amount <= 0 || abs($saleQuantity - 1.0) < 0.0000001) {
            return $amount;
        }

        return $amount * $saleQuantity;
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
        $saleQuantity = $this->resolveSaleQuantity($child);
        $childPrice   = $this->scalePrice((float)$child->getPrice(), $saleQuantity);
        $specialPrice = $this->scalePrice((float)$child->getData('special_price'), $saleQuantity);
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
            'image'     => $this->imageUrl($child, $baseMediaUrl),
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
