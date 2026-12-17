<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Index;

use Elx\Chatbot\Model\Endpoints;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Secret extends Action
{
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';


    private const XML_PATH_SECRET_KEY = 'elxchatbot/registration/secret_key';
    private const XML_PATH_INSTALL_ID = 'elxchatbot/registration/install_id';
    private const XML_PATH_BOT_ID     = 'elxchatbot/registration/bot_id';
    private const XML_PATH_SCRIPT_URL = 'elxchatbot/registration/script_url';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param Curl $curl
     * @param SettingsRepository $settingsRepository
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     * @param Endpoints $endpoints
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Curl $curl,
        private readonly SettingsRepository $settingsRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
        private readonly Endpoints $endpoints
    ) {
        parent::__construct($context);
    }

    /**
     * Replace the ELX secret on an already connected store.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        try {
            $secretKey = trim((string)$this->getRequest()->getParam('secret_key'));
            if ($secretKey === '') {
                return $result->setData([
                    'success' => false,
                    'message' => __('ELX secret is required.'),
                ]);
            }

            if ($this->settingsRepository->getValue(self::XML_PATH_SECRET_KEY) === '') {
                return $result->setData([
                    'success' => false,
                    'message' => __('Store is not connected. Please connect with your secret key first.'),
                ]);
            }

            $response = $this->putStore($this->storePayload($secretKey));
            if (!$response['ok']) {
                return $result->setData([
                    'success' => false,
                    'message' => $response['message'],
                ]);
            }

            $this->settingsRepository->saveValue(self::XML_PATH_SECRET_KEY, $secretKey);

            $botId = $response['data']['data']['store']['bot_id'] ?? null;
            if (is_string($botId) && $botId !== '') {
                $this->settingsRepository->saveValue(self::XML_PATH_BOT_ID, $botId);
                // The storefront builds the script URL from bot_id; drop any URL an older build saved.
                $this->settingsRepository->deleteValue(self::XML_PATH_SCRIPT_URL);
            }

            return $result->setData([
                'success' => true,
                'message' => __('ELX secret updated.'),
            ]);
        } catch (\Throwable $e) {
            $this->logger->critical('ELX Chatbot secret update error', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            return $result->setData([
                'success' => false,
                'message' => __('An unexpected error occurred.'),
            ]);
        }
    }

    /**
     * @param string $secretKey
     * @return array<string, mixed>
     */
    private function storePayload(string $secretKey): array
    {
        $store = $this->storeManager->getStore();
        $primaryDomain = $store->getBaseUrl();
        $payload = [
            'name'           => $store->getName(),
            'primary_domain' => $primaryDomain,
            'store_domain'   => $this->extractDomain($primaryDomain),
            'store_type'     => 'magento',
            'currency'       => $store->getCurrentCurrencyCode(),
            'status'         => true,
            'secret_key'     => $secretKey,
        ];

        $installId = $this->settingsRepository->getValue(self::XML_PATH_INSTALL_ID);
        if ($installId !== '') {
            $payload['store_hash'] = $installId;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function putStore(array $payload): array
    {
        $this->logger->info('ELX Chatbot secret update request', [
            'endpoint' => $this->endpoints->getRegisterUrl(),
            'payload'  => $this->sanitizePayload($payload),
        ]);

        $this->curl->addHeader('Content-Type', 'application/json');
        $this->curl->addHeader('Accept', 'application/json');
        $this->curl->setTimeout(30);
        $this->curl->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
        $this->curl->setOption(CURLOPT_POSTFIELDS, json_encode($payload));
        $this->curl->get($this->endpoints->getRegisterUrl());

        $httpStatus = $this->curl->getStatus();
        $responseBody = $this->curl->getBody();
        $responseData = json_decode($responseBody, true) ?? [];

        $this->logger->info('ELX Chatbot secret update response', [
            'endpoint' => $this->endpoints->getRegisterUrl(),
            'status'   => $httpStatus,
            'body'     => $responseBody,
        ]);

        $ok = $httpStatus >= 200 && $httpStatus < 300
            && (!isset($responseData['success']) || $responseData['success'] === true);

        return [
            'ok' => $ok,
            'message' => $ok
                ? ''
                : $this->formatResponseMessage(
                    $responseData['message']
                    ?? $responseData['error']
                    ?? $responseData['errors']
                    ?? __('Could not update the ELX secret. HTTP Status: %1', $httpStatus)
                ),
            'data' => is_array($responseData) ? $responseData : [],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        if (isset($payload['secret_key'])) {
            $payload['secret_key'] = '[redacted]';
        }

        return $payload;
    }

    /**
     * @param string $url
     * @return string
     */
    private function extractDomain(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : $url;
    }

    /**
     * @param mixed $message
     * @return string
     */
    private function formatResponseMessage(mixed $message): string
    {
        if ($message instanceof \Stringable) {
            return (string)$message;
        }

        if (is_array($message)) {
            $messages = [];
            array_walk_recursive($message, static function ($item) use (&$messages): void {
                if (is_scalar($item) || $item instanceof \Stringable) {
                    $messages[] = (string)$item;
                }
            });

            return $messages
                ? implode(' ', $messages)
                : (string)__('Could not update the ELX secret.');
        }

        if (is_scalar($message)) {
            return (string)$message;
        }

        return (string)__('Could not update the ELX secret.');
    }
}
