<?php

declare(strict_types=1);

namespace Elx\Chatbot\Model;

use DateTime;
use Exception;
use Elx\Chatbot\Api\OrderInterface;
use Magento\Directory\Model\CountryFactory;
use Magento\Framework\Phrase;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Shipping\Helper\Data as ShippingHelper;

class OrderRepository implements OrderInterface
{
    /**
     * @param CollectionFactory $orderCollectionFactory
     * @param CountryFactory $countryFactory
     * @param ShippingHelper $shippingHelper
     */
    public function __construct(
        private readonly CollectionFactory $orderCollectionFactory,
        private readonly CountryFactory $countryFactory,
        private readonly ShippingHelper $shippingHelper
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
            // An order number alone is easy to guess, so it must come with the
            // email the order was placed with. A wrong email gets the same answer
            // as a missing order, so the reply never confirms an order exists.
            if ($email === '') {
                return [
                    'success' => false,
                    'message' => 'An "email" is required with "order_id".',
                ];
            }

            $order = $this->findOrderByIncrementId($orderId);

            if (!$order || !$this->emailMatches($order, $email)) {
                return [
                    'success' => false,
                    'message' => 'Order not found for the provided order_id.',
                ];
            }

            return $this->formatOrder($order);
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
     * Whether the order was placed with this email (case-insensitive).
     *
     * @param Order $order
     * @param string $email
     * @return bool
     */
    private function emailMatches(Order $order, string $email): bool
    {
        $orderEmail = trim((string) $order->getCustomerEmail());

        return $orderEmail !== '' && strcasecmp($orderEmail, $email) === 0;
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
        $currency = (string) ($order->getOrderCurrencyCode() ?: $order->getGlobalCurrencyCode());

        return [
            'order_id'         => (int) $order->getId(),
            'order_name'       => '#' . $order->getIncrementId(),
            'customer_email'   => (string) $order->getCustomerEmail(),
            'order_status'     => $this->statusLabel($order),
            'created_at'       => $this->formatDate((string) $order->getCreatedAt()),
            'subtotal_price'   => number_format((float) $order->getSubtotal(), 4, '.', '') . ' ' . $currency,
            'payment_status'   => $this->getPaymentStatus($order),
            'is_refundable'    => (bool) $order->canCreditmemo(),
            'shipping_address' => $this->formatShippingAddress($order),
            'zip'              => $this->getZipCode($order),
            'line_items'       => $this->buildLineItems($order),
            'tracking_info'    => $this->buildTrackingInfo($order),
            'cancelled_at'     => $order->getState() === Order::STATE_CANCELED
                ? $this->formatDate((string) $order->getUpdatedAt())
                : null,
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
                'id'         => (string) $item->getItemId(),
                'product_id' => (string) $item->getProductId(),
                'name'       => (string) $item->getName(),
                'quantity'   => (int) $item->getQtyOrdered(),
                'price'      => number_format((float) $item->getPrice(), 2, '.', ''),
                'sku'        => (string) $item->getSku(),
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
                    'tracking_number'  => (string) $track->getTrackNumber(),
                    'tracking_carrier' => (string) ($track->getCarrierCode() ?: ''),
                    'tracking_link'    => $this->trackingLink($track),
                    'date_created'     => $this->formatDate((string) $shipment->getCreatedAt()),
                    'shipping_method'  => (string) ($order->getShippingDescription() ?: ''),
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
            $addressParts[] = $this->countryName((string) $shipping->getCountryId());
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
     * Status label, such as Pending or Complete.
     */
    private function statusLabel(Order $order): string
    {
        $label = $order->getStatusLabel();
        if ($label instanceof Phrase) {
            $label = $label->render();
        }

        $label = trim((string) $label);

        return $label !== '' ? $label : (string) $order->getStatus();
    }

    /**
     * Country name for an ISO code. Falls back to the code.
     */
    private function countryName(string $countryId): string
    {
        $country = $this->countryFactory->create()->loadByCode($countryId);
        $name = trim((string) $country->getName());

        return $name !== '' ? $name : $countryId;
    }

    /**
     * Carrier URL when Magento stored one, otherwise the shipment tracking page.
     */
    private function trackingLink(Track $track): string
    {
        $url = trim((string) $track->getData('url'));
        if ($url !== '') {
            return $url;
        }

        try {
            return (string) $this->shippingHelper->getTrackingPopupUrlBySalesModel($track);
        } catch (Exception $e) {
            return '';
        }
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
