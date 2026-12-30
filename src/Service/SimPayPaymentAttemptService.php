<?php

declare(strict_types=1);

namespace SimPaypl\PrestaShop\Service;

use Db;
use Order;
use OrderPayment;
use Configuration;
use SimPaypl\PrestaShop\Form\SimpayDataConfiguration;
use SimPaypl\PrestaShop\Helper\SimPayLogger;

final class SimPayPaymentAttemptService
{
    /**
     * @param bool $isActive false for a BLIK attempt saved before SimPay accepts it: a payment is still matched
     *                       with the order, but a rejection does not change the order state
     */
    public function registerAttempt(Order $order, string $transactionId, ?string $channel, string $flowType, bool $isActive = true): void
    {
        $now = date('Y-m-d H:i:s');
        $orderId = (int) $order->id;

        if ($isActive) {
            $this->deactivateScope($orderId, $now);
        }

        Db::getInstance()->insert('simpay_payment_attempt', [
            'id_order' => $orderId,
            'id_cart' => (int) $order->id_cart,
            'transaction_id' => pSQL($transactionId),
            'channel' => $channel ? pSQL($channel) : null,
            'payment_type' => pSQL($flowType),
            'status' => 'transaction_new',
            'is_active' => (int) $isActive,
            'commission_mode' => pSQL((string) (Configuration::get(SimpayDataConfiguration::COMMISSION_MODE) ?: 'merchant')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * SimPay accepted the BLIK payment: from now on this is the order's current attempt.
     */
    public function markBlikAccepted(Order $order, string $transactionId, string $status): void
    {
        $this->deactivateScope((int) $order->id, date('Y-m-d H:i:s'));
        $this->updateNewAttempt($transactionId, ['status' => pSQL($status), 'is_active' => 1]);
    }

    public function markBlikRejected(string $transactionId): void
    {
        $this->updateNewAttempt($transactionId, ['status' => 'blik_code_failed']);
    }

    /**
     * Never overwrites a status that a webhook has saved in the meantime.
     *
     * @param array<string, int|string> $data
     */
    private function updateNewAttempt(string $transactionId, array $data): void
    {
        Db::getInstance()->update(
            'simpay_payment_attempt',
            $data + ['updated_at' => date('Y-m-d H:i:s')],
            'transaction_id = \'' . pSQL($transactionId) . '\' AND status = \'transaction_new\''
        );
    }

    public function findByTransactionId(string $transactionId): ?array
    {
        $sql = sprintf(
            'SELECT * FROM `%1$ssimpay_payment_attempt` WHERE `transaction_id` = \'%2$s\'',
            _DB_PREFIX_,
            pSQL($transactionId)
        );

        $row = Db::getInstance()->getRow($sql);

        return $row ?: null;
    }

    public function findByOrderId(int $orderId): array
    {
        $sql = sprintf(
            'SELECT * FROM `%1$ssimpay_payment_attempt` WHERE `id_order` = %2$d ORDER BY `created_at` DESC',
            _DB_PREFIX_,
            $orderId
        );

        return (array) Db::getInstance()->executeS($sql);
    }

    public function updateStatus(string $transactionId, string $status, bool $deactivate = false, ?string $channel = null): void
    {
        $data = [
            'status' => pSQL($status),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($deactivate) {
            $data['is_active'] = 0;
        }

        if (is_string($channel) && $channel !== '') {
            $data['channel'] = pSQL($channel);
        }

        Db::getInstance()->update(
            'simpay_payment_attempt',
            $data,
            'transaction_id = \'' . pSQL($transactionId) . '\''
        );
    }

    private function deactivateScope(int $orderId, string $now): void
    {
        Db::getInstance()->update(
            'simpay_payment_attempt',
            [
                'is_active' => 0,
                'updated_at' => $now,
            ],
            'id_order = ' . $orderId
        );
    }

    /**
     * Update native PrestaShop order_payment with SimPay transaction ID.
     * Makes the transaction visible to external integrations (BaseLinker, ERP, etc.)
     */
    public function syncOrderPaymentTransactionId(Order $order, string $transactionId): void
    {
        if ($transactionId === '') {
            return;
        }

        try {
            $payments = $order->getOrderPaymentCollection();
            if ($payments && $payments->count() > 0) {
                /** @var OrderPayment $payment */
                $payment = $payments->getLast();
                $payment->transaction_id = $transactionId;
                $payment->save();
            }
        } catch (\Throwable $e) {
            SimPayLogger::warning('Failed to update order_payment transaction_id', [
                'order' => (int) $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
