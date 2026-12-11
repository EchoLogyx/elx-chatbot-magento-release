<?php

declare(strict_types=1);

namespace Elx\Chatbot\Api;

interface OrderInterface
{
    /**
     * Get order details.
     *
     * An order id with the email it was placed with returns one order object.
     * An email alone returns every matching order in that same object shape.
     * An order id without an email, an order id whose email does not match,
     * a lookup with neither value, or no match returns success=false and a
     * message.
     *
     * @param string|null $orderId
     * @param string|null $email
     * @return mixed
     */
    public function getOrder(?string $orderId = null, ?string $email = null);
}
