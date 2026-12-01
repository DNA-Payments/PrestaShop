<?php

class DnapaymentsHelper {

    const OAUTH_URL_PROD = 'https://oauth.dnapayments.com/oauth2/token';
    const OAUTH_URL_TEST = 'https://test-oauth.dnapayments.com/oauth2/token';
    const API_URL_PROD = 'https://api.dnapayments.com';
    const API_URL_TEST = 'https://test-api.dnapayments.com';
    const HTTP_TIMEOUT = 10;

    /** @var DnapaymentsHelper */
    protected static $instance;

    /** @var ConfigStore */
    public $configStore;

    /** @var DNAPayments */
    public $dnaPayment;

    private $module;

    public function __construct($module)
    {
        $this->module = $module;
        $this->configStore = new ConfigStore();
        $this->dnaPayment = new \DNAPayments\DNAPayments([
            'isTestMode' => $this->configStore->is_test,
            'scopes' => [
                'allowHosted' => true,
                'allowEmbedded' => Configuration::get('DNA_PAYMENT_INTEGRATION_TYPE') == 'embedded'
            ]
        ]);
    }

    /**
     * Get a singleton instance of DnapaymentsHelper object.
     *
     * @return DnapaymentsHelper|null
     */
    public static function getInstance($module)
    {
        if (!isset(self::$instance)) {
            self::$instance = new DnapaymentsHelper($module);
        }

        return self::$instance;
    }

    public function validateAndGetStatus($input) {

        if (!is_array($input) || empty($input['invoiceId'])) throw new Error('Can not find order');

        if (!\DNAPayments\DNAPayments::isValidSignature($input, $this->configStore->client_secret)) {
            throw new Error('Order data is not valid');
        }

        if (!$input['success']) {
            return Configuration::get('PS_OS_ERROR');
        }

        if (!isset($input['id']) || !is_scalar($input['id']) || (string) $input['id'] === '') {
            throw new Error('Transaction id is not valid');
        }

        // Compare with the amount/currency stored when the payment was started
        // (i.e. exactly what was sent to DNA), not with the live cart total.
        $transaction = new DnapaymentsTransaction();
        $transaction->getDnapaymentsTransactionByDnaOrderId((string) $input['invoiceId']);
        if (!$transaction->isExists()) {
            throw new Error('Can not find payment transaction');
        }

        // Compare in minor units (cents) using the currency precision: comparing
        // floats with a 0.01 threshold lets a 1-cent difference through
        // (e.g. abs(11.9 - 11.89) = 0.0099999...).
        $idCurrency = (int) Currency::getIdByIsoCode((string) $transaction->currency);
        $precision = $idCurrency ? (int) (new Currency($idCurrency))->precision : 2;
        $factor = 10 ** $precision;

        if (!isset($input['amount'], $input['currency'])
            || !is_numeric($input['amount'])
            || (int) round((float) $input['amount'] * $factor) !== (int) round((float) $transaction->amount * $factor)
            || strtoupper((string) $input['currency']) !== strtoupper((string) $transaction->currency)) {
            throw new Error(sprintf(
                'Payment amount or currency does not match the order (invoiceId %s: got %s %s, expected %s %s)',
                $input['invoiceId'],
                is_scalar($input['amount'] ?? null) ? $input['amount'] : '?',
                is_scalar($input['currency'] ?? null) ? $input['currency'] : '?',
                $transaction->amount,
                $transaction->currency
            ));
        }

        // "settled" is not covered by the callback signature, so the payment state
        // is taken from the DNA API instead of the callback.
        $dnaTransaction = $this->getTransaction((string) $input['id']);
        if (!isset($dnaTransaction['invoiceId'], $dnaTransaction['transactionState'], $dnaTransaction['amount'], $dnaTransaction['currency'])
            || (string) $dnaTransaction['invoiceId'] !== (string) $input['invoiceId']
            || !is_numeric($dnaTransaction['amount'])
            || (int) round((float) $dnaTransaction['amount'] * $factor) !== (int) round((float) $transaction->amount * $factor)
            || strtoupper((string) $dnaTransaction['currency']) !== strtoupper((string) $transaction->currency)) {
            throw new Error('DNA transaction does not match the order (invoiceId ' . $input['invoiceId'] . ')');
        }

        switch ($dnaTransaction['transactionState']) {
            case 'CHARGE':
                return Configuration::get('PS_OS_PAYMENT');
            case 'AUTH':
                return Configuration::get('DNA_OS_WAITING_CAPTURE');
            default:
                // CANCEL, REFUND, CREDITED, VERIFIED, ... must not create or change an order
                throw new Error('Unexpected DNA transaction state ' . $dnaTransaction['transactionState']
                    . ' (invoiceId ' . $input['invoiceId'] . ')');
        }
    }

    /**
     * Access token for the DNA web API (transaction lookup, telemetry).
     */
    public function getApiToken()
    {
        $client = new \GuzzleHttp\Client(['timeout' => self::HTTP_TIMEOUT, 'connect_timeout' => self::HTTP_TIMEOUT]);
        $response = $client->request('POST', $this->configStore->is_test ? self::OAUTH_URL_TEST : self::OAUTH_URL_PROD, [
            'form_params' => [
                'grant_type' => 'client_credentials',
                'scope' => 'webapi',
                'client_id' => $this->configStore->client_id,
                'client_secret' => $this->configStore->client_secret,
            ],
            'http_errors' => false,
        ]);

        $body = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300
            || empty($body['access_token']) || !is_string($body['access_token'])) {
            throw new Exception('Could not get DNA access token [' . $response->getStatusCode() . ']');
        }

        return $body['access_token'];
    }

    /**
     * Loads a transaction from the DNA API.
     */
    public function getTransaction($transactionId)
    {
        $client = new \GuzzleHttp\Client(['timeout' => self::HTTP_TIMEOUT, 'connect_timeout' => self::HTTP_TIMEOUT]);
        $url = ($this->configStore->is_test ? self::API_URL_TEST : self::API_URL_PROD)
            . '/transaction/' . rawurlencode($transactionId) . '/search';
        $response = $client->request('GET', $url, [
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->getApiToken(),
            ],
            'http_errors' => false,
        ]);

        $body = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300 || !is_array($body)) {
            throw new Exception('Could not load DNA transaction [' . $response->getStatusCode() . ']');
        }

        return $body;
    }

    /**
     * A repeated or late callback must not move an order out of a final state
     * (paid, refunded, cancelled) or re-apply the state it already has.
     */
    private function shouldUpdateOrderState($order, $status_id)
    {
        $current = (int) $order->getCurrentState();
        if ($current === (int) $status_id) {
            return false;
        }

        return !in_array($current, [
            (int) Configuration::get('PS_OS_PAYMENT'),
            (int) Configuration::get('PS_OS_REFUND'),
            (int) Configuration::get('PS_OS_CANCELED'),
        ], true);
    }

    public function isValidStatusPayPalStatus($transaction) {
        $paypalCaptureStatus = $transaction->paypal_capture_status;

        if(empty($paypalCaptureStatus)) return true;

        return !(
            stripos($paypalCaptureStatus, 'PENDING') !== false ||
            stripos($paypalCaptureStatus, 'CUSTOMER.DISPUTE.CREATED') !== false ||
            stripos($paypalCaptureStatus, 'CUSTOMER.DISPUTE.UPDATED') !== false ||
            stripos($paypalCaptureStatus, 'RISK.DISPUTE.CREATED') !== false
        );
    }

    public function getAuthData($id_order, $amount, $currency) {
        return array(
            'client_id' => $this->configStore->client_id,
            'client_secret' => $this->configStore->client_secret,
            'terminal' => $this->configStore->terminal_id,
            'invoiceId' => strval($id_order),
            'amount' => floatval($amount),
            'currency' => $currency
        );
    }

    public function getInputValue($input, $key) {
        if (array_key_exists($key, $input)) {
            return $input[$key];
        }
        return null;
    }

    public function createOrder($input, $status_id) {
        $invoiceId = (string) ($input['invoiceId'] ?? '');
        $amount = (float) ($input['amount'] ?? 0);
        $currency = (string) ($input['currency'] ?? '');
        $transaction_id = (string) ($input['id'] ?? '');

        $transaction = new DnapaymentsTransaction();
        $transaction->getDnapaymentsTransactionByDnaOrderId($invoiceId);
    
        $cart_id = (int) $transaction->id_cart;
        $order_id = (int) $transaction->id_order;

        if (!$order_id && $cart_id) {
            $order_id = (int) Order::getIdByCartId($cart_id);
        }

        $has_order = $order_id > 0;

        /** Check if currency is valid */
        $id_currency = (int)Currency::getIdByIsoCode($currency);
        if (!$id_currency) {
            throw new Error('Currency ' . $id_currency . ' is not loaded');
        }
        Context::getContext()->currency = new Currency($id_currency);

        $transaction->id_transaction = $transaction_id;
        $transaction->rrn = $this->getInputValue($input, 'rrn');
        $transaction->payment_method = $this->getInputValue($input, 'paymentMethod');
        $transaction->amount = $amount;
        $transaction->currency = $currency;

        if ($has_order) {
            $transaction->id_order = $order_id;
            $order = new Order($order_id);

            if (!Validate::isLoadedObject($order)) {
                throw new Error('Order is not loaded. Order id: ' . $order_id);
            }

            if (!$this->configStore::isDNAPaymentOrder($order)) {
                throw new Error($order_id . ' is not DNA Payments order');
            }

            if (!$this->shouldUpdateOrderState($order, $status_id)) {
                return $order;
            }

            $order->setCurrentState($status_id);
        } else {
            /** Check if cart is valid */
            $cart = new Cart($cart_id);
            if (!Validate::isLoadedObject($cart)) {
                throw new Error('Cart is not loaded');
            }
            Context::getContext()->cart = $cart;

            if ($cart->orderExists()) {
                $order_id = (int) Order::getIdByCartId($cart_id);
                $transaction->id_order = $order_id;
                $order = new Order($order_id);

                if (!Validate::isLoadedObject($order)) {
                    throw new Error('Order is not loaded. Order id: ' . $order_id);
                }

                if (!$this->shouldUpdateOrderState($order, $status_id)) {
                    return $order;
                }

                $order->setCurrentState($status_id);
            } else {

                /** Check if customer is valid */
                $id_customer = $cart->id_customer;
                $customer = new Customer($id_customer);
                if (!Validate::isLoadedObject($customer)) {
                    throw new Error('Customer is not loaded');
                }
                Context::getContext()->customer = $customer;

                if ($this->module->validateOrder(
                    $cart_id,
                    $status_id,
                    $amount,
                    $this->module->displayName,
                    '',
                    null,
                    $id_currency,
                    false,
                    $customer->secure_key
                )) {
                    $order = Order::getByCartId($cart_id);
                    $transaction->id_cart = $cart_id;
                    $transaction->id_customer = $cart->id_customer;
                    $transaction->id_order = $order->id;
                } else {
                    throw new Error('Order is not validated. Cart id: ' . $cart_id . ', status: ' . $status_id . ', id_currency: ' . $id_currency);
                }
            }
        }

        if (!empty($this->getInputValue($input, 'paypalCaptureStatus'))) {
            $this->savePayPalOrderDetail($transaction, $input, true);
        }
        $transaction->status = $status_id;
        $transaction->save();

        $id_order_payment = (int) Db::getInstance()->getValue(
            'SELECT `id_order_payment`
            FROM `' . _DB_PREFIX_ . 'order_invoice_payment`
            WHERE `id_order` =  ' . $order->id
        );


        if ($id_order_payment) {
            Db::getInstance()->execute(
                'UPDATE `'._DB_PREFIX_.'order_payment`
                SET `order_reference` = "'.pSQL($order->reference).'",
                    `transaction_id` = "'.pSQL($transaction_id).'",
                    `card_number` = "'.pSQL((string)($this->getInputValue($input, 'cardPanStarred') ?? '')).'",
                    `card_expiration` = "'.pSQL((string)($this->getInputValue($input, 'cardExpiryDate') ?? '')).'",
                    `card_brand` = "'.pSQL((string)($this->getInputValue($input, 'cardSchemeName') ?? '')).'"
                WHERE  `id_order_payment` = '.$id_order_payment
            );
        }

        return $order;
    }

    public function saveCard($input) {
        try {
            $paymentMethod = $this->getInputValue($input, 'paymentMethod');
            $accountId = $this->getInputValue($input, 'accountId');
            $success = $this->getInputValue($input, 'success');
            $cardTokenId = $this->getInputValue($input, 'cardTokenId');
            $cardPanStarred = $this->getInputValue($input, 'cardPanStarred');
            $cardSchemeId = $this->getInputValue($input, 'cardSchemeId');
            $cardSchemeName = $this->getInputValue($input, 'cardSchemeName');
            $cardExpiryDate = $this->getInputValue($input, 'cardExpiryDate');
            $cardholderName = $this->getInputValue($input, 'cardholderName');

            if ($paymentMethod == 'card' && $accountId && $success) {
                $card = new DnapaymentsAccountCard();
                $card->getCard($accountId, $cardTokenId);
        
                $card->cardPanStarred = $cardPanStarred;
                $card->cardSchemeId = $cardSchemeId;
                $card->cardSchemeName = $cardSchemeName;
                $card->cardExpiryDate = $cardExpiryDate;
                $card->cardholderName = $cardholderName;
    
                $card->save();
            }
        }
        catch (\Exception $e) {
            PrestaShopLogger::addLog($e->getMessage(), 3);
        }
    }

    private function savePayPalOrderDetail($transaction, $input, $isAddOrderNode)
    {
        try {
            $newStatus = $this->getInputValue($input, 'paypalOrderStatus');
            $newCaptureStatus = $this->getInputValue($input, 'paypalCaptureStatus');
            $newReason = $this->getInputValue($input, 'paypalCaptureStatusReason');

            $prevStatus = $transaction->paypal_status;
            $prevCaptureStatus = $transaction->paypal_capture_status;
            $prevReason = $transaction->paypal_capture_status_reason;

            if ($isAddOrderNode) {
                $errorText = '';

                if ($prevStatus !== $newStatus) {
                    if (!empty($prevStatus)) {
                        $errorText .= sprintf('DNA Payments paypal status was changed from "%s" to "%s". ', $prevStatus, $newStatus);
                    } else {
                        $errorText .= sprintf('DNA Payments paypal status is "%s". ', $newStatus);
                    }
                }

                if ($prevCaptureStatus !== $newCaptureStatus) {
                    if (!empty($prevCaptureStatus)) {
                        $errorText .= sprintf('DNA Payments paypal capture status was changed from "%s" to "%s". ', $prevCaptureStatus, $newCaptureStatus);
                    } else {
                        $errorText .= sprintf('DNA Payments paypal capture status is "%s". ', $newCaptureStatus);
                    }
                }

                if ($prevReason !== $newReason) {
                    if (!empty($prevReason)) {
                        $errorText .= ($newReason ? 'DNA Payments paypal capture status reason was changed: ' . $newReason . '.' : '');
                    } else {
                        $errorText .= ($newReason ? 'Reason:  ' . $newReason . '.' : '');
                    }
                }

                if (strlen($errorText) > 0) {
                    $orderMessage = new Message();
                    $orderMessage->id_order = $transaction->id_order;
                    $orderMessage->message = $errorText;
                    $orderMessage->private = true;
                    $orderMessage->save();
                }
            }

            $transaction->paypal_status = $newStatus;
            $transaction->paypal_capture_status = $newCaptureStatus;
            $transaction->paypal_capture_status_reason = $newReason;
        } catch (Exception $exception) {
            return false;
        }
    }

    public function getBacklink($cart, $order_id) {
        return Configuration::get('DNA_PAYMENT_BACK_LINK') ? $this->module->getBaseUrl().Configuration::get('DNA_PAYMENT_BACK_LINK') : $this->getOrderConfirmationLink($cart, $order_id);
    }

    public function getFailureBackLink() {
        return Configuration::get('DNA_PAYMENT_FAILURE_BACK_LINK') ? $this->module->getBaseUrl().Configuration::get('DNA_PAYMENT_FAILURE_BACK_LINK') : Context::getContext()->link->getPageLink('order', true);
    }

    public function getOrderConfirmationLink($cart, $order_id)
    {
        $url = Context::getContext()->link->getPageLink('order-confirmation', true);
        $url .= '?key=' . $cart->secure_key;
        $url .= '&total=' . $cart->getOrderTotal();
        $url .= '&id_cart=' . $cart->id;
        $url .= '&id_order=' . $order_id;
        $url .= '&id_module=' . $this->module->id;

        return $url;
    }

}
