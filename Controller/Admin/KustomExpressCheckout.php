<?php

namespace Fatchip\FcKustom\Controller\Admin;

class KustomExpressCheckout extends KustomBaseConfig
{
    protected $_sThisTemplate = '@fckustom/admin/fckustom_express_checkout';

    public function render()
    {
        parent::render();

        return $this->_sThisTemplate;
    }
}
