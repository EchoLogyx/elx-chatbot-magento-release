<?php

declare(strict_types=1);

namespace Elx\Chatbot\Plugin\Webapi;

use Elx\Chatbot\Api\OrderInterface;
use Magento\Framework\Webapi\ServiceOutputProcessor;

/**
 * Magento's REST output processor reindexes every array, which drops the
 * order field names. Return this payload unchanged so it stays a JSON object.
 */
class PreserveOrderResponse
{
    /**
     * @param mixed $data
     * @return mixed
     */
    public function aroundProcess(
        ServiceOutputProcessor $subject,
        callable $proceed,
        $data,
        string $serviceClassName,
        string $serviceMethodName
    ) {
        if ($serviceMethodName === 'getOrder' && is_a($serviceClassName, OrderInterface::class, true)) {
            return $data;
        }

        return $proceed($data, $serviceClassName, $serviceMethodName);
    }
}
