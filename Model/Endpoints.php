<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model;

use Magento\Framework\App\DeploymentConfig;

/**
 * Resolves the ELX service URLs.
 *
 * Defaults are the production endpoints. Each URL can be overridden per
 * installation in app/etc/env.php, for example:
 *
 *     'elx_chatbot' => [
 *         'api_base'      => 'http://localhost:8000',
 *         'script_url'    => 'http://localhost:5173/chatBot.js',
 *         'dashboard_url' => 'http://localhost:3000',
 *     ],
 *
 * Empty or non-string values fall back to the production default.
 */
class Endpoints
{
    public const DEFAULT_API_BASE = 'https://laravel-plugin.elxchatbot.ai';
    public const DEFAULT_SCRIPT_URL = 'https://script.elxchatbot.ai/chatBot.js';
    public const DEFAULT_DASHBOARD_URL = 'https://app.elxchatbot.ai';

    private const CONFIG_PATH_API_BASE = 'elx_chatbot/api_base';
    private const CONFIG_PATH_SCRIPT_URL = 'elx_chatbot/script_url';
    private const CONFIG_PATH_DASHBOARD_URL = 'elx_chatbot/dashboard_url';

    private const PATH_STORES = '/api/v1/stores';
    private const PATH_FEED = '/api/v1/feed';

    /**
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig
    ) {
    }

    /**
     * Base URL of the ELX middleware API, without trailing slash.
     *
     * @return string
     */
    public function getApiBase(): string
    {
        return $this->resolve(self::CONFIG_PATH_API_BASE, self::DEFAULT_API_BASE);
    }

    /**
     * Store registration / update endpoint (PUT).
     *
     * @return string
     */
    public function getRegisterUrl(): string
    {
        return $this->getApiBase() . self::PATH_STORES;
    }

    /**
     * Feed ingestion endpoint (POST).
     *
     * @return string
     */
    public function getFeedUrl(): string
    {
        return $this->getApiBase() . self::PATH_FEED;
    }

    /**
     * Storefront chatbot loader script URL, without query string.
     *
     * @return string
     */
    public function getScriptUrl(): string
    {
        return $this->resolve(self::CONFIG_PATH_SCRIPT_URL, self::DEFAULT_SCRIPT_URL);
    }

    /**
     * ELX dashboard URL, without trailing slash.
     *
     * @return string
     */
    public function getDashboardUrl(): string
    {
        return $this->resolve(self::CONFIG_PATH_DASHBOARD_URL, self::DEFAULT_DASHBOARD_URL);
    }

    /**
     * Read a URL from env.php, falling back to the default when missing, empty or unreadable.
     *
     * @param string $path
     * @param string $default
     * @return string
     */
    private function resolve(string $path, string $default): string
    {
        try {
            $value = $this->deploymentConfig->get($path);
        } catch (\Exception $e) {
            return $default;
        }

        if (!is_string($value)) {
            return $default;
        }

        $value = rtrim(trim($value), '/');

        return $value !== '' ? $value : $default;
    }
}
