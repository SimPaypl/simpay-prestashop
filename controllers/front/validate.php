<?php

declare(strict_types=1);

use SimPaypl\PrestaShop\Service\SimPayPaymentAttemptService;
use SimPaypl\PrestaShop\Service\SimPayRetryPaymentService;
use SimPaypl\PrestaShop\Form\SimpayDataConfiguration;
use SimPaypl\PrestaShop\Helper\SimPayLogger;
use SimPaypl\PrestaShop\Helper\SimPayChannelCache;
use SimPaypl\PrestaShop\Service\SimPayPaymentRequestBuilder;
use SimPay\SDK\SimPay as SimPaySDK;

final class SimpayValidateModuleFrontController extends ModuleFrontController
{
    /** @var Simpay */
    public $module;

    private bool $isRetryFlow = false;
    private ?Order $retryOrder = null;

    public function postProcess()
    {
        $this->assertModuleIsActive();
        $this->prepareRetryContext();

        if (!$this->checkIfContextIsValid()) {
            $this->redirectToOrder();
            return;
        }

        if (!$this->checkIfPaymentOptionIsAvailable()) {
            $this->redirectToOrder();
            return;
        }

        $providedToken = (string) Tools::getValue('token');
        if (!$this->isRetryFlow) {
            $expectedToken = Tools::getToken('simpay');

            if ($expectedToken !== $providedToken) {
                PrestaShopLogger::addLog('[SimPay] Invalid payment token', 3);
                $this->redirectToOrder();
                return;
            }
        }

        /** @var Cart $cart */
        $cart = $this->context->cart;

        /** @var Currency $currency */
        $currency = $this->context->currency;

        $attemptService = $this->module->getService(SimPayPaymentAttemptService::class);

        $customer = new Customer($cart->id_customer);
        if (false === Validate::isLoadedObject($customer)) {
            $this->redirectToOrder();
            return;
        }

        /** @var SimPaySDK $simpay */
        $simpay = $this->module->getService(SimPaySDK::class);

        $method = Tools::getValue('method');
        if (!$method && Tools::getValue('simpay_method_choice')) {
            $method = Tools::getValue('simpay_method_choice');
        }

        /** @var SimPayChannelCache $channelCache */
        $channelCache = $this->module->getService(SimPayChannelCache::class);
        $channels = $channelCache->get();
        $allowedChannelIds = array_column($channels, 'id');

        if ($method && !in_array($method, $allowedChannelIds, true)) {
            $method = null;
        }

        /** @var SimPayPaymentRequestBuilder $builder */
        $builder = $this->module->getService(SimPayPaymentRequestBuilder::class);

        // The order is created before the transaction, so SimPay receives the real order ID
        if ($this->isRetryFlow) {
            $order = $this->retryOrder;
            $amount = (float) $order->total_paid_tax_incl;
        } else {
            $amount = (float) $cart->getOrderTotal();
            $this->module->validateOrder(
                (int) $cart->id,
                (int) Configuration::get(Simpay::CONFIG_OS_AWAITING),
                $amount,
                $this->trans('SimPay', [], 'Modules.Simpay.Shop'),
                null,
                null,
                $currency->id,
                false,
                $customer->secure_key,
            );

            $order = new Order((int) $this->module->currentOrder);
        }

        if (!Validate::isLoadedObject($order)) {
            $this->redirectToOrder();
            return;
        }

        $payload = $builder->build($cart, $customer->secure_key, $method ?: null, (int) $order->id, $amount);

        try {
            $json = $simpay->client()->createTransaction($payload);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog(
                'SimPayPayment: Generate error: ' . $e->getMessage(),
                3,
                0,
                'Cart',
                $cart->id,
                true,
            );

            $this->errors[] = $this->trans(
                'We could not initialize the payment. Please try again or contact the shop.',
                [],
                'Modules.Simpay.Shop'
            );

            // The cart has already become an order - let the customer pay for it instead of going back to checkout
            /** @var SimPayRetryPaymentService $retryService */
            $retryService = $this->module->getService(SimPayRetryPaymentService::class);
            $this->redirectWithNotifications(
                $retryService->getRetryUrl($order)
                    ?: $this->context->link->getModuleLink($this->module->name, 'failed', [], true)
            );
            return;
        }

        $transactionId = (string) ($json['data']['transactionId'] ?? '');
        if ($this->isRetryFlow) {
            $this->refreshOrderStateAfterRetry();
        }

        // Store transaction ID in native PrestaShop order_payment (for BaseLinker, ERP, etc.)
        $attemptService->syncOrderPaymentTransactionId($order, $transactionId);

        SimPayLogger::setDefaultOrderId((int) $order->id);
        SimPayLogger::info($this->trans('Order payment started', [], 'Modules.Simpay.Logs'), [
            'transaction_id' => $transactionId,
            'flow' => $this->isRetryFlow
                ? $this->trans('Repayment', [], 'Modules.Simpay.Logs')
                : $this->trans('Checkout', [], 'Modules.Simpay.Logs'),
        ]);

        $attemptService->registerAttempt(
            $order,
            $transactionId,
            $method ?: null,
            $this->isRetryFlow ? 'retry' : 'checkout'
        );

        $this->setTemplate('module:simpay/views/templates/front/validate.tpl');
        $this->context->smarty?->assign([
            'action' => $json['data']['redirectUrl']
        ]);
    }

    private function assertModuleIsActive(): void
    {
        if (!Module::isEnabled($this->module->name)) {
            die($this->trans('This payment method is not available.', [], 'Modules.Simpay.Shop'));
        }

        if (!$this->module->active) {
            die($this->trans('SimPay module module isn\'t active.', [], 'Modules.Simpay.Shop'));
        }
    }

    private function checkIfContextIsValid(): bool
    {
        if (null === $this->context->cart) {
            return false;
        }

        if (null === $this->context->currency) {
            return false;
        }

        return Validate::isLoadedObject($this->context->cart)
            && Validate::isUnsignedInt($this->context->cart->id_customer)
            && Validate::isUnsignedInt($this->context->cart->id_address_delivery)
            && Validate::isUnsignedInt($this->context->cart->id_address_invoice);
    }

    private function checkIfPaymentOptionIsAvailable(): bool
    {
        $modules = Module::getPaymentModules();

        if (empty($modules)) {
            return false;
        }

        foreach ($modules as $module) {
            if (isset($module['name']) && $this->module->name === $module['name']) {
                return true;
            }
        }

        return false;
    }

    private function redirectToOrder(): void
    {
        /** @var Link $link */
        $link = $this->context->link;

        Tools::redirect($link->getPageLink(
            'order',
            true,
            (int)$this->context->language?->id,
            [
                'step' => 1,
            ]
        ));
    }

    private function prepareRetryContext(): void
    {
        $retryOrderId = (int) Tools::getValue('retry_order_id');
        if ($retryOrderId <= 0) {
            return;
        }

        if (!(bool) Configuration::get(SimpayDataConfiguration::REPAYMENT_ENABLED)) {
            return;
        }

        $retryToken = (string) Tools::getValue('retry_token');
        /** @var SimPayRetryPaymentService $retryService */
        $retryService = $this->module->getService(SimPayRetryPaymentService::class);

        $order = new Order($retryOrderId);
        if (
            !Validate::isLoadedObject($order)
            || $order->module !== $this->module->name
            || !$retryService->isValidRetryToken($order, $retryToken)
            || !\Simpay::isRetryableState((int) $order->current_state)
        ) {
            $this->redirectToOrder();
        }

        $cart = new Cart((int) $order->id_cart);
        $customer = new Customer((int) $order->id_customer);
        if (!Validate::isLoadedObject($cart) || !Validate::isLoadedObject($customer)) {
            $this->redirectToOrder();
        }

        $formToken = (string) Tools::getValue('retry_form_token');
        $sessionToken = $this->getStoredRetryFormToken();

        if ($formToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $formToken)) {
            $this->clearRetryFormToken();
            $this->redirectToOrder();
        }

        $this->clearRetryFormToken();

        $this->context->cart = $cart;
        $this->context->customer = $customer;
        $this->context->currency = new Currency((int) $cart->id_currency);
        $this->context->cookie->id_cart = (int) $cart->id;
        $this->context->cookie->id_currency = (int) $cart->id_currency;
        $this->context->cookie->id_customer = (int) $customer->id;
        $this->context->cookie->id_address_delivery = (int) $cart->id_address_delivery;
        $this->context->cookie->id_address_invoice = (int) $cart->id_address_invoice;

        $this->module->currentOrder = (int) $order->id;
        $this->isRetryFlow = true;
        $this->retryOrder = $order;

        SimPayLogger::setDefaultOrderId((int) $order->id);
        SimPayLogger::info(
            $this->trans('Repayment initiated by customer', [], 'Modules.Simpay.Logs'),
            ['id_order' => (int) $order->id]
        );
    }

    private function refreshOrderStateAfterRetry(): void
    {
        if (
            !$this->retryOrder
            || !(bool) Configuration::get(SimpayDataConfiguration::REPAYMENT_ENABLED)
        ) {
            return;
        }

        $awaitingState = (int) Configuration::get(Simpay::CONFIG_OS_AWAITING);
        if ($awaitingState <= 0 || (int) $this->retryOrder->current_state === $awaitingState) {
            return;
        }

        $history = new OrderHistory();
        $history->id_order = (int) $this->retryOrder->id;
        $history->changeIdOrderState($awaitingState, (int) $this->retryOrder->id, false);
        $history->save();
        $this->retryOrder->current_state = $awaitingState;
    }

    private function clearRetryFormToken(): void
    {
        if (!isset($this->context->cookie)) {
            return;
        }

        unset($this->context->cookie->simpay_retry_form_token);
        $this->context->cookie->write();
    }

    private function getStoredRetryFormToken(): string
    {
        if (!isset($this->context->cookie->simpay_retry_form_token)) {
            return '';
        }

        return (string) $this->context->cookie->simpay_retry_form_token;
    }
}
