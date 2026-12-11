<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Index;

use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Save the product attribute that stores how many catalog units one sale includes.
 */
class SaveSaleQty extends Action
{
    /**
     * Authorization resource.
     */
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';

    private const XML_PATH_SALE_QTY_ATTRIBUTE = 'elxchatbot/feed/sale_qty_attribute';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param SettingsRepository $settingsRepository
     * @param EavConfig $eavConfig
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SettingsRepository $settingsRepository,
        private readonly EavConfig $eavConfig
    ) {
        parent::__construct($context);
    }

    /**
     * Persist the sale-quantity attribute code used when the feed price is calculated.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        try {
            $code = strtolower(trim((string)$this->getRequest()->getParam('sale_qty_attribute')));

            if ($code !== '' && !preg_match('/^[a-z][a-z0-9_]{0,59}$/', $code)) {
                return $result->setData([
                    'success' => false,
                    'message' => __('Enter a product attribute code, such as measurement_sold_in_size.'),
                ]);
            }

            if ($code !== '' && !$this->attributeExists($code)) {
                return $result->setData([
                    'success' => false,
                    'message' => __('No product attribute exists with that code.'),
                ]);
            }

            $this->settingsRepository->saveDefault(self::XML_PATH_SALE_QTY_ATTRIBUTE, $code);

            return $result->setData([
                'success' => true,
                'message' => $code === ''
                    ? __('Sale quantity attribute cleared. Feed prices use the catalog price.')
                    : __('Sale quantity attribute saved. Regenerate the product feed to apply it.'),
            ]);
        } catch (\Exception $e) {
            return $result->setData([
                'success' => false,
                'message' => __('Error: %1', $e->getMessage()),
            ]);
        }
    }

    /**
     * Whether the catalog has a product attribute with this code.
     *
     * @param string $code
     * @return bool
     */
    private function attributeExists(string $code): bool
    {
        try {
            $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);
        } catch (\Exception $e) {
            return false;
        }

        return $attribute && (bool)$attribute->getAttributeId();
    }
}
