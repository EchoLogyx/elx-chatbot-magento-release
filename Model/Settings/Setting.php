<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model\Settings;

use Magento\Framework\Model\AbstractModel;

class Setting extends AbstractModel
{
    /**
     * @inheritDoc
     */
    protected function _construct(): void
    {
        $this->_init(\Elx\Chatbot\Model\Settings\ResourceModel\Setting::class);
    }
}
