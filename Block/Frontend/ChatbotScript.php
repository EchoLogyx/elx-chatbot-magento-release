<?php

declare(strict_types=1);

namespace Elx\Chatbot\Block\Frontend;

use Elx\Chatbot\Model\Endpoints;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

class ChatbotScript extends Template
{
    private const XML_PATH_BOT_ID = 'elxchatbot/registration/bot_id';
    private const XML_PATH_SCRIPT_ENABLED = 'elxchatbot/registration/script_enabled';

    /**
     * Render the chatbot loader/script tag on the frontend.
     *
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
     * Return the full chatbot script URL (chatBot.js?botid=...) if a bot_id
     * is configured, otherwise an empty string.
     *
     * The URL is built here on every render rather than read from a saved
     * value, so a script host saved by an older build is never served.
     *
     * @return string
     */
    public function getScriptUrl(): string
    {
        $botId = trim($this->settingsRepository->getValue(self::XML_PATH_BOT_ID));

        if ($botId === '') {
            return '';
        }

        return $this->endpoints->getScriptUrl() . '?botid=' . rawurlencode($botId);
    }

    /**
     * The storefront script is on unless an admin has turned the switch off.
     */
    public function isScriptEnabled(): bool
    {
        return $this->settingsRepository->getValue(self::XML_PATH_SCRIPT_ENABLED) !== '0';
    }

    /**
     * Only render the block when the switch is on and a bot_id is configured.
     *
     * @return string
     */
    protected function _toHtml(): string
    {
        if (!$this->isScriptEnabled() || $this->getScriptUrl() === '') {
            return '';
        }

        return parent::_toHtml();
    }
}
