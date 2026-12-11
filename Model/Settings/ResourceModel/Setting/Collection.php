<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model\Settings\ResourceModel\Setting;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Elx\Chatbot\Model\Settings\Setting;

class Collection extends AbstractCollection
{
    /**
     * @inheritDoc
     */
    protected function _construct(): void
    {
        $this->_init(Setting::class, \Elx\Chatbot\Model\Settings\ResourceModel\Setting::class);
    }
}
