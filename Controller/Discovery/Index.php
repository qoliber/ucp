<?php

/**
 * Qoliber Open Source Software
 *
 * @package   Qoliber_Ucp
 * @copyright Copyright (c) 2026 Qoliber (https://qoliber.com)
 * @license   MIT, see LICENSE.md
 */

declare(strict_types=1);

namespace Qoliber\Ucp\Controller\Discovery;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;
use Qoliber\Ucp\Model\Config;
use Qoliber\Ucp\Model\GuestCatalogPolicy;
use Qoliber\Ucp\Model\Protocol;
use Qoliber\Ucp\Model\ProtocolException;

class Index implements HttpGetActionInterface
{
    /**
     * Initialize the catalog collaborators.
     *
     * @param JsonFactory $json
     * @param StoreManagerInterface $stores
     * @param Config $config
     * @param Protocol $protocol
     * @param GuestCatalogPolicy $policy
     */
    public function __construct(
        private readonly JsonFactory $json,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Protocol $protocol,
        private readonly GuestCatalogPolicy $policy,
    ) {
    }
    /**
     * Render discovery for the current enabled HTTPS store view.
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'no-store', true);
        $store = $this->stores->getStore();
        if (!$this->config->isEnabled((int) $store->getId())) {
            return $result
                ->setHttpResponseCode(404)
                ->setData(['code' => 'disabled', 'content' => 'UCP catalog is disabled.']);
        }
        try {
            $this->policy->assertPublic((int) $store->getId());
            return $result->setData(
                $this->protocol->profile(
                    rtrim($store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_LINK, true), '/') .
                        '/ucp',
                ),
            );
        } catch (ProtocolException $error) {
            return $result
                ->setHttpResponseCode($error->httpStatus)
                ->setData(['code' => $error->protocolCode, 'content' => $error->getMessage()]);
        }
    }
}
