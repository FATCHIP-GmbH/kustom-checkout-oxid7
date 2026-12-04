<?php

namespace Fatchip\FcKustom\Core;

use Fatchip\FcKustom\Controller\Admin\KustomShipping;
use Fatchip\FcKustom\Core\Exception\KustomConfigException;
use Fatchip\FcKustom\Model\EmdPayload\KustomPassThrough;
use Fatchip\FcKustom\Model\KustomEMD;
use Fatchip\FcKustom\Model\KustomUser;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\CountryList;
use OxidEsales\Eshop\Application\Model\DeliveryList;
use OxidEsales\Eshop\Application\Model\DeliverySetList;
use OxidEsales\Eshop\Application\Model\PaymentList;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Registry;

class KustomExpressCreateOrderRequestFactory
{
    public function create(Basket $basket, ?User $user = null): array
    {
        $session = Registry::getSession();
        $config = Registry::getConfig();
        $country = $user ? $user->resolveCountry() : strtoupper((string) (
            $session->getVariable('sCountryISO') ?: KustomUtils::getShopConfVar('sKustomDefaultCountry')
        ));
        if (!$country) {
            throw new KustomConfigException('Missing Kustom purchase country');
        }
        $session->setVariable('sCountryISO', $country);
        $language = strtoupper(Registry::getLang()->getLanguageAbbr());
        $terms = KustomUtils::getShopConfVar('aarrKustomTermsConditionsURI');
        $cancellation = KustomUtils::getShopConfVar('aarrKustomCancellationRightsURI');
        $terms = $terms['sKustomTermsConditionsURI_' . $language] ?? null;
        $cancellation = $cancellation['sKustomCancellationRightsURI_' . $language] ?? null;
        if (!$terms || !$cancellation) {
            $session->setVariable('wrong_merchant_urls', true);
            throw new KustomConfigException('Missing Kustom terms or cancellation URL for ' . $language);
        }

        $shopParam = method_exists($config, 'mustAddShopIdToRequest') && $config->mustAddShopIdToRequest()
            ? '&shp=' . $config->getShopId() : '';
        $shopUrl = $config->getSslShopUrl();
        $urls = [
            'checkout' => $shopUrl . '?cl=KustomExpress' . $shopParam,
            'confirmation' => $shopUrl . '?cl=KustomExpressButtons' . $shopParam . '&fnc=prepareOrder&order_id={checkout.order.id}',
            'push' => $shopUrl . '?cl=KustomAcknowledge' . $shopParam . '&kustom_order_id={checkout.order.id}',
            'terms' => $terms,
            'cancellation_terms' => $cancellation,
        ];
        if (KustomUtils::getShopConfVar('iKustomValidation') != 0) {
            $urls['validation'] = $shopUrl . '?cl=KustomValidate&s=' . $session->getId();
        }

        $data = [
            'purchase_country' => $country,
            'purchase_currency' => $basket->getBasketCurrency()->name,
            'locale' => KustomUtils::resolveLocale($country),
            'merchant_urls' => $urls,
        ];
        if ($user) {
            $data = array_merge($data, $user->getKustomData());
        }
        $session->deleteVariable('externalCheckout');
        $data = array_merge($data, $basket->getKustomOrderLines());
        if (empty($data['order_lines'])) {
            return $data;
        }

        $countries = oxNew(CountryList::class);
        $countries->loadActiveKustomExpressCountries();
        $data['billing_countries'] = [];
        foreach ($countries as $item) {
            $data['billing_countries'][] = $item->oxcountry__oxisoalpha2->value;
        }
        $data['shipping_countries'] = $this->getShippingCountries($basket, $user);
        if ($user) {
            $data['shipping_options'] = $this->getShippingOptions($basket, $user);
        }

        $types = oxNew(KustomConsts::class)->getCustomerTypes();
        $typeOption = KustomUtils::getShopConfVar('sKustomB2Option');
        $allowedTypes = $types[$typeOption] ?? ['person'];
        $details = KustomUtils::getShopConfVar('aarrKustomShippingDetails');
        $options = [
            'additional_checkbox' => $this->getAdditionalCheckbox($user),
            'allow_separate_shipping_address' => (bool) KustomUtils::getShopConfVar('blKustomAllowSeparateDeliveryAddress'),
            'phone_mandatory' => KustomUtils::getShopConfVar('blKustomMandatoryPhone'),
            'date_of_birth_mandatory' => false,
            'require_validate_callback_success' => KustomUtils::getShopConfVar('iKustomValidation') == 2,
            'shipping_details' => $details['sKustomShippingDetails_' . $language] ?? null,
            'allowed_customer_types' => $allowedTypes,
        ];
        $data['options'] = array_merge($options, (array) KustomUtils::getShopConfVar('aKustomDesign'));
        $data['options']['date_of_birth_mandatory'] = false;
        if (!KustomUtils::getShopConfVar('blKustomEnableAutofocus')) {
            $data['gui']['options'] = ['disable_autofocus'];
        }
        $b2bAllowed = str_contains((string) $typeOption, 'B2B')
            && in_array($country, oxNew(KustomConsts::class)->getKustomKCOB2BCountries());
        $data['customer']['type'] = $b2bAllowed && !empty($data['billing_address']['organization_name'])
            ? 'organization' : reset($allowedTypes);
        if ($user && !$user->isFake()) {
            $emd = oxNew(KustomEMD::class)->getAttachments($user);
            if ($emd) {
                $data['attachment'] = [
                    'content_type' => 'application/vnd.klarna.internal.emd-v2+json',
                    'body' => json_encode($emd),
                ];
            }
        }
        $merchantData = oxNew(KustomPassThrough::class)->getPassThroughField();
        if (!empty($merchantData)) {
            $data['merchant_data'] = $merchantData;
        }

        return $data;
    }

    protected function getShippingCountries(Basket $basket, ?User $user): array
    {
        $countries = oxNew(CountryList::class);
        $countries->loadActiveCountries();
        $deliverySets = Registry::get(DeliverySetList::class);
        $deliveries = Registry::get(DeliveryList::class);
        $shippingCountries = [];

        foreach ($countries as $country) {
            $countryId = $country->getId();
            $iso = $country->oxcountry__oxisoalpha2->value;
            if (!$iso) {
                continue;
            }
            foreach ($deliverySets->getDeliverySetList($user, $countryId) as $setId => $set) {
                if ($deliveries->hasDeliveries($basket, $user, $countryId, $setId)) {
                    $shippingCountries[] = strtoupper($iso);
                    break;
                }
            }
        }

        if (!$shippingCountries) {
            throw new KustomConfigException('No shipping countries available for the current basket');
        }

        return array_values(array_unique($shippingCountries));
    }

    protected function getShippingOptions(Basket $basket, User $user): array
    {
        $session = Registry::getSession();
        $selected = $basket->getShippingId();
        $requested = Registry::getRequest()->getRequestEscapedParameter('sShipSet') ?: $session->getVariable('sShipSet');
        $sets = Registry::get(DeliverySetList::class)->getDeliverySetData($requested, $user, $basket);
        $shippingMap = (array) KustomUtils::getShopConfVar('aarrKustomShippingMap');
        $currency = Registry::getConfig()->getActShopCurrencyObject();
        $options = [];
        try {
            foreach (($sets[0] ?? []) as $id => $method) {
                $basket->setShipping($id);
                $price = $basket->fcKustom_calculateDeliveryCost();
                $payments = Registry::get(PaymentList::class)->getPaymentList($id, $basket->getPriceForPayment() / $currency->rate, $user);
                if (!array_intersect(['kustom_checkout', 'kustom_express'], array_keys($payments))) {
                    continue;
                }
                $amount = KustomUtils::parseFloatAsInt($price->getBruttoPrice() * 100);
                $taxRate = KustomUtils::parseFloatAsInt($price->getVat() * 100);
                $option = [
                    'id' => $id,
                    'name' => html_entity_decode($method->oxdeliveryset__oxtitle->value, ENT_QUOTES),
                    'description' => null,
                    'promo' => null,
                    'tax_amount' => KustomUtils::parseFloatAsInt($amount - round($amount / ($taxRate / 10000 + 1), 0)),
                    'price' => $amount,
                    'tax_rate' => $taxRate,
                    'preselected' => $id === $selected,
                ];
                $mapping = $shippingMap[$id] ?? null;
                if ($mapping === KustomShipping::POSTAL_WITH_DHL_PACK_STATION) {
                    $duplicate = $option;
                    $duplicate['shipping_method'] = KustomShipping::DHL_PACK_STATION;
                    $duplicate['id'] = 'fckustom_pack_station_' . $id;
                    $duplicate['preselected'] = $duplicate['id'] === $session->getVariable('fckustomSelectedDuplicate');
                    if ($duplicate['preselected']) {
                        $option['preselected'] = false;
                    }
                    $options[] = $duplicate;
                } elseif ($mapping) {
                    $option['shipping_method'] = $mapping;
                }
                $options[] = $option;
            }
        } finally {
            $basket->setShipping($selected);
        }
        if (!$options) {
            throw new KustomConfigException(sprintf(
                Registry::getLang()->translateString('FCKUSTOM_ERROR_NO_SHIPPING_METHODS_SET_UP'),
                $user->getKustomDeliveryCountry()->oxcountry__oxtitle->value
            ));
        }
        return $options;
    }

    protected function getAdditionalCheckbox(?User $user): ?array
    {
        $checkbox = (int) KustomUtils::getShopConfVar('iKustomActiveCheckbox');
        if ($user && in_array($user->getType(), [KustomUser::LOGGED_IN, KustomUser::REGISTERED], true)) {
            $checkbox = $user->getNewsSubscription()->getOptInStatus() == 1 || $checkbox <= KustomConsts::EXTRA_CHECKBOX_CREATE_USER
                ? KustomConsts::EXTRA_CHECKBOX_NONE : KustomConsts::EXTRA_CHECKBOX_SIGN_UP;
        }
        $labels = [
            KustomConsts::EXTRA_CHECKBOX_CREATE_USER => 'FCKUSTOM_CREATE_USER_ACCOUNT',
            KustomConsts::EXTRA_CHECKBOX_SIGN_UP => 'FCKUSTOM_SUBSCRIBE_TO_NEWSLETTER',
            KustomConsts::EXTRA_CHECKBOX_CREATE_USER_SIGN_UP => 'FCKUSTOM_CREATE_USER_ACCOUNT_AND_SUBSCRIBE',
        ];
        return isset($labels[$checkbox])
            ? ['text' => Registry::getLang()->translateString($labels[$checkbox]), 'checked' => false, 'required' => false]
            : null;
    }
}
