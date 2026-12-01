<?php

class DnapaymentsCheckModuleFrontController extends ModuleFrontController
{

    public function init()
    {
        parent::init();

        $helper = $this->module->helper;

        $id_cart = (int) Tools::getValue('id_cart');
        $status = Tools::getValue('status');

        if (
            $helper->configStore->should_create_order_after_only_successful_payment
            && $status != 'success'
        ) {
            die(json_encode([
                'isCompleted' => true,
                'link' => $this->module->getBaseUrl()
            ]));
        }

        // Answer only for the visitor's own cart: the success link carries the
        // customer's secure_key, so it must not be handed out for other carts.
        $cart = new Cart($id_cart);
        $id_customer = (int) $this->context->customer->id;
        if (!$id_cart || !Validate::isLoadedObject($cart) || !$id_customer
            || (int) $cart->id_customer !== $id_customer) {
            die(json_encode(array(
                'isCompleted' => false,
                'link' => $this->module->getBaseUrl()
            )));
        }

        $transaction = new DnapaymentsTransaction();
        $transaction->getDnapaymentsTransactionByCart($id_cart);

        $link = $status == 'success' ?
            $helper->getBacklink($cart, $transaction->id_order) :
            $helper->getFailureBackLink();

        die(json_encode([
            'isCompleted' => $transaction->isCompleted(),
            'link' => $link
        ]));
    }
}
