<?php

class DnapaymentsConfirmModuleFrontController extends ModuleFrontController
{

    public function init()
    {
        parent::init();

        header('Content-Type: application/json');

        try {
            $helper = $this->module->helper;
            $input = json_decode(file_get_contents('php://input'), true);
            $status_id = $helper->validateAndGetStatus($input);

            if (
                $helper->configStore->should_create_order_after_only_successful_payment
                && !in_array($status_id, [Configuration::get('PS_OS_PAYMENT'), Configuration::get('DNA_OS_WAITING_CAPTURE')])
            ) {
                die(json_encode([ 'orderId' => null]));
            }

            if ($helper->configStore->dna_payment_card_vault_enabled) {
                $helper->saveCard($input);
            }
            $order = $helper->createOrder($input, $status_id);

            // After the order is processed, so telemetry can never delay or break it.
            // sendAnalytics() catches all of its own errors.
            (new DnapaymentsAnalytics($helper))->sendAnalytics();

            die(json_encode([ 'orderId' => $order->id]));
        } catch (Exception $e) {
            $this->fail($e);
        } catch (Throwable $e) {
            $this->fail($e);
        }
    }

    private function fail($e)
    {
        PrestaShopLogger::addLog('DNA Payments confirm: ' . $e->getMessage(), 3);
        http_response_code(400);
        die(json_encode([
            'errors' => ['Ooops, something went wrong! Please try again later.'],
        ]));
    }
}
