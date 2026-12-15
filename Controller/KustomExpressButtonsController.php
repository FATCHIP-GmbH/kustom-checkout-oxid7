<?php

namespace Fatchip\FcKustom\Controller;

use Exception;
use Fatchip\FcKustom\Core\KustomCheckoutClient;
use Fatchip\FcKustom\Core\KustomExpressCreateOrderRequestFactory;
use Fatchip\FcKustom\Core\KustomFormatter;
use Fatchip\FcKustom\Core\KustomOrder;
use Fatchip\FcKustom\Core\KustomOrderManagementClient;
use Fatchip\FcKustom\Core\KustomUtils;
use Fatchip\FcKustom\Model\KustomPaymentHelper;
use Fatchip\FcKustom\Model\KustomUser;
use OxidEsales\Eshop\Application\Controller\FrontendController;
use OxidEsales\Eshop\Application\Model\Country;
use OxidEsales\Eshop\Application\Model\DeliverySet;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;

/**
 * Handles Kustom Express checkout flow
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

        // Check if current page supports Express checkout (by feature and by configuration)
        $page = (string)$oRequest->getRequestParameter('page');
        if (
            !in_array($page, ['Product', 'Basket', 'MiniBasket'], true)
            || !KustomUtils::getShopConfVar('blKustomExpressCheckout' . $page)
        ) {
            $this->sendJson(403, ['error' => 'EXPRESS_DISABLED']);
        }

        // Validate session challenge
        if (!$oSession->checkSessionChallenge()) {
            $this->sendJson(403, ['error' => 'INVALID_TOKEN']);
        }

        try {
            $oBasket = $oSession->getBasket();

            if ($page === 'Product') {
                // Add product to basket for Express checkout from product page
                $productId = (string)$oRequest->getRequestEscapedParameter('anid');
                $amount    = max(1, (float)$oRequest->getRequestEscapedParameter('am'));
                if ($productId === '') {
                    $this->sendJson(400, ['error' => 'MISSING_PRODUCT']);
                }
                $oBasket->addToBasket($productId, $amount);
            }

            // Make sure basket is associated with logged in user
            $oUser = $this->resolveUser();
            if ($oUser) {
                $oBasket->setBasketUser($oUser);
            }

            // Calculate basket with the Express payment surcharge and build the order data. The previous payment
            // is restored afterwards, so an abandoned wallet sheet doesn't leave the surcharge on the basket.
            $aOrderData        = null;
            $previousPaymentId = $oBasket->getPaymentId();
            try {
                $oBasket->setPayment(KustomPaymentHelper::KUSTOM_PAYMENT_EXPRESS_ID);
                $oBasket->onUpdate();
                $oBasket->calculateBasket(true);
                if ($oBasket->getProductsCount()) {
                    $aOrderData = oxNew(KustomExpressCreateOrderRequestFactory::class)->create($oBasket, $oUser);
                }
            } finally {
                $oBasket->setPayment($previousPaymentId);
                $oBasket->onUpdate();
            }

            if ($aOrderData === null) {
                $this->sendJson(400, ['error' => 'EMPTY_BASKET']);
            }

            // Express orders are always created fresh instead of updating an embedded checkout order.
            $oSession->deleteVariable('kustom_checkout_order_id');

            // Create order in Kustom
            $aOrder = KustomCheckoutClient::getInstance($oSession->getVariable('sCountryISO'))->createOrder(json_encode($aOrderData));

            if (empty($aOrder['order_id'])) {
                $this->sendJson(502, ['error' => 'ORDER_NOT_CREATED']);
            }

            $this->sendJson(200, ['order_id' => $aOrder['order_id']]);
        } catch (Exception $oEx) {
            KustomUtils::logException($oEx);

            $this->sendJson(500, ['error' => 'ORDER_NOT_CREATED']);
        }
    }

    /**
     * Return point (confirmation URL) after the customer confirmed the payment in the Express wallet.
     * Loads the completed Kustom order, creates/updates the shop user from the Kustom customer data,
     * stores the shipping chosen in the wallet and sends the customer to the order summary page,
     * where the order button places the shop order via the module's Kustom Checkout order execution.
     */
    public function prepareOrder()
    {
        $oSession = Registry::getSession();
        $oConfig  = Registry::getConfig();
        $oUtils   = Registry::getUtils();

        // Fetch Kustom order id
        $orderId = (string)Registry::getRequest()->getRequestEscapedParameter('order_id');
        if ($orderId === '') {
            $orderId = (string)$oSession->getVariable('kustom_checkout_order_id');
        }
        if ($orderId === '') {
            return $oUtils->redirect($oConfig->getShopSecureHomeUrl() . 'cl=basket', false, 302);
        }

        try {
            // Load order from Kustom
            $country = $oSession->getVariable('sCountryISO');
            $aOrder  = KustomCheckoutClient::getInstance($country)->getOrder($orderId);
            if (($aOrder['status'] ?? '') !== 'checkout_complete') {
                throw new Exception('Kustom Express order ' . $orderId . ' is not complete.');
            }
            if (empty($aOrder['billing_address']['email'])) {
                throw new Exception('Kustom Express order ' . $orderId . ' has no customer data.');
            }

            // Copy billing data to user
            $oUser = $this->createUserFromOrder($aOrder);

            // Save session variables
            $oSession->setVariable('kustom_checkout_order_id', $orderId);
            $oSession->setVariable('paymentid', KustomPaymentHelper::KUSTOM_PAYMENT_EXPRESS_ID);
            if (!empty($aOrder['billing_address']['country'])) {
                $oSession->setVariable('sCountryISO', strtoupper($aOrder['billing_address']['country']));
            }

            // Save shipping cost and delivery method
            $this->storeExpressShipping($orderId, $aOrder);

            // Prepare basket for order summary page
            $oBasket = $oSession->getBasket();
            $oBasket->setBasketUser($oUser);
            $oBasket->setPayment(KustomPaymentHelper::KUSTOM_PAYMENT_EXPRESS_ID);
            $oBasket->onUpdate();
            $oBasket->calculateBasket(true);
            $oBasket->applyOxidVatToKustomExpressShipping($orderId);
            $oBasket->onUpdate();

            // Make sure the OXID basket still matches the Kustom order lines, update if necessary
            // This might be required e.g. if the customer is suddenly getting VAT-free pricing
            $basketOrder = $oBasket->getKustomExpressOrderLines(
                $orderId,
                (string)($aOrder['selected_shipping_option']['name'] ?? 'Shipping')
            );
            if (
                empty($basketOrder['order_lines']) || empty($aOrder['order_lines'])
                || !isset($aOrder['order_amount'], $aOrder['order_tax_amount'], $aOrder['purchase_currency'])
                || strcasecmp($aOrder['purchase_currency'], $oBasket->getBasketCurrency()->name) !== 0
            ) {
                throw new Exception('Cannot reconcile Kustom Express order ' . $orderId . ' with the basket.');
            }
            if (
                (int)$aOrder['order_amount'] !== (int)$basketOrder['order_amount']
                || (int)$aOrder['order_tax_amount'] !== (int)$basketOrder['order_tax_amount']
                || $this->getComparableOrderLines($aOrder['order_lines']) !== $this->getComparableOrderLines($basketOrder['order_lines'])
            ) {
                KustomOrderManagementClient::getInstance($country)->updateOrderLines([
                    'order_amount' => $basketOrder['order_amount'],
                    'order_lines'  => $basketOrder['order_lines'],
                ], $orderId);
            }
        } catch (Exception $oEx) {
            KustomUtils::logException($oEx);

            return $oUtils->redirect($oConfig->getShopSecureHomeUrl() . 'cl=basket', false, 302);
        }

        // The customer places the order on the order summary page
        $oSession->setVariable('kustom_express_review', $orderId);

        return $oUtils->redirect($oConfig->getShopSecureHomeUrl() . 'cl=order', false, 302);
    }

    /**
     * Compare the financial and product identity fields independently of line order and API metadata.
     */
    protected function getComparableOrderLines(array $lines): array
    {
        $comparable = [];
        foreach ($lines as $line) {
            $comparable[] = [
                'type'                  => (string)($line['type'] ?? ''),
                'reference'             => (string)($line['reference'] ?? ''),
                'quantity'              => (int)($line['quantity'] ?? 0),
                'unit_price'            => (int)($line['unit_price'] ?? 0),
                'tax_rate'              => (int)($line['tax_rate'] ?? 0),
                'total_amount'          => (int)($line['total_amount'] ?? 0),
                'total_tax_amount'      => (int)($line['total_tax_amount'] ?? 0),
                'total_discount_amount' => (int)($line['total_discount_amount'] ?? 0),
            ];
        }
        usort($comparable, static function ($a, $b) {
            return strcmp(json_encode($a), json_encode($b));
        });

        return $comparable;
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

        // Collect shipping cost
        $aShipping = null;
        foreach ((array)($aOrder['order_lines'] ?? []) as $aLine) {
            if (($aLine['type'] ?? '') === 'shipping_fee') {
                $aShipping = [
                    'amount'   => (int)$aLine['total_amount'],
                    'tax_rate' => (int)$aLine['tax_rate'],
                ];
                break;
            }
        }
        if ($aShipping === null && isset($aOrder['selected_shipping_option']['price'])) {
            $aShipping = [
                'amount'   => (int)$aOrder['selected_shipping_option']['price'],
                'tax_rate' => (int)($aOrder['selected_shipping_option']['tax_rate'] ?? 0),
            ];
        }

        if ($aShipping !== null) {
            $aShipping['order_id'] = $orderId;
            $oSession->setVariable('kustom_express_shipping', $aShipping);
        }

        // Collect delivery method
        $shippingSetId = (string)($aOrder['selected_shipping_option']['id'] ?? '');
        if (str_starts_with($shippingSetId, KustomOrder::PACK_STATION_PREFIX)) {
            $shippingSetId = substr($shippingSetId, strlen(KustomOrder::PACK_STATION_PREFIX));
        }
        if ($shippingSetId !== '') {
            $oDeliverySet = oxNew(DeliverySet::class);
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
        $oUser           = $this->getUser();
        $isGuestCheckout = !$oUser;
        if ($isGuestCheckout) {
            $oUser = oxNew(User::class);
            if (!$oUser->loadByEmail($email) || !$oUser->isLoaded()) {
                // Create guest user
                $oUser = oxNew(User::class);

                $oUser->oxuser__oxusername = new Field($email, Field::T_RAW);
                $oUser->oxuser__oxactive   = new Field(1, Field::T_RAW);
                $oUser->oxuser__oxpassword = new Field('', Field::T_RAW);
            }
        }

        // Copy billing address
        $oCountry                   = oxNew(Country::class);
        $oUser->oxuser__oxcountryid = new Field(
            $oCountry->getIdByCode(strtoupper($aOrder['billing_address']['country'])),
            Field::T_RAW
        );

        $userFields = KustomFormatter::kustomToOxidAddress($aOrder, 'billing_address');
        unset($userFields['oxuser__oxusername']); // Remove oxusername to prevent overwriting the customer's login credentials
        $oUser->assign($userFields);
        if (isset($aOrder['customer']['date_of_birth'])) {
            $oUser->oxuser__oxbirthdate = new Field($aOrder['customer']['date_of_birth'], Field::T_RAW);
        }

        // Save user
        $isNew = !$oUser->isLoaded();
        $oUser->save();
        // Reload so all user fields are initialised; order creation clones every billing address field
        $oUser->load($oUser->getId());
        if ($isNew) {
            $oUser->addToGroup('oxidnewcustomer');
        }

        // Update shipping address
        if (isset($aOrder['shipping_address']) && $aOrder['shipping_address'] !== $aOrder['billing_address']) {
            $oUser->updateDeliveryAddress(KustomFormatter::kustomToOxidAddress($aOrder, 'shipping_address'));
        } else {
            $oUser->clearDeliveryAddress();
        }

        // Log in as user
        Registry::getSession()->setVariable('usr', $oUser->getId());
        Registry::getSession()->setUser($oUser);
        $this->setUser($oUser);
        if ($isGuestCheckout) {
            Registry::getSession()->setVariable('blNeedLogout', true);
            Registry::getSession()->deleteVariable('kustomLoggedInNaturally');
        }

        return $oUser;
    }

    /**
     * Returns the logged-in user, or null if no user is logged in.
     *
     * @return User|KustomUser|null
     */
    protected function resolveUser()
    {
        /** @var KustomUser|User $oUser */
        $oUser = $this->getUser();

        return $oUser && $oUser->isLoaded() ? $oUser : null;
    }

    /**
     * @param int $status
     * @param array $data
     * @return never
     */
    protected function sendJson($status, array $data)
    {
        $oUtils = Registry::getUtils();
        $oUtils->setHeader('HTTP/1.1 ' . $status);
        $oUtils->setHeader('Content-Type: application/json; charset=UTF-8');
        $oUtils->showMessageAndExit(json_encode($data));
    }
}
