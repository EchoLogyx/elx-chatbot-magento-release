<?php

declare(strict_types=1);

namespace Elx\Chatbot\Block\Adminhtml\Index;

use Elx\Chatbot\Model\FeedGenerator;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Store\Model\ScopeInterface;

class Info extends Template
{
    private const XML_PATH_UPDATE_INTERVAL = 'elxchatbot/feed/update_interval';
    private const XML_PATH_SALE_QTY_ATTRIBUTE = 'elxchatbot/feed/sale_qty_attribute';
    private const XML_PATH_SECRET_KEY      = 'elxchatbot/registration/secret_key';
    private const XML_PATH_BOT_ID          = 'elxchatbot/registration/bot_id';
    private const XML_PATH_SCRIPT_ENABLED  = 'elxchatbot/registration/script_enabled';

    /**
     * @param Context $context
     * @param SettingsRepository $settingsRepository
     * @param FeedGenerator $feedGenerator
     * @param FileDriver $fileDriver
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly SettingsRepository $settingsRepository,
        private readonly FeedGenerator $feedGenerator,
        private readonly FileDriver $fileDriver,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Returns the store name from configuration.
     *
     * @return string
     */
    public function getStoreName(): string
    {
        return (string)$this->_scopeConfig->getValue(
            'general/store_information/name',
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Returns the general contact owner name from configuration.
     *
     * @return string
     */
    public function getOwnerName(): string
    {
        return (string)$this->_scopeConfig->getValue(
            'trans_email/ident_general/name',
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Returns the general contact email from configuration.
     *
     * @return string
     */
    public function getContactEmail(): string
    {
        return (string)$this->_scopeConfig->getValue(
            'trans_email/ident_general/email',
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Returns the base currency code from configuration.
     *
     * @return string
     */
    public function getDefaultCurrency(): string
    {
        return (string)$this->_scopeConfig->getValue(
            'currency/options/base',
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Returns absolute filesystem path to the product feed file.
     *
     * @return string
     * @throws FileSystemException
     */
    private function getFeedPath(): string
    {
        return $this->feedGenerator->getFeedFilePath();
    }

    /**
     * Returns true if the product feed file exists.
     *
     * @return bool
     */
    public function isFeedAvailable(): bool
    {
        try {
            return $this->fileDriver->isExists($this->getFeedPath());
        } catch (FileSystemException $e) {
            return false;
        }
    }

    /**
     * Returns the public URL to the product feed JSON file.
     *
     * @return string
     */
    public function getFeedUrl(): string
    {
        return $this->feedGenerator->getFeedUrl();
    }

    /**
     * Returns a human-readable string describing when the feed was last generated.
     *
     * @return string
     */
    public function getLastUpdated(): string
    {
        if (!$this->isFeedAvailable()) {
            return (string)__('Never Generated');
        }

        try {
            $mtime = $this->fileDriver->stat($this->getFeedPath())['mtime'] ?? 0;
        } catch (FileSystemException $e) {
            return (string)__('Never Generated');
        }

        $diff = time() - (int)$mtime;

        if ($diff < 60) {
            return $diff . ' ' . __('seconds ago');
        } elseif ($diff < 3600) {
            return floor($diff / 60) . ' ' . __('minute(s) ago');
        } elseif ($diff < 86400) {
            return floor($diff / 3600) . ' ' . __('hour(s) ago');
        }

        return floor($diff / 86400) . ' ' . __('day(s) ago');
    }

    /**
     * Returns the configured update interval (hourly or daily).
     *
     * @return string
     */
    public function getUpdateInterval(): string
    {
        $value = $this->settingsRepository->getValue(self::XML_PATH_UPDATE_INTERVAL);

        return $value !== '' ? $value : 'daily';
    }

    /**
     * Returns available update interval options.
     *
     * @return array
     */
    public function getUpdateIntervalOptions(): array
    {
        return [
            'hourly' => __('Hourly'),
            'daily'  => __('Daily'),
        ];
    }

    /**
     * Returns URL for the manual feed generate action.
     *
     * @return string
     */
    public function getGenerateFeedUrl(): string
    {
        return $this->getUrl('elxchatbot/feed/generate');
    }

    /**
     * Returns URL for the save interval AJAX action.
     *
     * @return string
     */
    public function getSaveIntervalUrl(): string
    {
        return $this->getUrl('elxchatbot/index/saveInterval');
    }

    /**
     * Product attribute code that stores how many units one sale includes.
     *
     * @return string
     */
    public function getSaleQtyAttribute(): string
    {
        return $this->settingsRepository->getValue(self::XML_PATH_SALE_QTY_ATTRIBUTE);
    }

    /**
     * Returns URL for saving the sale quantity attribute code.
     *
     * @return string
     */
    public function getSaveSaleQtyUrl(): string
    {
        return $this->getUrl('elxchatbot/index/saveSaleQty');
    }

    /**
     * The storefront script is on unless an admin has turned the switch off.
     */
    public function isScriptEnabled(): bool
    {
        return $this->settingsRepository->getValue(self::XML_PATH_SCRIPT_ENABLED) !== '0';
    }

    /**
     * Returns URL for the storefront script switch.
     */
    public function getSaveScriptUrl(): string
    {
        return $this->getUrl('elxchatbot/index/saveScript');
    }

    /**
     * Returns URL for the API credentials save action.
     *
     * @return string
     */
    public function getApiCredentialsSaveUrl(): string
    {
        return $this->getUrl('elxchatbot/order/savecredentials');
    }

    /**
     * Returns URL for replacing the connected ELX secret.
     *
     * @return string
     */
    public function getUpdateSecretUrl(): string
    {
        return $this->getUrl('elxchatbot/index/secret');
    }

    /**
     * Returns URL for disconnecting the store from ELX Chatbot.
     *
     * @return string
     */
    public function getDisconnectUrl(): string
    {
        return $this->getUrl('elxchatbot/index/disconnect');
    }

    /**
     * Returns the currently saved secret key.
     *
     * @return string
     */
    public function getSavedSecretKey(): string
    {
        return $this->settingsRepository->getValue(self::XML_PATH_SECRET_KEY);
    }

    /**
     * The ELX bot this store is connected to, as ELX returned it on connect.
     *
     * @return string
     */
    public function getBotId(): string
    {
        return $this->settingsRepository->getValue(self::XML_PATH_BOT_ID);
    }

    /**
     * Returns true when the store is already connected.
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->getSavedSecretKey() !== '';
    }
}
