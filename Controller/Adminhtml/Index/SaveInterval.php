<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Index;

use Elx\Chatbot\Model\Config\Backend\Cron as CronBackend;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Save the user-facing feed update interval and translate it into a cron expression.
 */
class SaveInterval extends Action
{
    /**
     * Authorization resource.
     */
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';

    private const XML_PATH_UPDATE_INTERVAL = 'elxchatbot/feed/update_interval';
    private const ALLOWED_INTERVALS = ['hourly', 'daily'];

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param SettingsRepository $settingsRepository
     * @param CronBackend $cronBackend
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SettingsRepository $settingsRepository,
        private readonly CronBackend $cronBackend
    ) {
        parent::__construct($context);
    }

    /**
     * Persist the chosen update interval and resync the cron expression.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        try {
            $interval = trim((string)$this->getRequest()->getParam('update_interval'));

            if (!in_array($interval, self::ALLOWED_INTERVALS, true)) {
                return $result->setData([
                    'success' => false,
                    'message' => __('Invalid interval value.'),
                ]);
            }

            $this->settingsRepository->saveDefault(self::XML_PATH_UPDATE_INTERVAL, $interval);
            $this->cronBackend->syncFromInterval($interval);

            return $result->setData([
                'success' => true,
                'message' => __('Update interval saved.'),
            ]);
        } catch (\Exception $e) {
            return $result->setData([
                'success' => false,
                'message' => __('Error: %1', $e->getMessage()),
            ]);
        }
    }
}
