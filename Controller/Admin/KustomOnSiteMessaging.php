<?php

namespace Fatchip\FcKustom\Controller\Admin;

class KustomOnSiteMessaging extends KustomBaseConfig
{
    public const PAYMENT_METHODS = [
        'affirm', 'aktia', 'alandsbanken', 'alipay', 'amazonpay', 'amex', 'applepay', 'bancontact',
        'bank', 'billie', 'bitcoin', 'bitcoincash', 'bitpay', 'blik', 'card', 'cartes-bancaires',
        'citadele', 'danskebank', 'dinersclub', 'directdebit', 'discover', 'dnb', 'elo', 'eps',
        'forbrugsforeningen', 'giropay', 'googlepay', 'ideal', 'interac', 'jcb', 'klarna', 'maestro',
        'mastercard', 'mbway', 'mobilepay', 'nordea', 'omasp', 'op', 'p24', 'payoneer', 'paypal',
        'paysafe', 'poppankki', 'saastopankki', 'satispay', 'seb', 'sepa', 'skrill', 'sofort',
        'swish', 'twint', 'unionpay', 'venmo', 'vipps', 'visa', 'visaelectron', 'wechat',
    ];

    public const DELIVERY_METHODS = [
        'acs-courier', 'airmee', 'an-post', 'asendia', 'australia-post', 'austrian-post', 'bartolini',
        'box-now', 'bpost', 'bring', 'bring-green', 'budbee', 'budbee-box', 'bussgods', 'canada-post',
        'cargus', 'citymail', 'colis-prive', 'colissimo', 'collicare', 'correos', 'crown-relocations',
        'cycloon', 'czech-post', 'dachser', 'danske-fragt', 'dao', 'dbshenker', 'deutsche-post', 'dhl',
        'dhl-express', 'dpd', 'dsv', 'evri', 'expressone', 'fedex', 'fietskoeriers', 'fraktkompaniet',
        'gls', 'gordon', 'helthjem', 'hermes', 'hived', 'hrvatska-posta', 'ica', 'in-time', 'instabikes',
        'instabox', 'instabox-green', 'itella', 'kaukokiito', 'laposte', 'magyar-posta', 'mat-se',
        'matkahuolto', 'mondial-relay', 'mx-transport', 'netflux', 'oda', 'omniva', 'onroad', 'ontrac',
        'paack', 'porterbuddy', 'post-luxembourg', 'posta-slovenija', 'posten-norge', 'posti', 'postnl',
        'postnord', 'professional-parcel-logistic', 'purolator', 'quick-pac', 'red-je-pakketje',
        'relais-colis', 'schenker', 'skargarda', 'slovenska-posta', 'smartposti', 'speedy', 'stuart',
        'svosj', 'swiss-post', 'swoopin', 'taxydema', 'ups', 'urbit', 'usps', 'velove', 'wideroe-smart',
        'wolt', 'zalando',
    ];

    protected $_sThisTemplate = '@fckustom/admin/fckustom_on_site_messaging';

    public function render()
    {
        parent::render();

        $this->addTplParam('paymentMethods', self::PAYMENT_METHODS);
        $this->addTplParam('deliveryMethods', self::DELIVERY_METHODS);

        return $this->_sThisTemplate;
    }

    protected function fillContainer()
    {
        parent::fillContainer();

        $settings = $this->getParameter('confstrs');
        if (!is_array($settings)) {
            return;
        }

        if (isset($settings['sKustomPaymentDisplayInclude']) && is_array($settings['sKustomPaymentDisplayInclude'])) {
            $settings['sKustomPaymentDisplayInclude'] = implode(',', array_intersect(self::PAYMENT_METHODS, $settings['sKustomPaymentDisplayInclude']));
        }

        if (isset($settings['sKustomPaymentDisplayExclude']) && is_array($settings['sKustomPaymentDisplayExclude'])) {
            $settings['sKustomPaymentDisplayExclude'] = implode(',', array_intersect(self::PAYMENT_METHODS, $settings['sKustomPaymentDisplayExclude']));
        }

        if (isset($settings['sKustomDeliveryDisplayInclude']) && is_array($settings['sKustomDeliveryDisplayInclude'])) {
            $settings['sKustomDeliveryDisplayInclude'] = implode(',', array_intersect(self::DELIVERY_METHODS, $settings['sKustomDeliveryDisplayInclude']));
        }

        if (isset($settings['sKustomDeliveryDisplayExclude']) && is_array($settings['sKustomDeliveryDisplayExclude'])) {
            $settings['sKustomDeliveryDisplayExclude'] = implode(',', array_intersect(self::DELIVERY_METHODS, $settings['sKustomDeliveryDisplayExclude']));
        }

        if (isset($settings['sKustomElementsLocale']) && is_string($settings['sKustomElementsLocale'])) {
            $locale = trim($settings['sKustomElementsLocale']);
            $dashPos = strpos($locale, '-');
            if ($dashPos !== false) {
                $locale = substr($locale, 0, $dashPos + 1) . strtoupper(substr($locale, $dashPos + 1));
            }
            $settings['sKustomElementsLocale'] = $locale;
        }

        $this->setParameter('confstrs', $settings);
    }
}