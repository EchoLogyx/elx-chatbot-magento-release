<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Index;

use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Turn the storefront chatbot script on or off.
 */
class SaveScript extends Action
{
    /**
     * Authorization resource.
     */
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';

    private const XML_PATH_SCRIPT_ENABLED = 'elxchatbot/registration/script_enabled';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param SettingsRepository $settingsRepository
     * @param TypeListInterface $cacheTypeList
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SettingsRepository $settingsRepository,
        private readonly TypeListInterface $cacheTypeList
    ) {
        parent::__construct($context);
    }

    /**
     * Persist the switch and drop cached storefront HTML that still contains the script.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        try {
            $enabled = (string) $this->getRequest()->getParam('enabled');

            if (!in_array($enabled, ['0', '1'], true)) {
                return $result->setData([
                    'success' => false,
                    'message' => __('Invalid script status.'),
                ]);
            }

            $this->settingsRepository->saveDefault(self::XML_PATH_SCRIPT_ENABLED, $enabled);
            $this->cacheTypeList->cleanType('block_html');
            $this->cacheTypeList->cleanType('full_page');

            return $result->setData([
                'success' => true,
                'enabled' => $enabled === '1',
                'message' => $enabled === '1'
                    ? __('Storefront script is on.')
                    : __('Storefront script is off.'),
            ]);
        } catch (\Exception $e) {
            return $result->setData([
                'success' => false,
                'message' => __('Error: %1', $e->getMessage()),
            ]);
        }
    }
}
