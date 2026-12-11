<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model\Config\Backend;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * Translates the user-facing feed interval into the cron expression that
 * the core cron runner picks up. Called from SaveInterval controller;
 * no longer extends Magento's `Value` because the source of truth moved
 * from `core_config_data` (system config) into the custom
 * `elxchatbot_settings` table handled by `SettingsRepository`.
 */
class Cron
{
    private const CRON_STRING_PATH =
        'crontab/default/jobs/elx_chatbot_feed_generate/schedule/cron_expr';

    private const CRON_MAP = [
        'hourly' => '0 * * * *',
        'daily'  => '0 0 * * *',
    ];

    private const CRON_DEFAULT = '0 0 * * *';

    /**
     * @param WriterInterface $configWriter
     */
    public function __construct(
        private readonly WriterInterface $configWriter
    ) {
    }

    /**
     * Translate the interval to a cron expression and persist it.
     *
     * @param string $interval
     * @return void
     * @throws LocalizedException
     */
    public function syncFromInterval(string $interval): void
    {
        $expression = self::CRON_MAP[$interval] ?? self::CRON_DEFAULT;

        try {
            $this->configWriter->save(self::CRON_STRING_PATH, $expression);
        } catch (\Exception $e) {
            throw new LocalizedException(__('Unable to save cron expression.'));
        }
    }
}
