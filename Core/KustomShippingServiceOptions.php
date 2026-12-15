<?php

namespace Fatchip\FcKustom\Core;

use Fatchip\FcKustom\Controller\Admin\KustomShipping;
use Fatchip\FcKustom\Model\KustomUser;
use InvalidArgumentException;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\Country;
use OxidEsales\Eshop\Application\Model\DeliverySetList;
use OxidEsales\Eshop\Application\Model\PaymentList;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;

/**
 * Service class to identify available shipping options for a TMS shippingoptions request based on order lines and shipping address
 */
class KustomShippingServiceOptions
{

    public function getShippingOptions(array $request): array
    {
        $currencyName = strtoupper((string) ($request['currency'] ?? ''));
        $recipient = $request['recipient'] ?? null;
        $lines = $request['order']['lines'] ?? $request['order_lines'] ?? null;

        if (
            !preg_match('/^[A-Z]{3}$/', $currencyName)
            || !is_array($recipient)
            || empty($recipient['country'])
            || !is_array($lines)
        ) {
            throw new InvalidArgumentException('The currency, recipient country and order lines are required.');
        }

        $config = Registry::getConfig();
        $currency = $config->getCurrencyObject($currencyName);
        if (!$currency || strtoupper((string) $currency->name) !== $currencyName) {
            throw new InvalidArgumentException('The requested currency is not available in the shop.');
        }

        $countryId = $this->getCountryId(strtoupper((string) $recipient['country']));
        if (!$countryId) {
            throw new InvalidArgumentException('The recipient country is not active in the shop.');
        }

        // Create and calculate basket
        $user = $this->createUser($recipient, $countryId);
        $basket = oxNew(Basket::class);
        $basket->enableSaveToDataBase(false);
        $basket->setBasketCurrency($currency);
        $basket->setBasketUser($user);
        $this->addOrderLines($basket, $lines);
        $basket->calculateBasket(true);

        // Get delivery sets
        $sets = Registry::get(DeliverySetList::class)->getDeliverySetData(null, $user, $basket);
        $shippingSets = $sets[0] ?? [];
        $shippingMap = (array) KustomUtils::getShopConfVar('aarrKustomShippingMap');
        $paymentList = Registry::get(PaymentList::class);
        $selectedId = (string) ($request['selected_shipping_option_id'] ?? '');
        $selectedShippingId = (string) $basket->getShippingId();
        $options = [];

        try {
            foreach ($shippingSets as $id => $method) {
                $basket->setShipping($id);
                $price = $basket->fcKustom_calculateDeliveryCost();
                $payments = $paymentList->getPaymentList(
                    $id,
                    $basket->getPriceForPayment() / max((float) $currency->rate, 0.00001),
                    $user
                );
                if (!array_intersect(['kustom_checkout', 'kustom_express'], array_keys($payments))) {
                    continue;
                }

                $amount = KustomUtils::parseFloatAsInt($price->getBruttoPrice() * 100);
                $taxRate = KustomUtils::parseFloatAsInt($price->getVat() * 100);
                $option = [
                    'id' => (string) $id,
                    'name' => html_entity_decode($method->oxdeliveryset__oxtitle->value, ENT_QUOTES),
                    'description' => null,
                    'promo' => null,
                    'price' => $amount,
                    'tax_amount' => $this->getTaxAmount($amount, $taxRate),
                    'tax_rate' => $taxRate,
                    'preselected' => (string) $id === $selectedId || (string) $id === $selectedShippingId,
                ];

                $mapping = $shippingMap[$id] ?? null;
                $options[] = $this->addCarrierAndType($option, $mapping);
            }
        } finally {
            $basket->setShipping($selectedShippingId);
        }

        return $options;
    }

    /**
     * Add the order lines to the basket
     */
    private function addOrderLines(Basket $basket, array $lines): void
    {
        $article = oxNew(Article::class);
        $viewName = $article->getViewName();
        $database = DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC);
        $anonymized = (bool) KustomUtils::getShopConfVar('blKustomEnableAnonymization');

        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }

            $reference = trim((string) ($line['reference'] ?? ''));
            $quantity = $line['quantity'] ?? null;
            if ($reference === '' || !is_numeric($quantity) || (float) $quantity <= 0) {
                continue;
            }

            if ($anonymized) {
                $articleId = $database->getOne(
                    "SELECT art.OXID FROM $viewName art WHERE art.OXACTIVE = 1 AND MD5(art.OXARTNUM) = ?",
                    [strtolower($reference)]
                );
            } else {
                $articleId = $database->getOne(
                    "SELECT art.OXID FROM $viewName art WHERE art.OXACTIVE = 1 AND art.OXARTNUM = ?",
                    [$reference]
                );
            }

            if (!$articleId || !$article->load($articleId) || !$article->isBuyable()) {
                continue;
            }

            try {
                $basket->addToBasket($articleId, (float) $quantity);
            } catch (\Throwable $exception) {
                // Ignore products which became unavailable while options were being calculated.
            }
        }
    }

    /**
     * Create a temporary user object for basket calculation
     */
    private function createUser(array $recipient, string $countryId): User
    {
        /** @var User|KustomUser $user */
        $user = oxNew(User::class);
        // User::getActiveCountry() only uses the user's own country if an id is set; the user is never saved.
        $user->setId(Registry::getUtilsObject()->generateUId());
        if (method_exists($user, 'setType')) {
            $user->setType(KustomUser::NOT_EXISTING);
        }

        $user->oxuser__oxcountryid    = new Field($countryId, Field::T_RAW);
        $user->oxuser__oxdelcountryid = new Field($countryId, Field::T_RAW);
        $user->oxuser__oxfname        = new Field((string)($recipient['given_name'] ?? ''), Field::T_RAW);
        $user->oxuser__oxlname        = new Field((string)($recipient['family_name'] ?? ''), Field::T_RAW);
        $user->oxuser__oxusername     = new Field((string)($recipient['email'] ?? ''), Field::T_RAW);
        $user->oxuser__oxstreet       = new Field((string)($recipient['street_address'] ?? ''), Field::T_RAW);
        $user->oxuser__oxzip          = new Field((string)($recipient['postal_code'] ?? ''), Field::T_RAW);
        $user->oxuser__oxcity         = new Field((string)($recipient['city'] ?? ''), Field::T_RAW);
        $user->oxuser__oxfon          = new Field((string)($recipient['phone'] ?? ''), Field::T_RAW);
        $user->oxuser__oxdelstreet    = new Field((string)($recipient['street_address'] ?? ''), Field::T_RAW);
        $user->oxuser__oxdelzip       = new Field((string)($recipient['postal_code'] ?? ''), Field::T_RAW);
        $user->oxuser__oxdelcity      = new Field((string)($recipient['city'] ?? ''), Field::T_RAW);
        $user->oxuser__oxdelfon       = new Field((string)($recipient['phone'] ?? ''), Field::T_RAW);

        return $user;
    }

    // Find country by ISO code
    private function getCountryId(string $countryIso): ?string
    {
        $country = oxNew(Country::class);
        $viewName = $country->getViewName();

        $countryId = DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC)->getOne(
            "SELECT OXID FROM $viewName WHERE UPPER(OXISOALPHA2) = ? AND OXACTIVE = 1",
            [$countryIso]
        );

        return $countryId ?: null;
    }

    /**
     * Add carrier and type to the shipping option
     */
    private function addCarrierAndType(array $option, ?string $mapping): array
    {
        $mapped = match ($mapping) {
            KustomShipping::POSTAL, KustomShipping::POSTAL_WITH_DHL_PACK_STATION => ['carrier' => 'generic-postal', 'type' => 'postal'],
            KustomShipping::HOME, KustomShipping::OWN => ['carrier' => 'generic', 'type' => 'delivery-address'],
            KustomShipping::PICK_UP_STORE => ['carrier' => 'merchant', 'type' => 'click-collect'],
            KustomShipping::BOX_REG, KustomShipping::BOX_UNREG, KustomShipping::PICK_UP_POINT => [
                'carrier' => 'generic', 'type' => 'generic-pickup',
            ],
            KustomShipping::DHL_PACK_STATION => ['carrier' => 'dhl', 'type' => 'generic-pickup'],
            KustomShipping::DIGITAL => ['carrier' => 'generic', 'type' => 'digital'],
            default => ['carrier' => 'generic', 'type' => 'generic-shipping'],
        };

        return array_merge($option, $mapped);
    }

    /**
     * Calculate included tax based on gross amount and tax rate
     */
    private function getTaxAmount(int $amount, int $taxRate): int
    {
        if ($taxRate <= 0) {
            return 0;
        }

        return KustomUtils::parseFloatAsInt($amount - round($amount / ($taxRate / 10000 + 1), 0));
    }
}