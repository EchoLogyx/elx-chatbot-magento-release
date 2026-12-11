<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model\Settings;

use Elx\Chatbot\Model\Settings\ResourceModel\Setting\CollectionFactory as SettingCollectionFactory;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Tiny key/value repository with store-scope resolution and in-cache invalidation.
 *
 * Replaces the previous system-config storage (`core_config_data`).
 */
class SettingsRepository
{
    /** @var string */
    private const SCOPE_DEFAULT = 'default';

    /** @var string */
    private const CACHE_TAG_PREFIX = 'elxchatbot_settings_';

    /**
     * Paths stored encrypted with the Magento crypt key.
     *
     * @var string[]
     */
    private const ENCRYPTED_PATHS = [
        'elxchatbot/registration/secret_key',
    ];

    /** @var array<string, array<string, string>> */
    private array $resolvedByScope = [];

    /**
     * @param SettingCollectionFactory $collectionFactory
     * @param StoreManagerInterface $storeManager
     * @param TypeListInterface $cacheTypeList
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly SettingCollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly TypeListInterface $cacheTypeList,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Fetch a value scoped to the current store, falling back to the default scope.
     *
     * @param string $path
     * @return string
     */
    public function getValue(string $path): string
    {
        $storeId = (int)$this->storeManager->getStore()->getId();

        $value = $this->fetchFromDb('store', $storeId, $path)
            ?? $this->fetchFromDb(self::SCOPE_DEFAULT, 0, $path)
            ?? '';

        return $this->decode($path, $value);
    }

    /**
     * Decrypt an encrypted path. A value saved in plain text by a release
     * before 1.0.7 is returned as it is and encrypted on its next save.
     *
     * @param string $path
     * @param string $value
     * @return string
     */
    private function decode(string $path, string $value): string
    {
        if ($value === '' || !in_array($path, self::ENCRYPTED_PATHS, true)) {
            return $value;
        }

        if (preg_match('/^\d+:\d+:/', $value) !== 1) {
            return $value;
        }

        try {
            return (string)$this->encryptor->decrypt($value);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Encrypt a value for an encrypted path.
     *
     * @param string $path
     * @param string $value
     * @return string
     */
    private function encode(string $path, string $value): string
    {
        if ($value === '' || !in_array($path, self::ENCRYPTED_PATHS, true)) {
            return $value;
        }

        return $this->encryptor->encrypt($value);
    }

    /**
     * Persist a value at the current store scope.
     *
     * @param string $path
     * @param mixed $value
     * @return void
     */
    public function saveValue(string $path, mixed $value): void
    {
        $storeId = (int)$this->storeManager->getStore()->getId();
        $scope   = 'store';
        $scopeId = $storeId;

        if ($this->isGlobalConfig($path)) {
            $scope   = self::SCOPE_DEFAULT;
            $scopeId = 0;
        }

        $this->writeRow($scope, $scopeId, $path, $this->encode($path, (string)$value));
        $this->invalidateCache();
    }

    /**
     * Persist a value at the default (global) scope.
     *
     * @param string $path
     * @param mixed $value
     * @return void
     */
    public function saveDefault(string $path, mixed $value): void
    {
        $this->writeRow(self::SCOPE_DEFAULT, 0, $path, $this->encode($path, (string)$value));
        $this->invalidateCache();
    }

    /**
     * Remove a setting in every scope. Used when the store disconnects.
     *
     * @param string $path
     * @return void
     */
    public function deleteValue(string $path): void
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('path', $path);

        foreach ($collection as $row) {
            $row->delete();
        }

        $this->resolvedByScope = [];
        $this->invalidateCache();
    }

    /**
     * Load one row from the settings table (cache memoised per scope/path call).
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $path
     * @return string|null
     */
    private function fetchFromDb(string $scope, int $scopeId, string $path): ?string
    {
        $cacheKey = $this->cacheKey($scope, $scopeId);
        if (!isset($this->resolvedByScope[$cacheKey])) {
            $this->resolvedByScope[$cacheKey] = $this->loadScopeRows($scope, $scopeId);
        }

        return $this->resolvedByScope[$cacheKey][$path] ?? null;
    }

    /**
     * Load all `(path => value)` rows for a given scope.
     *
     * @param string $scope
     * @param int $scopeId
     * @return array<string, string>
     */
    private function loadScopeRows(string $scope, int $scopeId): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('scope', $scope);
        $collection->addFieldToFilter('scope_id', $scopeId);

        $rows = [];
        /** @var Setting $row */
        foreach ($collection as $row) {
            $rows[$row->getData('path')] = (string)$row->getData('value');
        }

        return $rows;
    }

    /**
     * Insert or update a single row keyed by (scope, scope_id, path).
     *
     * @param string $scope
     * @param int $scopeId
     * @param string $path
     * @param string $value
     * @return void
     */
    private function writeRow(string $scope, int $scopeId, string $path, string $value): void
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('scope', $scope);
        $collection->addFieldToFilter('scope_id', $scopeId);
        $collection->addFieldToFilter('path', $path);

        /** @var Setting $row */
        $row = $collection->getFirstItem();
        $isExisting = (bool)$row->getId();

        if (!$isExisting) {
            /** @var Setting $row */
            $row = $collection->getNewEmptyItem();
        }

        $row->setData('scope', $scope);
        $row->setData('scope_id', $scopeId);
        $row->setData('path', $path);
        $row->setData('value', $value);
        $row->save();

        $cacheKey = $this->cacheKey($scope, $scopeId);
        unset($this->resolvedByScope[$cacheKey]);
    }

    /**
     * Decide whether a path is global or store-scoped.
     *
     * @param string $path
     * @return bool
     */
    private function isGlobalConfig(string $path): bool
    {
        return str_starts_with($path, 'elxchatbot/feed/')
            || str_starts_with($path, 'elxchatbot/global/');
    }

    /**
     * Clear storefront HTML caches after a settings change.
     *
     * Settings are read from the table, not from a Magento cache. Only cached
     * pages can be stale, because they hold the chatbot script tag (added on
     * connect, removed on disconnect or when the switch is off).
     *
     * @return void
     */
    private function invalidateCache(): void
    {
        foreach (['block_html', 'full_page'] as $type) {
            try {
                $this->cacheTypeList->cleanType($type);
            } catch (\Throwable $e) {
                // A disabled cache type has nothing to clear.
            }
        }
    }

    /**
     * Build a string-safe cache key for the per-scope resolution map.
     *
     * @param string $scope
     * @param int $scopeId
     * @return string
     */
    private function cacheKey(string $scope, int $scopeId): string
    {
        return self::CACHE_TAG_PREFIX . $scope . '_' . $scopeId;
    }
}
