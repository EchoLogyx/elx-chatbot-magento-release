<?php

declare(strict_types=1);

namespace Elx\Chatbot\Block\Adminhtml\Index;

use Elx\Chatbot\Model\Endpoints;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class Form extends Template
{
    private const XML_PATH_SECRET_KEY = 'elxchatbot/registration/secret_key';

    /**
     * @param Context $context
     * @param SettingsRepository $settingsRepository
     * @param Endpoints $endpoints
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly SettingsRepository $settingsRepository,
        private readonly Endpoints $endpoints,
        array $data = []
    ) {
        parent::__construct($context, $data);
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
     * Returns true when the store is already connected.
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->getSavedSecretKey() !== '';
    }

    /**
     * Returns URL for the AJAX save action.
     *
     * @return string
     */
    public function getSaveUrl(): string
    {
        return $this->getUrl('elxchatbot/index/save');
    }

    /**
     * Returns URL for the ELX Chatbot dashboard.
     *
     * @return string
     */
    public function getDashboardUrl(): string
    {
        return $this->endpoints->getDashboardUrl();
    }
}
