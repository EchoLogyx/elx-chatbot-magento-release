<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model\Settings\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class Setting extends AbstractDb
{
    /**
     * @inheritDoc
     */
    protected function _construct(): void
    {
        $this->_init('elxchatbot_settings', 'setting_id');
    }
}
