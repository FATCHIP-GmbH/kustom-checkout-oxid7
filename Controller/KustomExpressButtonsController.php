<?php


namespace Fatchip\FcKustom\Controller;

use Fatchip\FcKustom\Core\KustomCheckoutClient;
use Fatchip\FcKustom\Core\KustomOrder;
use Fatchip\FcKustom\Core\KustomFormatter;
use Fatchip\FcKustom\Core\KustomUtils;
use Fatchip\FcKustom\Model\KustomPaymentHelper;
use Fatchip\FcKustom\Model\KustomUser;
use OxidEsales\Eshop\Application\Controller\FrontendController;
use OxidEsales\Eshop\Application\Model\Country;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;

/**
 * Creates the Kustom order for the Express checkout buttons (createOrder hook) on the server,
 * so prices and merchant URLs come from the shop instead of the browser.
 */
class KustomExpressButtonsController extends FrontendController
{
    /**
     * @var string
     */
    protected $_sThisTemplate = null;

    /**
     * Server side createOrder hook of the Express checkout buttons.
     * Validates the page switch and session token, adds the product to the basket
     * on product pages, creates a new Kustom order from the basket and returns
     * its ID as JSON ({"order_id": ...}) or an error code.
     */
    public function createOrder()
    {
        $oSession = Registry::getSession();
        $oRequest = Registry::getRequest();
        $page = (string) $oRequest->getRequestParameter('page');

        if (!in_array($page, ['Product', 'Basket', 'MiniBasket'], true)
            || !KustomUtils::getShopConfVar('blKustomExpressCheckout' . $page)
        ) {
            return $this->sendJson(403, ['error' => 'EXPRESS_DISABLED']);
        }

        if (!$oSession->checkSessionChallenge()) {
            return $this->sendJson(403, ['error' => 'INVALID_TOKEN']);
        }

        try {
            $oBasket = $oSession->getBasket();

            if ($page === 'Product') {
                $productId = (string) $oRequest->getRequestEscapedParameter('anid');
                $amount = max(1, (float) $oRequest->getRequestEscapedParameter('am'));
                if ($productId === '') {
                    return $this->sendJson(400, ['error' => 'MISSING_PRODUCT']);
                }
                $oBasket->addToBasket($productId, $amount);
            }

            $oBasket->calculateBasket(true);
            if (!$oBasket->getProductsCount()) {
                return $this->sendJson(400, ['error' => 'EMPTY_BASKET']);
            }

            $oUser = $this->resolveUser();
            $oBasket->setBasketUser($oUser);

            /** @var KustomOrder $oKustomOrder */
            $oKustomOrder = oxNew(KustomOrder::class, $oBasket, $oUser);

            // Express orders are always created fresh instead of updating an embedded checkout order.
            $oSession->deleteVariable('kustom_checkout_order_id');

            // The wallet does not report address changes to the shop, so the order (tax, shipping)
            // is only valid for the purchase country it was created for.
            $aOrderData = $oKustomOrder->getOrderData();
            if (!empty($aOrderData['purchase_country'])) {
                $aOrderData['shipping_countries'] = [strtoupper($aOrderData['purchase_country'])];
            }
            // A wallet sheet cannot collect a date of birth. Requiring the validation callback is an
            // admin setting, because Kustom must be able to reach the shop for it.
            $aOrderData['options']['date_of_birth_mandatory'] = false;
            $aOrderData['options']['require_validate_callback_success'] = (bool) Registry::getConfig()->getConfigParam('blKustomExpressRequireValidateCallback');
            // Further fields the wallet sheet cannot fulfil: checkboxes to tick, a mandatory phone,
            // external payment methods and prefilled
            // (placeholder) customer data that would override the address picked in the wallet.
            $aOrderData['options']['phone_mandatory'] = false;
            unset(
                $aOrderData['options']['additional_checkbox'],
                $aOrderData['options']['additional_checkboxes'],
                $aOrderData['external_payment_methods'],
                $aOrderData['external_checkouts'],
                $aOrderData['billing_address'],
                $aOrderData['shipping_address'],
                $aOrderData['customer']
            );
            if (!$aOrderData['options']['require_validate_callback_success']) {
                unset($aOrderData['merchant_urls']['validation']);
            }

            $aOrder = KustomCheckoutClient::getInstance($oSession->getVariable('sCountryISO'))
                ->initOrder($oKustomOrder)
                ->createOrUpdateOrder(json_encode($aOrderData));

            if (empty($aOrder['order_id'])) {
                return $this->sendJson(502, ['error' => 'ORDER_NOT_CREATED']);
            }

            return $this->sendJson(200, ['order_id' => $aOrder['order_id']]);
        } catch (\Exception $oEx) {
            KustomUtils::logException($oEx);

            return $this->sendJson(500, ['error' => 'ORDER_NOT_CREATED']);
        }
    }

    /**
     * Return point (confirmation URL) after the customer confirmed the payment in the Express wallet.
     * Loads the completed Kustom order, creates/updates the shop user from the Kustom customer data,
     * stores the shipping chosen in the wallet and places the shop order immediately via the
     * module's Kustom Checkout order execution (which skips already existing orders and
     * redirects to the thank you page).
     */
    public function finalizeOrder()
    {
        $oSession = Registry::getSession();
        $oConfig = Registry::getConfig();
        $oUtils = Registry::getUtils();

        $orderId = (string) Registry::getRequest()->getRequestEscapedParameter('order_id');
        if ($orderId === '') {
            $orderId = (string) $oSession->getVariable('kustom_checkout_order_id');
        }
        if ($orderId === '') {
            return $oUtils->redirect($oConfig->getShopSecureHomeUrl() . 'cl=basket', false, 302);
        }

        try {
            $aOrder = KustomCheckoutClient::getInstance($oSession->getVariable('sCountryISO'))->getOrder($orderId);
            if (($aOrder['status'] ?? '') !== 'checkout_complete') {
                throw new \Exception('Kustom Express order ' . $orderId . ' is not complete.');
            }
            if (empty($aOrder['billing_address']['email'])) {
                throw new \Exception('Kustom Express order ' . $orderId . ' has no customer data.');
            }

            $oUser = $this->createUserFromOrder($aOrder);

            $oSession->setVariable('kustom_checkout_order_id', $orderId);
            $oSession->setVariable('paymentid', KustomPaymentHelper::KUSTOM_PAYMENT_CHECKOUT_ID);
            if (!empty($aOrder['billing_address']['country'])) {
                $oSession->setVariable('sCountryISO', strtoupper($aOrder['billing_address']['country']));
            }

            $this->storeExpressShipping($orderId, $aOrder);

            $oBasket = $oSession->getBasket();
            $oBasket->setBasketUser($oUser);
            $oBasket->setPayment(KustomPaymentHelper::KUSTOM_PAYMENT_CHECKOUT_ID);
            $oBasket->onUpdate();
        } catch (\Exception $oEx) {
            KustomUtils::logException($oEx);

            return $oUtils->redirect($oConfig->getShopSecureHomeUrl() . 'cl=basket', false, 302);
        }

        return $oUtils->redirect(
            $oConfig->getShopSecureHomeUrl() . 'cl=order&fnc=execute'
            . '&kustom_order_id=' . rawurlencode($orderId)
            . '&stoken=' . rawurlencode($oSession->getSessionChallengeToken()),
            false,
            302
        );
    }

    /**
     * Stores the shipping fee calculated by Kustom (Shipping Assistant) for this order, so the
     * shop order uses the amount the customer actually paid instead of the OXID shipping rules.
     * If the selected Kustom shipping option is an OXID shipping set, it is selected as well.
     *
     * @param string $orderId
     * @param array $aOrder
     */
    protected function storeExpressShipping($orderId, array $aOrder)
    {
        $oSession = Registry::getSession();
        $oSession->deleteVariable('kustom_express_shipping');

        $aShipping = null;
        foreach ((array) ($aOrder['order_lines'] ?? []) as $aLine) {
            if (($aLine['type'] ?? '') === 'shipping_fee') {
                $aShipping = [
                    'amount' => (int) $aLine['total_amount'],
                    'tax_rate' => (int) $aLine['tax_rate'],
                ];
                break;
            }
        }
        if ($aShipping === null && isset($aOrder['selected_shipping_option']['price'])) {
            $aShipping = [
                'amount' => (int) $aOrder['selected_shipping_option']['price'],
                'tax_rate' => (int) ($aOrder['selected_shipping_option']['tax_rate'] ?? 0),
            ];
        }

        if ($aShipping !== null) {
            $aShipping['order_id'] = $orderId;
            $oSession->setVariable('kustom_express_shipping', $aShipping);
        }

        $shippingSetId = (string) ($aOrder['selected_shipping_option']['id'] ?? '');
        if (str_starts_with($shippingSetId, KustomOrder::PACK_STATION_PREFIX)) {
            $shippingSetId = substr($shippingSetId, strlen(KustomOrder::PACK_STATION_PREFIX));
        }
        if ($shippingSetId !== '') {
            $oDeliverySet = oxNew(\OxidEsales\Eshop\Application\Model\DeliverySet::class);
            if ($oDeliverySet->load($shippingSetId)) {
                $oSession->setVariable('sShipSet', $shippingSetId);
                $oSession->getBasket()->setShipping($shippingSetId);
            }
        }
    }

    /**
     * Loads the user by email (or creates a new guest user) and stores the Kustom addresses.
     *
     * @param array $aOrder
     * @return User|KustomUser
     */
    protected function createUserFromOrder(array $aOrder)
    {
        $email = $aOrder['billing_address']['email'];

        /** @var KustomUser|User $oUser */
        $oUser = $this->getUser();
        if (!$oUser || strcasecmp((string) $oUser->oxuser__oxusername->value, $email) !== 0) {
            $oUser = oxNew(User::class);
            if (!$oUser->loadByEmail($email) || !$oUser->isLoaded()) {
                $oUser = oxNew(User::class);
                $oUser->oxuser__oxusername = new Field($email, Field::T_RAW);
                $oUser->oxuser__oxactive = new Field(1, Field::T_RAW);
                $oUser->oxuser__oxpassword = new Field('', Field::T_RAW);
            }
        }

        $oCountry = oxNew(Country::class);
        $oUser->oxuser__oxcountryid = new Field(
            $oCountry->getIdByCode(strtoupper($aOrder['billing_address']['country'])),
            Field::T_RAW
        );
        $oUser->assign(KustomFormatter::kustomToOxidAddress($aOrder, 'billing_address'));
        if (isset($aOrder['customer']['date_of_birth'])) {
            $oUser->oxuser__oxbirthdate = new Field($aOrder['customer']['date_of_birth'], Field::T_RAW);
        }

        $isNew = !$oUser->isLoaded();
        $oUser->save();
        if ($isNew) {
            $oUser->addToGroup('oxidnewcustomer');
        }

        if (isset($aOrder['shipping_address']) && $aOrder['shipping_address'] !== $aOrder['billing_address']) {
            $oUser->updateDeliveryAddress(KustomFormatter::kustomToOxidAddress($aOrder, 'shipping_address'));
        } else {
            $oUser->clearDeliveryAddress();
        }

        Registry::getSession()->setVariable('usr', $oUser->getId());
        Registry::getSession()->setUser($oUser);
        $this->setUser($oUser);

        return $oUser;
    }

    /**
     * @return User|KustomUser
     */
    protected function resolveUser()
    {
        /** @var KustomUser|User $oUser */
        $oUser = $this->getUser();

        if ($oUser && !empty($oUser->oxuser__oxpassword->value)) {
            $oUser->checkUserType();

            return $oUser;
        }

        return KustomUtils::getFakeUser(Registry::getSession()->getVariable('kustom_checkout_user_email'));
    }

    /**
     * @codeCoverageIgnore
     * @param int $status
     * @param array $data
     */
    protected function sendJson($status, array $data)
    {
        $oUtils = Registry::getUtils();
        $oUtils->setHeader('HTTP/1.1 ' . $status);
        $oUtils->setHeader('Content-Type: application/json; charset=UTF-8');
        $oUtils->showMessageAndExit(json_encode($data));
    }
}
