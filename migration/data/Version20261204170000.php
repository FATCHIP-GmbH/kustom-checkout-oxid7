<?php

declare(strict_types=1);

namespace Fatchip\FcKustom\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Fatchip\FcKustom\Core\KustomPaymentTypes;
use function implode;
use function preg_match;

/**
 * Adds the Kustom Express payment method used by the Express checkout buttons.
 */
final class Version20261204170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the kustom_express payment method';
    }

    public function up(Schema $schema): void
    {
        // Create payment method
        $this->addSql("INSERT IGNORE INTO oxpayments SET OXID = 'kustom_express', OXACTIVE = 0, OXDESC = 'Kustom Express', OXTOAMOUNT = 1000000");

        // Assign the new payment to the same shipping methods, countries and user groups as Kustom Checkout.
        $this->addSql(
            "INSERT INTO oxobject2payment (OXID, OXPAYMENTID, OXOBJECTID, OXTYPE)
             SELECT MD5(CONCAT(o.OXID, :express)), :express, o.OXOBJECTID, o.OXTYPE
             FROM oxobject2payment o
             WHERE o.OXPAYMENTID = :checkout
               AND NOT EXISTS (
                   SELECT 1 FROM oxobject2payment e
                   WHERE e.OXPAYMENTID = :express AND e.OXOBJECTID = o.OXOBJECTID AND e.OXTYPE = o.OXTYPE
               )",
            [
                'express'  => KustomPaymentTypes::KUSTOM_PAYMENT_EXPRESS_ID,
                'checkout' => KustomPaymentTypes::KUSTOM_PAYMENT_CHECKOUT_ID,
            ]
        );
    }

    public function down(Schema $schema): void
    {
    }
}
