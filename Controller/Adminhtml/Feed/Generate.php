<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Feed;

use Elx\Chatbot\Model\Endpoints;
use Elx\Chatbot\Model\FeedGenerator;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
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
     * @param SettingsRepository $settingsRepository
     * @param LoggerInterface $logger
     * @param Endpoints $endpoints
     */
    public function __construct(
        Context $context,
        private readonly FeedGenerator $feedGenerator,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Curl $curl,
        private readonly StoreManagerInterface $storeManager,
        private readonly SettingsRepository $settingsRepository,
        private readonly LoggerInterface $logger,
        private readonly Endpoints $endpoints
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
                $remote = $this->pushFeedToThirdParty();

                // The feed file is written either way; only report success
                // when ELX Chatbot accepted it, and show its reason when not.
                if ($remote['success']) {
                    $message = __('Product feed updated and sent to ELX Chatbot.');
                } elseif ($remote['status'] === 0) {
                    $message = __('The feed file was generated, but it could not be sent to ELX Chatbot: %1', $remote['message']);
                } else {
                    $message = __('The feed file was generated, but ELX Chatbot did not accept it: %1', $remote['message']);
                }

                return $this->resultJsonFactory->create()->setData([
                    'success' => $remote['success'],
                    'message' => $message,
                    'remote' => ['status' => $remote['status']],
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
     * @return array{success: bool, status: int, message: string}
     */
    private function pushFeedToThirdParty(): array
    {
        $endpoint = $this->endpoints->getFeedUrl();
        $baseUrl = $this->getBaseUrl();
        $payload = [
            'url' => $this->feedGenerator->getFeedUrl(),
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
                'message' => (string)__(
                    'the store is not fully connected. Missing: %1',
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

            $startTime = microtime(true);
            $this->curl->post($endpoint, $jsonPayload);
            $durationMs = (int)round((microtime(true) - $startTime) * 1000);

            $status = (int)$this->curl->getStatus();
            $body = (string)$this->curl->getBody();
            $data = json_decode($body, true);
            $success = $status >= 200 && $status < 300
                && !(is_array($data) && ($data['success'] ?? null) === false);

            $this->logger->info('ELX Chatbot feed ingestion response', [
                'endpoint'    => $endpoint,
                'status'      => $status,
                'duration_ms' => $durationMs,
                'success'     => $success,
                'body'        => $body,
            ]);

            return [
                'success' => $success,
                'status' => $status,
                'message' => $success ? '' : $this->remoteMessage($data, $status),
            ];
        } catch (\Exception $e) {
            $this->logger->error('ELX Chatbot feed ingestion error', [
                'endpoint' => $endpoint,
                'message'  => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status' => 0,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * The reason ELX Chatbot gave, from {message}, {error} or {errors}
     * (Laravel validation), or the HTTP status when the body has none.
     *
     * @param mixed $data Decoded response body
     */
    private function remoteMessage(mixed $data, int $status): string
    {
        if (is_array($data)) {
            $errors = [];
            if (isset($data['errors']) && is_array($data['errors'])) {
                array_walk_recursive($data['errors'], static function ($item) use (&$errors): void {
                    if (is_scalar($item)) {
                        $errors[] = (string)$item;
                    }
                });
            }

            // Laravel's message only summarises the validation errors
            // ("... (and 1 more error)"), so the full list wins.
            if ($errors) {
                return implode(' ', $errors);
            }

            foreach (['message', 'error'] as $key) {
                if (isset($data[$key]) && is_scalar($data[$key]) && trim((string)$data[$key]) !== '') {
                    return trim((string)$data[$key]);
                }
            }
        }

        return (string)__('HTTP status %1', $status);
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
