<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Controller\Catalog;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;
use Qoliber\Ucp\Model\Config;
use Qoliber\Ucp\Model\Catalog;
use Qoliber\Ucp\Model\Protocol;
use Qoliber\Ucp\Model\ProtocolException;
use Qoliber\Ucp\Model\InputValidator;
use Qoliber\Ucp\Model\RequestValidationException;
use Psr\Log\LoggerInterface;

abstract class AbstractCatalog implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Initialize the catalog collaborators.
     *
     * @param \Magento\Framework\App\Request\Http $request
     * @param JsonFactory $json
     * @param StoreManagerInterface $stores
     * @param Config $config
     * @param Catalog $catalog
     * @param Protocol $protocol
     * @param InputValidator $validator
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly \Magento\Framework\App\Request\Http $request,
        private readonly JsonFactory $json,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Catalog $catalog,
        private readonly Protocol $protocol,
        private readonly InputValidator $validator,
        private readonly LoggerInterface $logger,
    ) {
    }
    /**
     * Identify the catalog operation served by this controller.
     *
     * @return string
     */
    abstract protected function operation(): string;
    /**
     * Return no CSRF exception for anonymous public catalog reads.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }
    /**
     * Allow public reads that do not mutate cart or session state.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // These anonymous operations read public catalog data and never mutate a session, cart or order.
        return true;
    }
    /**
     * Negotiate a catalog request and render sanitized protocol responses.
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        $result = $this->json
            ->create()
            ->setHeader('Cache-Control', 'no-store', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true);
        $storeId = (int) $this->stores->getStore()->getId();
        $capability = $this->operation() === 'search' ? Protocol::SEARCH : Protocol::LOOKUP;
        if (!$this->config->isEnabled($storeId)) {
            return $result
                ->setHttpResponseCode(404)
                ->setData(['code' => 'disabled', 'content' => 'UCP catalog is disabled.']);
        }
        try {
            $this->protocol->negotiate(
                $this->readHeader('UCP-Agent', 'invalid_profile_url', 'A valid UCP-Agent profile URI is required.'),
                $this->readHeader('Request-Id', 'invalid_request_id', 'A bounded Request-Id header is required.'),
                $this->config->profiles($storeId),
                $capability,
            );
            $this->requireJsonMediaType();
            $input = $this->validator->decode((string) $this->request->getContent());
            return $result->setData($this->catalog->execute($this->operation(), $input, $storeId));
        } catch (ProtocolException $error) {
            if ($error->httpStatus === 200) {
                $metadata =
                    $error->protocolCode === 'capabilities_incompatible'
                        ? [
                            'version' => Protocol::VERSION,
                            'status' => 'error',
                            'capabilities' => new \stdClass(),
                        ]
                        : $this->protocol->metadata($capability, false);
                return $result->setData([
                    'ucp' => $metadata,
                    'messages' => [
                        [
                            'type' => 'error',
                            'code' => $error->protocolCode,
                            'content' => $error->getMessage(),
                            'severity' => 'unrecoverable',
                        ],
                    ],
                ]);
            }
            return $result
                ->setHttpResponseCode($error->httpStatus)
                ->setData(['code' => $error->protocolCode, 'content' => $error->getMessage()]);
        } catch (RequestValidationException $error) {
            return $result
                ->setHttpResponseCode(400)
                ->setData(['code' => 'invalid_request', 'content' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('UCP public catalog request failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'code' => 'internal_error',
                'content' => 'Catalog request could not be completed.',
            ]);
        }
    }

    /**
     * Reject catalog requests whose media type is not JSON.
     *
     * @return void
     * @throws ProtocolException
     */
    private function requireJsonMediaType(): void
    {
        $contentType = $this->readHeader('Content-Type', 'invalid_request', 'A valid Content-Type header is required.');
        $mediaType = trim(explode(';', $contentType, 2)[0]);
        if (strcasecmp($mediaType, 'application/json') !== 0) {
            throw new ProtocolException('unsupported_media_type', 'Use application/json.', 415);
        }
    }

    /**
     * Translate malformed client header values without logging a server failure.
     *
     * @param string $name
     * @param string $code
     * @param string $message
     * @return string
     * @throws ProtocolException
     */
    private function readHeader(string $name, string $code, string $message): string
    {
        try {
            return (string) $this->request->getHeader($name);
        } catch (\Laminas\Http\Exception\InvalidArgumentException) {
            throw new ProtocolException($code, $message, 400);
        }
    }
}
