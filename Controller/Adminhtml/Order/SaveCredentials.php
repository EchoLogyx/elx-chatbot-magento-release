<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Order;

use Elx\Chatbot\Model\Endpoints;
use Elx\Chatbot\Model\Settings\SettingsRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class SaveCredentials extends Action
{
    /**
     * Authorization resource.
     */
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';

    private const XML_PATH_SECRET_KEY  = 'elxchatbot/registration/secret_key';

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param Curl $curl
     * @param LoggerInterface $logger
     * @param SettingsRepository $settingsRepository
     * @param StoreManagerInterface $storeManager
     * @param Endpoints $endpoints
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Curl $curl,
        private readonly LoggerInterface $logger,
        private readonly SettingsRepository $settingsRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly Endpoints $endpoints
    ) {
        parent::__construct($context);
    }

    /**
     * Forward the access token to the 3rd-party store endpoint via PUT.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        try {
            $accessToken = trim((string)$this->getRequest()->getParam('access_token'));

            if ($accessToken === '') {
                return $result->setData([
                    'success' => false,
                    'message' => __('Access Token is required.'),
                ]);
            }

            $secretKey = $this->settingsRepository->getValue(self::XML_PATH_SECRET_KEY);

            if ($secretKey === '') {
                return $result->setData([
                    'success' => false,
                    'message' => __('Store is not connected. Please connect with your secret key first.'),
                ]);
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
                'status'         => true,
                'secret_key'     => $secretKey,
                'access_token'   => $accessToken,
            ];

            $endpointUrl = $this->endpoints->getRegisterUrl();

            $this->logger->info('ELX Chatbot access-token forward', [
                'endpoint' => $endpointUrl,
                'payload'  => $this->sanitizePayload($payload),
            ]);

            // Magento 2.4 equivalent of the user's cURL PUT call:
            //   curl_setopt(..., CURLOPT_CUSTOMREQUEST, 'PUT');
            //   curl_setopt(..., CURLOPT_POSTFIELDS, json_encode($payload));
            //   curl_setopt(..., CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            $this->curl->addHeader('Content-Type', 'application/json');
            $this->curl->addHeader('Accept', 'application/json');
            $this->curl->setTimeout(30);
            $this->curl->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
            $this->curl->setOption(CURLOPT_POSTFIELDS, json_encode($payload));
            $this->curl->get($endpointUrl);

            $httpStatus   = $this->curl->getStatus();
            $responseBody = $this->curl->getBody();

            $this->logger->info('ELX Chatbot access-token response', [
                'endpoint' => $endpointUrl,
                'status'   => $httpStatus,
                'body'     => $responseBody,
            ]);

            $responseData = json_decode((string)$responseBody, true);

            if ($httpStatus >= 200 && $httpStatus < 300
                && !(is_array($responseData) && ($responseData['success'] ?? null) === false)
            ) {
                return $result->setData([
                    'success' => true,
                    'message' => __('Access token forwarded successfully.'),
                ]);
            }

            return $result->setData([
                'success' => false,
                'message' => __(
                    'ELX Chatbot did not accept the access token: %1',
                    $this->remoteMessage($responseData, (int)$httpStatus)
                ),
            ]);
        } catch (\Exception $e) {
            $this->logger->critical('ELX Chatbot SaveCredentials Error', [
                'message' => $e->getMessage(),
            ]);

            return $result->setData([
                'success' => false,
                'message' => __('Could not reach ELX Chatbot (%1). Please try again.', $e->getMessage()),
            ]);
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
        foreach (['secret_key', 'access_token'] as $key) {
            if (isset($payload[$key])) {
                $payload[$key] = '[redacted]';
            }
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
}
