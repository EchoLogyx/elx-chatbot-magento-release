<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Index;

use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Save extends Action
{
    /**
     * Authorization resource.
     */
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';

    private const DEFAULT_REGISTER_URL = 'https://laravel-plugin.elxchatbot.ai/api/v1/stores';
    private const DEFAULT_CHATBOT_SCRIPT_URL = 'https://script.elxchatbot.ai/chatBot.js';

    private const XML_PATH_SECRET_KEY  = 'elxchatbot/registration/secret_key';
    private const XML_PATH_INSTALL_ID   = 'elxchatbot/registration/install_id';
    private const XML_PATH_BOT_ID       = 'elxchatbot/registration/bot_id';
    private const XML_PATH_SCRIPT_URL   = 'elxchatbot/registration/script_url';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param Curl $curl
     * @param SettingsRepository $settingsRepository
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Curl $curl,
        private readonly SettingsRepository $settingsRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Register the store with ELX Chatbot using the provided secret key.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        try {
            $secretKey = trim((string)$this->getRequest()->getParam('secret_key'));

            if (!$secretKey) {
                return $result->setData([
                    'success' => false,
                    'message' => __('Secret Key is required.'),
                ]);
            }

            $installId = $this->settingsRepository->getValue(self::XML_PATH_INSTALL_ID);

            if (!$installId) {
                $installId = $this->generateUuid();
                $this->settingsRepository->saveDefault(self::XML_PATH_INSTALL_ID, $installId);
            }

            $store         = $this->storeManager->getStore();
            $primaryDomain = $store->getBaseUrl();
            $storeDomain   = $this->extractDomain($primaryDomain);

            $payload = [
                'name'           => $store->getName(),
                'primary_domain' => $primaryDomain,
                'store_domain'   => $storeDomain,
                'store_type'     => 'magento',
                'currency'       => $store->getCurrentCurrencyCode(),
                'store_hash'     => $installId,
                'secret_key'     => $secretKey,
            ];

            $registerUrl = self::DEFAULT_REGISTER_URL;

            $this->logger->info('ELX Chatbot registration API request', [
                'endpoint' => $registerUrl,
                'payload'  => $this->sanitizePayload($payload),
            ]);

            $this->curl->addHeader('Content-Type', 'application/json');
            $this->curl->addHeader('Accept', 'application/json');
            $this->curl->setTimeout(30);
            $this->curl->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
            $this->curl->setOption(CURLOPT_POSTFIELDS, json_encode($payload));
            $this->curl->get($registerUrl);

            $httpStatus   = $this->curl->getStatus();
            $responseBody = $this->curl->getBody();
            $responseData = json_decode($responseBody, true) ?? [];

            $this->logger->info('ELX Chatbot registration API response', [
                'endpoint' => $registerUrl,
                'status'   => $httpStatus,
                'body'     => $responseBody,
            ]);

            if (($httpStatus === 200 || $httpStatus === 201)
                && (!isset($responseData['success']) || $responseData['success'] === true)
            ) {
                $this->settingsRepository->saveValue(self::XML_PATH_SECRET_KEY, $secretKey);

                $botId = $responseData['data']['store']['bot_id'] ?? null;
                if ($botId) {
                    $this->settingsRepository->saveValue(self::XML_PATH_BOT_ID, $botId);
                    $this->settingsRepository->saveValue(
                        self::XML_PATH_SCRIPT_URL,
                        self::DEFAULT_CHATBOT_SCRIPT_URL . '?botid=' . $botId
                    );
                }

                return $result->setData([
                    'success' => true,
                    'message' => $responseData['message']
                        ?? __('Your store has been successfully connected to ELX Chatbot.'),
                ]);
            }

            $remoteMessage = $this->formatResponseMessage(
                $responseData['message']
                ?? $responseData['error']
                ?? $responseData['errors']
                ?? __('Invalid Secret Key. Please check and try again.')
            );

            return $result->setData([
                'success' => false,
                'message' => $remoteMessage,
            ]);
        } catch (\Throwable $e) {
            $this->logger->critical('ELX Chatbot registration API error', [
                'message'   => $e->getMessage(),
                'exception' => $e,
            ]);

            return $result->setData([
                'success' => false,
                'message' => __('Connection error: %1', $e->getMessage()),
            ]);
        }
    }

    /**
     * Generate a RFC 4122 UUID v4.
     *
     * @return string
     */
    private function generateUuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        $hex[12] = '4';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20)
        );
    }

    /**
     * Remove sensitive values before writing request data to logs.
     *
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
     * Extract the host portion of a URL.
     *
     * @param string $url
     * @return string
     */
    private function extractDomain(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : $url;
    }

    /**
     * Normalize API errors into text that the admin page can render safely.
     *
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
                : (string)__('Invalid Secret Key. Please check and try again.');
        }

        if (is_scalar($message)) {
            return (string)$message;
        }

        return (string)__('Invalid Secret Key. Please check and try again.');
    }
}
