<?php

declare(strict_types=1);

namespace Elx\Chatbot\Block\Frontend;

use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

class ChatbotScript extends Template
{
    private const XML_PATH_BOT_ID = 'elxchatbot/registration/bot_id';
    private const XML_PATH_SCRIPT_URL = 'elxchatbot/registration/script_url';
    private const DEFAULT_CHATBOT_SCRIPT_URL = 'https://script.elxchatbot.ai/chatBot.js';

    /**
     * Render the chatbot loader/script tag on the frontend.
     *
     * @param Context $context
     * @param SettingsRepository $settingsRepository
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly SettingsRepository $settingsRepository,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return the full chatbot script URL (chatBot.js?botid=...) if a bot_id
     * is configured, otherwise an empty string.
     *
     * @return string
     */
    public function getScriptUrl(): string
    {
        $botId = $this->settingsRepository->getValue(self::XML_PATH_BOT_ID);

        if (!$botId) {
            return '';
        }

        $configuredUrl = $this->settingsRepository->getValue(self::XML_PATH_SCRIPT_URL);

        if ($configuredUrl) {
            return $configuredUrl;
        }

        return self::DEFAULT_CHATBOT_SCRIPT_URL . '?botid=' . $botId;
    }

    /**
     * Only render the block when a bot_id is configured.
     *
     * @return string
     */
    protected function _toHtml(): string
    {
        if ($this->getScriptUrl() === '') {
            return '';
        }

        return parent::_toHtml();
    }
}
