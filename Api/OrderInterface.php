<?php

declare(strict_types=1);

namespace Elx\Chatbot\Api;

interface OrderInterface
{
    /**
     * Get order details.
     *
     * Accepts either an "order_id" (increment ID) to return a single order,
     * or an "email" to return all orders associated with that email.
     * Exactly one of the two must be provided.
     *
     * @param string|null $orderId
     * @param string|null $email
     * @return mixed
     */
    public function getOrder(?string $orderId = null, ?string $email = null);
}
