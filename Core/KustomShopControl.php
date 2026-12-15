<?php


namespace Fatchip\FcKustom\Core;


use OxidEsales\Eshop\Core\Registry;

class KustomShopControl extends KustomShopControl_parent
{

    protected function initializeViewObject($sClass, $sFunction, $aParams = null, $aViewsChain = null)
    {
        // detect paypal button clicks
        $searchTerm = 'paypalExpressCheckoutButton';
        $found = array_filter(array_keys($_REQUEST), function ($paramName) use($searchTerm) {
            return strpos($paramName, $searchTerm) !== false;
        });
        // remove KCO id from session
        if ($found) {
            Registry::getSession()->deleteVariable('kustom_checkout_order_id');
            KustomUtils::log('debug','Paypal button usage detected: ' . json_encode($found, 128));
        }

        return parent::initializeViewObject($sClass, $sFunction, $aParams, $aViewsChain);
    }
    protected function executeAction($view, $functionName)
    {
        //logout User and Reset Session if user is Fake-User and if he leaves checkout during external or Express payment
        $viewClassName = Registry::getConfig()->getTopActiveView()->getClassKey();
        $session = Registry::getSession();
        if (
            $session->getVariable("blNeedLogout") &&
            !$session->getVariable("kustomLoggedInNaturally") &&
            !$this->isCheckoutController($viewClassName)
        ) {
            KustomUtils::fullyResetKustomSession();
        }

        if ($session->getVariable('kustom_express_review') && !$this->isCheckoutController($viewClassName)) {
            $session->deleteVariable('kustom_express_review');
            $session->deleteVariable('kustom_express_shipping');
            KustomUtils::fullyResetKustomSession();
        }

        parent::executeAction($view, $functionName);
    }

    protected function isCheckoutController(string $viewClassName): bool
    {
        return in_array($viewClassName, [
            'KustomExpress',
            'KustomExpressButtons',
            'order',
            'thankyou',
            'ajaxpay',
            'oscpaypalproxy',
            'makaira_connect_endpoint',
            'content',
        ], true);
    }
}