<?php

namespace Fatchip\FcKustom\Controller\Admin;

use OxidEsales\Eshop\Core\Registry;

/**
 * Class Kustom_Config for module configuration in OXID backend
 */
class KustomExpressCheckout extends KustomBaseConfig
{

    protected $_sThisTemplate = '@fckustom/admin/fckustom_express_checkout';

    public function render()
    {
        parent::render();

        $this->_aViewData['KustomTmsBaseUrl'] = $this->getKustomTmsBaseUrl();

        return $this->_sThisTemplate;
    }

    /**
     * Generate TMS base URL
     */
    protected function getKustomTmsBaseUrl(): string
    {
        $config = Registry::getConfig();
        $shopUrl = rtrim($config->getSslShopUrl(), '/');
        if (!str_ends_with($shopUrl, 'index.php')) {
            $shopUrl .= '/index.php';
        }

        $shopUrl .= '?cl=KustomShippingService';

        if (method_exists($config, 'mustAddShopIdToRequest') && $config->mustAddShopIdToRequest()) {
            $shopUrl .= '&shp=' . $config->getShopId();
        }

        // Kustom will fill in the route (/auth, /shippingoptions, etc.)
        $shopUrl .= '&route=';

        return $shopUrl;
    }
}
