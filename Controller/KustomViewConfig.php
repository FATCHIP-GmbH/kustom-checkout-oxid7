<?php

namespace Fatchip\FcKustom\Controller;

use Fatchip\FcKustom\Core\KustomConsts;
use Fatchip\FcKustom\Core\KustomUtils;
use Fatchip\FcKustom\Model\KustomPaymentHelper;
use Fatchip\FcKustom\Model\KustomUser;
use OxidEsales\Eshop\Application\Model\BasketItem;
use OxidEsales\Eshop\Application\Model\CountryList;
use OxidEsales\Eshop\Application\Model\Payment;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Registry;

class KustomViewConfig extends KustomViewConfig_parent
{

    /**
     * Kustom Express controller class name
     *
     * @const string
     */
    const CONTROLLER_CLASSNAME_KUSTOM_EXPRESS = 'KustomExpress';
    const FCKUSTOM_FOOTER_DISPLAY_LOGO = 2;

    protected $fckustomButton;

    /**
     * Locale for Kustom Elements, built from the language the customer is browsing in
     * and the current purchase country (e.g. de-DE).
     *
     * @return string
     */
    public function getKustomElementsLocale()
    {
        $locale  = (string)oxNew(KustomConsts::class)->getLocale();
        $lang    = strtolower(Registry::getLang()->getLanguageAbbr());
        $parts   = explode('-', $locale, 2);
        $country = strtoupper($parts[1] ?? '');
        if (preg_match('/^[a-z]{2}$/', $lang) && preg_match('/^[A-Z]{2}$/', $country)) {
            return $lang . '-' . $country;
        }
        $locale = strtolower($parts[0]) . '-' . $country;

        return preg_match('/^[a-z]{2}-[A-Z]{2}$/', $locale) ? $locale : '';
    }

    public function getKustomElementsConfig($page)
    {
        if (!in_array($page, ['Product', 'Basket'], true)) {
            return [];
        }

        $snippet = KustomUtils::getShopConfVar('sKustomElementsSnippet');
        $locale  = $this->getKustomElementsLocale();
        if (!$snippet || !$locale) {
            return [];
        }

        return [
            'snippet'         => $snippet,
            'locale'          => $locale,
            'payment'         => KustomUtils::getShopConfVar('blKustomPaymentDisplay' . $page),
            'paymentInclude'  => KustomUtils::getShopConfVar('sKustomPaymentDisplayInclude'),
            'paymentExclude'  => KustomUtils::getShopConfVar('sKustomPaymentDisplayExclude'),
            'delivery'        => KustomUtils::getShopConfVar('blKustomDeliveryDisplay' . $page),
            'deliveryInclude' => KustomUtils::getShopConfVar('sKustomDeliveryDisplayInclude'),
            'deliveryExclude' => KustomUtils::getShopConfVar('sKustomDeliveryDisplayExclude'),
        ];
    }

    /**
     * Generate config object for Kustom Express checkout.
     */
    public function getKustomExpressConfig($page)
    {
        if (
            !in_array($page, ['Product', 'Basket', 'MiniBasket'], true)
            || !KustomUtils::getShopConfVar('blKustomExpressCheckout' . $page)
        ) {
            return [];
        }

        $snippet = KustomUtils::getShopConfVar('sKustomElementsSnippet');
        $locale  = $this->getKustomElementsLocale();
        if (!$snippet || !$locale) {
            // Cannot continue without snippet code and locale
            return [];
        }

        // Create order lines for current basket
        $orderLines = [];
        $productId  = '';
        $basket     = Registry::getSession()->getBasket();
        /** @var BasketItem $item */
        foreach ($basket->getContents() as $item) {
            $price                             = $item->getPrice();
            $orderLines[$item->getProductId()] = [
                'name'        => (string)$item->getTitle(),
                'type'        => 'physical',
                'totalAmount' => (int)round($price->getBruttoPrice() * 100),
                'taxAmount'   => (int)round($price->getVatValue() * 100),
                'productUrl'  => $item->getLink(),
            ];
        }

        // Calculate and add payment surcharge for Kustom Express checkout
        $payment = oxNew(Payment::class);
        if ($payment->load(KustomPaymentHelper::KUSTOM_PAYMENT_EXPRESS_ID)) {
            $payment->calculate($basket);
            $paymentPrice = $payment->getPrice();
            if ($paymentPrice && $paymentPrice->getBruttoPrice()) {
                $orderLines['payment'] = [
                    'name'        => (string)Registry::getLang()->translateString('FCKUSTOM_SURCHARGE_TITLE'),
                    'type'        => 'surcharge',
                    'totalAmount' => (int)round($paymentPrice->getBruttoPrice() * 100),
                    'taxAmount'   => (int)round($paymentPrice->getVatValue() * 100),
                ];
            }
        }

        // For Express checkout on product page, we also need to add the current product to the order lines
        if ($page === 'Product') {
            $product = Registry::getConfig()->getActiveView()->getProduct();
            if ($product && $product->isBuyable()) {
                $productId = $product->getId();
                $price     = $product->getPrice();
                if (isset($orderLines[$productId])) {
                    $orderLines[$productId]['totalAmount'] += (int)round($price->getBruttoPrice() * 100);
                    $orderLines[$productId]['taxAmount']   += (int)round($price->getVatValue() * 100);
                } else {
                    $orderLines[$productId] = [
                        'name'        => (string)$product->oxarticles__oxtitle->value,
                        'type'        => 'physical',
                        'totalAmount' => (int)round($price->getBruttoPrice() * 100),
                        'taxAmount'   => (int)round($price->getVatValue() * 100),
                        'productUrl'  => $product->getLink(),
                    ];
                }
            }
        }

        if (!$orderLines) {
            // Without anything to check out, Express checkout does not make much sense
            return [];
        }

        // Make sure a session exists, otherwise Express checkout from the product page fails
        $oSession = Registry::getSession();
        if (!$oSession->isSessionStarted()) {
            // Without a sid_key cookie OXID refuses to start a session (and send the sid cookie) on a plain page view.
            $oSession->setForceNewSession();
            $oSession->start();
        }

        $createOrderUrl = preg_replace('/(&amp;|&)+$/', '', Registry::getConfig()->getShopSecureHomeUrl());
        $createOrderUrl = $this->getKustomRelativeUrl("$createOrderUrl&cl=KustomExpressButtons&fnc=createOrder");

        return [
            'locale'         => $locale,
            'currency'       => strtolower(Registry::getConfig()->getActShopCurrencyObject()->name),
            'orderLines'     => array_values($orderLines),
            'productId'      => $productId,
            // Relative to the current host, so the request is same-origin and the browser sends the session cookies.
            'createOrderUrl' => $createOrderUrl,
            'stoken'         => Registry::getSession()->getSessionChallengeToken(),
            // The session cookie is not always sent with the createOrder request, so pass the session ID explicitly.
            'sid'            => $oSession->getId(),
        ];
    }

    /**
     * Strips scheme and host from an absolute shop URL, keeping path and query.
     *
     * @param string $url
     * @return string
     */
    protected function getKustomRelativeUrl($url)
    {
        $parts    = parse_url($url);
        $relative = $parts['path'] ?? '/';
        if (isset($parts['query'])) {
            $relative .= '?' . $parts['query'];
        }

        return $relative;
    }

    public function isActiveControllerKustomExpress()
    {
        return strcasecmp($this->getActiveClassName(), self::CONTROLLER_CLASSNAME_KUSTOM_EXPRESS) === 0;
    }

    /**
     *
     */
    public function getKustomFooterContent()
    {
        $sCountryISO = KustomUtils::getShopConfVar('sKustomDefaultCountry');
        if (!in_array($sCountryISO, oxNew(KustomConsts::class)->getKustomCoreCountries())) {
            return false;
        }

        $response = false;

        $klFooter = intval(KustomUtils::getShopConfVar('sKustomFooterDisplay'));
        if ($klFooter) {

            if ($klFooter === self::FCKUSTOM_FOOTER_DISPLAY_LOGO)
                $sLocale = '';
            else
                return false;

            $url  = sprintf(oxNew(KustomConsts::class)->getFooterImgUrls(KustomUtils::getShopConfVar('sKustomFooterValue')), $sLocale);
            $from = '/' . preg_quote('-', '/') . '/';
            if (KustomUtils::getShopConfVar('sKustomFooterValue') != 'logoFooter') {
                $url = preg_replace($from, '_', $url, 1);
            }

            $response = array(
                'url'   => $url,
                'class' => KustomUtils::getShopConfVar('sKustomFooterValue')
            );
        }

        if (KustomUtils::getShopConfVar('sKustomMessagingScript')) {
            $response['script'] = KustomUtils::getShopConfVar('sKustomMessagingScript');
        }

        return $response;
    }

    public function getOnSitePromotionInfo($key, $detailProduct = null)
    {
        if ($this->getActiveClassName() != 'basket' && $key == "sKustomCreditPromotionBasket") {
            return '';
        }

        if ($key == "sKustomCreditPromotionBasket" || $key == "sKustomCreditPromotionProduct") {

            $promotion       = KustomUtils::getShopConfVar($key);
            $promotion       = preg_replace('/data-purchase-amount=\"(\d*)\"/', 'data-purchase-amount="%s"', $promotion);
            $price           = 0;
            $productHasPrice = Registry::getConfig()->getConfigParam('bl_perfLoadPrice');
            if ($key == "sKustomCreditPromotionProduct" && $detailProduct != null && $productHasPrice) {
                $price = $detailProduct->getPrice()->getBruttoPrice();
                $price = number_format((float)$price * 100., 0, '.', '');
            }

            if ($key == "sKustomCreditPromotionBasket") {
                $price = Registry::getSession()->getBasket()->getPrice()->getNettoPrice();
                $price = number_format((float)$price * 100., 0, '.', '');
            }

            return sprintf($promotion, $price);

        }

        return KustomUtils::getShopConfVar($key);
    }

    public function getLocale()
    {
        return oxNew(KustomConsts::class)->getLocale();
    }

    /**
     * @param bool $blShipping
     * @return mixed
     * @throws \OxidEsales\Eshop\Core\Exception\SystemComponentException
     */
    public function getCountryList($blShipping = false)
    {
        if ($this->isCheckoutNonKustomCountry() && $this->getActiveClassName() !== 'account_user' && !$blShipping) {
            $this->_oCountryList = oxNew(CountryList::class);
            $this->_oCountryList->loadActiveNonKustomCheckoutCountries();

            return $this->_oCountryList;
        } else {
            unset($this->_oCountryList);

            return parent::getCountryList();
        }
    }

    /**
     *
     * @return bool
     * @throws \OxidEsales\Eshop\Core\Exception\SystemComponentException
     * @throws \OxidEsales\Eshop\Core\Exception\SystemComponentException
     */
    public function isCheckoutNonKustomCountry()
    {
        $sCountryIso = Registry::getSession()->getVariable('sCountryISO');

        return !KustomUtils::isCountryActiveInKustomCheckout($sCountryIso);
    }

    /**
     * @return bool
     */
    public function isUserLoggedIn()
    {
        if ($user = $this->getUser()) {
            return $user->oxuser__oxid->value == Registry::getSession()->getVariable('usr');
        }

        return false;
    }

    /**
     * Confirm present country is Germany
     *
     * @return bool
     */
    public function getIsGermany()
    {
        if ($user = $this->getUser()) {
            $sCountryISO2 = $user->resolveCountry();
        } else {
            $sCountryISO2 = KustomUtils::getShopConfVar('sKustomDefaultCountry');
        }

        return $sCountryISO2 == 'DE';
    }

    /**
     * Show Checkout terms
     *
     * @return bool true if current country is Austria
     */
    public function getIsAustria()
    {
        /** @var User|KustomUser $user */
        if ($user = $this->getUser()) {
            $sCountryISO2 = $user->resolveCountry();
        } else {
            $sCountryISO2 = KustomUtils::getShopConfVar('sKustomDefaultCountry');
        }

        return $sCountryISO2 == 'AT';
    }

    /**
     * @return bool
     */
    public function showCheckoutTerms()
    {
        if ($this->isShowPrefillNotif()) {
            if ($this->getIsAustria() || $this->getIsGermany())

                return true;
        }

        return false;
    }

    /**
     * Get DE notification link for KCO
     *
     * @return string
     */
    public function getLawNotificationsLinkKco()
    {
        $sCountryISO = Registry::getSession()->getVariable('sCountryISO');

        if (!$sCountryISO) {
            $sCountryISO = KustomUtils::getShopConfVar('sKustomDefaultCountry');
        }

        $mid = KustomUtils::getAPICredentials($sCountryISO);
        preg_match('/^(?P<mid>(.)+)(\_)/', $mid['mid'], $matches);

        return sprintf(KustomConsts::KUSTOM_PREFILL_NOTIF_URL,
            $matches['mid'], $this->getActLanguageAbbr()
        );
    }

    /**
     *
     */
    public function isShowPrefillNotif()
    {
        return (bool)KustomUtils::getShopConfVar('blKustomPreFillNotification');
    }

    public function getKcoApplePayDeviceEligibility()
    {
        $oSession = Registry::getSession();

        return $oSession->getVariable("kcoApplePayDeviceEligible");
    }
}