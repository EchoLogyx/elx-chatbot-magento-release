<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model;

use DateTime;
use Exception;
use Elx\Chatbot\Api\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;

class OrderRepository implements OrderInterface
{
    /**
     * @param CollectionFactory $orderCollectionFactory
     */
    public function __construct(
        private readonly CollectionFactory $orderCollectionFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getOrder(?string $orderId = null, ?string $email = null)
    {
        $orderId = $orderId !== null ? trim($orderId) : '';
        $email   = $email !== null ? trim($email) : '';

        if ($orderId === '' && $email === '') {
            return [
                'success' => false,
                'message' => 'Either "order_id" or "email" must be provided.',
            ];
        }

        if ($orderId !== '') {
            $order = $this->findOrderByIncrementId($orderId);

            if (!$order) {
                return [
                    'success' => false,
                    'message' => 'Order not found for the provided order_id.',
                ];
            }

            return [
                'success' => true,
                'order'   => $this->formatOrder($order),
            ];
        }

        $orders = $this->findOrdersByEmail($email);

        if (empty($orders)) {
            return [
                'success' => false,
                'message' => 'No orders found for the provided email.',
            ];
        }

        $formatted = [];
        foreach ($orders as $order) {
            $formatted[] = $this->formatOrder($order);
        }

        return [
            'success' => true,
            'count'   => count($formatted),
            'orders'  => $formatted,
        ];
    }

    /**
     * Find an order by its increment ID.
     *
     * @param string $orderId
     * @return Order|null
     */
    private function findOrderByIncrementId(string $orderId): ?Order
    {
        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('increment_id', $orderId);

        /** @var Order $order */
        $order = $collection->getFirstItem();

        return ($order && $order->getId()) ? $order : null;
    }

    /**
     * Find all orders associated with a customer email, newest first.
     *
     * @param string $email
     * @return Order[]
     */
    private function findOrdersByEmail(string $email): array
    {
        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('customer_email', $email);
        $collection->setOrder('created_at', 'DESC');

        return $collection->getItems();
    }

    /**
     * Format a single order into the API response payload.
     *
     * @param Order $order
     * @return array
     */
    private function formatOrder(Order $order): array
    {
        return [
            'order_id'         => (int)$order->getId(),
            'order_name'       => '#' . $order->getIncrementId(),
            'customer_email'   => $order->getCustomerEmail(),
            'order_status'     => $order->getStatus(),
            'created_at'       => $this->formatDate((string)$order->getCreatedAt()),
            'subtotal_price'   => $this->formatPrice(
                (float)$order->getSubtotal(),
                (string)$order->getGlobalCurrencyCode()
            ),
            'payment_status'   => $this->getPaymentStatus($order),
            'is_refundable'    => $order->canCreditmemo(),
            'shipping_address' => $this->formatShippingAddress($order),
            'zip'              => $this->getZipCode($order),
            'line_items'       => $this->buildLineItems($order),
            'tracking_info'    => $this->buildTrackingInfo($order),
            'cancelled_at'     => $order->getCancelledAt(),
        ];
    }

    /**
     * Build the line items array from visible order items.
     *
     * @param Order $order
     * @return array
     */
    private function buildLineItems(Order $order): array
    {
        $lineItems = [];

        foreach ($order->getAllVisibleItems() as $item) {
            $lineItems[] = [
                'id'         => (string)$item->getItemId(),
                'product_id' => (string)$item->getProductId(),
                'name'       => $item->getName(),
                'quantity'   => (int)$item->getQtyOrdered(),
                'price'      => number_format((float)$item->getPrice(), 2, '.', ''),
                'sku'        => $item->getSku(),
            ];
        }

        return $lineItems;
    }

    /**
     * Build the tracking information array from shipments.
     *
     * @param Order $order
     * @return array
     */
    private function buildTrackingInfo(Order $order): array
    {
        $trackingInfo = [];

        foreach ($order->getShipmentsCollection() as $shipment) {
            foreach ($shipment->getAllTracks() as $track) {
                $trackingInfo[] = [
                    'tracking_number'  => $track->getTrackNumber(),
                    'tracking_carrier' => $track->getCarrierCode() ?: '',
                    'tracking_link'    => $track->getTrackingUrl() ?: '',
                    'date_created'     => $this->formatDate((string)$shipment->getCreatedAt()),
                    'shipping_method'  => $order->getShippingMethod() ?: '',
                ];
            }
        }

        return $trackingInfo;
    }

    /**
     * Format the shipping address as a comma-separated string.
     *
     * @param Order $order
     * @return string
     */
    private function formatShippingAddress(Order $order): string
    {
        $shipping = $order->getShippingAddress();

        if (!$shipping) {
            return '';
        }

        $addressParts = [];

        if ($shipping->getStreet()) {
            $addressParts[] = implode(', ', $shipping->getStreet());
        }
        if ($shipping->getCity()) {
            $addressParts[] = $shipping->getCity();
        }
        if ($shipping->getRegion()) {
            $addressParts[] = $shipping->getRegion();
        }
        if ($shipping->getCountryId()) {
            $addressParts[] = $shipping->getCountryId();
        }

        return implode(', ', $addressParts);
    }

    /**
     * Get the postcode from the shipping address.
     *
     * @param Order $order
     * @return string
     */
    private function getZipCode(Order $order): string
    {
        $shipping = $order->getShippingAddress();
        return $shipping ? (string)$shipping->getPostcode() : '';
    }

    /**
     * Determine payment status based on total paid.
     *
     * @param Order $order
     * @return string
     */
    private function getPaymentStatus(Order $order): string
    {
        return ($order->getTotalPaid() > 0) ? 'paid' : 'pending';
    }

    /**
     * Format price with currency code.
     *
     * @param float $price
     * @param string $currencyCode
     * @return string
     */
    private function formatPrice(float $price, string $currencyCode): string
    {
        return number_format($price, 2, '.', '') . ' ' . $currencyCode;
    }

    /**
     * Format a date string into a human-readable format.
     *
     * @param string $dateString
     * @return string
     */
    private function formatDate(string $dateString): string
    {
        if (empty($dateString)) {
            return '';
        }
        try {
            return (new DateTime($dateString))->format('D, d M Y H:i:s O');
        } catch (Exception $e) {
            return $dateString;
        }
    }
}
