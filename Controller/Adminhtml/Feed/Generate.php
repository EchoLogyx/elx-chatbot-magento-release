<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Feed;

use Elx\Chatbot\Model\FeedGenerator;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Config\Model\ResourceModel\Config;
use Magento\Framework\App\Config\ScopeConfigInterface as ScopeConfig;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Class Generate
 *
 * Controller responsible for generating the product feed and pushing it
 * to the third-party chatbot feed ingestion endpoint via AJAX.
 */
class Generate extends Action
{
    /**
     * Authorization resource.
     */
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';

    /**
     * System config paths for the third-party feed ingestion endpoint.
     */
    private const XML_PATH_BOT_ID     = 'elxchatbot/registration/bot_id';
    private const XML_PATH_SECRET_KEY = 'elxchatbot/registration/secret_key';

    /**
     * @param Context $context
     * @param FeedGenerator $feedGenerator
     * @param JsonFactory $resultJsonFactory
     * @param Curl $curl
     * @param StoreManagerInterface $storeManager
     * @param Config $configResource
     * @param SettingsRepository $settingsRepository
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly FeedGenerator $feedGenerator,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Curl $curl,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $configResource,
        private readonly SettingsRepository $settingsRepository,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Generate the product feed, returning JSON for AJAX or redirecting otherwise.
     *
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $isAjax = $this->getRequest()->isAjax()
            || $this->getRequest()->getParam('isAjax')
            || $this->getRequest()->getHeader('X-Requested-With') === 'XMLHttpRequest';

        try {
            $this->feedGenerator->generate();

            if ($isAjax) {
                $remoteResponse = $this->pushFeedToThirdParty();

                return $this->resultJsonFactory->create()->setData([
                    'success' => true,
                    'message' => __('Feed generated successfully.'),
                    'remote' => $remoteResponse,
                ]);
            }

            $this->messageManager->addSuccessMessage(__('Feed generated successfully.'));

        } catch (\Exception $e) {
            if ($isAjax) {
                return $this->resultJsonFactory->create()->setData([
                    'success' => false,
                    'message' => $e->getMessage()
                ]);
            }

            $this->messageManager->addErrorMessage($e->getMessage());
        }

        return $this->_redirect('elxchatbot/index/index');
    }

    /**
     * Push the generated feed URL to the third-party ingestion endpoint.
     *
     * @return array{
     *     success: bool,
     *     status: int,
     *     body: string,
     *     error?: string
     * }
     */
    private function pushFeedToThirdParty(): array
    {
        $endpoint = 'https://laravel-plugin.elxchatbot.ai/api/v1/feed';
        $baseUrl = $this->getBaseUrl();
        $feedurl = $baseUrl.'feeds/feed.json';
        $payload = [
            'url' => (string)$feedurl,
            'urlkey' => (string)$this->settingsRepository->getValue(self::XML_PATH_SECRET_KEY),
            'primary_domain' => $baseUrl,
            'bot_id' => (string)$this->settingsRepository->getValue(self::XML_PATH_BOT_ID),
        ];

        // Log the payload values before validation so we can diagnose missing config
        $this->logger->info('ELX Chatbot feed: payload before validation', [
            'endpoint' => $endpoint,
            'payload'  => $this->sanitizePayload($payload),
        ]);

        if ($endpoint === '' || in_array('', $payload, true)) {
            $emptyFields = array_keys(array_filter($payload, fn($v) => $v === ''));
            $this->logger->warning('ELX Chatbot feed: aborting – empty fields detected', [
                'empty_fields' => $emptyFields,
            ]);

            return [
                'success' => false,
                'status' => 0,
                'body' => '',
                'error' => __(
                    'Third-party feed endpoint is not fully configured. Empty fields: %1',
                    implode(', ', $emptyFields)
                ),
            ];
        }

        try {
            $jsonPayload = $this->encodeJson($payload);

            $this->logger->info('ELX Chatbot feed ingestion request', [
                'endpoint' => $endpoint,
                'method'   => 'POST',
                'headers'  => [
                    'Accept'       => 'application/json',
                    'Content-Type' => 'application/json',
                ],
                'payload'  => $this->sanitizePayload($payload),
            ]);

            $this->curl->addHeader('Content-Type', 'application/json');
            $this->curl->addHeader('Accept', 'application/json');
            $this->curl->setTimeout(30);
            $this->curl->setOption(CURLOPT_CONNECTTIMEOUT, 10);
            $this->curl->setOption(CURLOPT_FOLLOWLOCATION, true);
            $this->curl->setOption(CURLOPT_MAXREDIRS, 10);
            $this->curl->setOption(CURLOPT_CUSTOMREQUEST, 'POST');
            $this->curl->setOption(CURLOPT_POSTFIELDS, $jsonPayload);

            $startTime = microtime(true);
            $this->curl->get($endpoint);
            $durationMs = (int)round((microtime(true) - $startTime) * 1000);

            $status = (int)$this->curl->getStatus();
            $body = (string)$this->curl->getBody();
            $respone = json_decode($this->curl->getBody());
            $success = $status >= 200 && $status < 300;

            $this->logger->info('ELX Chatbot feed ingestion response', [
                'endpoint'    => $endpoint,
                'status'      => $status,
                'duration_ms' => $durationMs,
                'success'     => $success,
                'body'        => $body,
            ]);

            if (isset($respone->success) && $respone->success !== true) {
                $this->configResource->deleteConfig(
                    self::XML_PATH_SECRET_KEY,
                    ScopeConfig::SCOPE_TYPE_DEFAULT,
                    0
                );
            }

            return [
                'success' => $success,
                'status' => $status,
                'body' => $body,
            ];
        } catch (\Exception $e) {
            $this->logger->error('ELX Chatbot feed ingestion error', [
                'endpoint' => $endpoint,
                'message'  => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status' => 0,
                'body' => '',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Strip sensitive values before logging the payload.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        foreach (['urlkey', 'secret_key', 'access_token'] as $key) {
            if (isset($payload[$key]) && $payload[$key] !== '') {
                $payload[$key] = '[redacted]';
            }
        }

        return $payload;
    }

    /**
     * Encode a value as JSON, returning an empty object string on failure.
     *
     * @param array<string, mixed> $value
     */
    private function encodeJson(array $value): string
    {
        $encoded = json_encode($value);
        return $encoded === false ? '{}' : $encoded;
    }

    /**
     * Get the unsecure store base URL with trailing slash.
     */
    private function getBaseUrl(): string
    {
        try {
            return rtrim((string)$this->storeManager->getStore()->getBaseUrl(), '/').'/';
        } catch (NoSuchEntityException $e) {
            return '';
        }
    }
}
