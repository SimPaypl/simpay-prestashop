<?php

declare(strict_types=1);

namespace SimPaypl\PrestaShop\Service;

use Configuration;
use Customer;
use Db;
use SimPay\SDK\Configuration as SdkConfiguration;
use SimPay\SDK\Http\CurlHttpClient;
use SimPay\SDK\Http\HttpClientInterface;
use SimPaypl\PrestaShop\Form\SimpayDataConfiguration;
use SimPaypl\PrestaShop\Helper\SimPayLogger;
use Validate;

/**
 * BLIK OneClick (Level 0 + Alias UID).
 *
 * A customer may have the shop saved in several banking apps: each one is a separate alias
 * with its own SimPay UUID and BLIK key, so the table keeps one row per alias UUID.
 * The banking app label (appLabel) comes from BLIK - once the alias is active SimPay returns it
 * in the alias `label`. It is stored when the alias_active IPN arrives, so the checkout reads the database only.
 */
final class SimPayBlikAliasService
{
    public const STATUS_ACTIVE = 'alias_active';

    private const ALIAS_VALUE_PREFIX = 'customer_';
    private const API_TIMEOUT = 5;

    private ?HttpClientInterface $httpClient;

    public function __construct(?HttpClientInterface $httpClient = null)
    {
        $this->httpClient = $httpClient;
    }

    /**
     * Check if OneClick is enabled in module configuration.
     */
    public function isOneClickEnabled(): bool
    {
        return (bool) Configuration::get(SimpayDataConfiguration::BLIK_ONECLICK_ENABLED);
    }

    /**
     * Alias UID label: lets the customer recognise their shop account in the banking app.
     * BLIK guidelines: masked e-mail address, e.g. jan.kowalski@wp.pl -> ja...ki@wp...pl.
     */
    public function getAliasLabel(int $customerId): string
    {
        $customer = new Customer($customerId);
        $email = Validate::isLoadedObject($customer) ? (string) $customer->email : '';

        if ($email === '') {
            return (string) Configuration::get('PS_SHOP_NAME');
        }

        return self::maskEmail($email);
    }

    /**
     * Shortens every part of the e-mail (split by @) to its first and last two characters.
     */
    public static function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);

        return implode('@', array_map(static function (string $part): string {
            $length = mb_strlen($part);
            if ($length <= 4) {
                return $length > 1 ? mb_substr($part, 0, 1) . '...' : $part;
            }

            return mb_substr($part, 0, 2) . '...' . mb_substr($part, -2);
        }, $parts));
    }

    /**
     * Get alias value for a customer (their unique ID in our system).
     */
    public function getAliasValue(int $customerId): string
    {
        return self::ALIAS_VALUE_PREFIX . $customerId;
    }

    /**
     * Active aliases (saved banking apps) of a customer, oldest first.
     *
     * @return array<int, array{uuid: string, app_label: string}>
     */
    public function getActiveAliases(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }

        $rows = Db::getInstance()->executeS(sprintf(
            "SELECT `alias_uuid`, `app_label` FROM `%ssimpay_blik_alias` WHERE `id_customer` = %d AND `status` = '%s' AND `alias_uuid` IS NOT NULL ORDER BY `created_at` ASC, `id_simpay_blik_alias` ASC",
            _DB_PREFIX_,
            $customerId,
            self::STATUS_ACTIVE
        ));

        return array_map(static fn (array $row): array => [
            'uuid' => (string) $row['alias_uuid'],
            'app_label' => (string) ($row['app_label'] ?? ''),
        ], is_array($rows) ? $rows : []);
    }

    /**
     * Active alias of the customer with the given UUID, or null when it does not belong to them.
     */
    public function findActiveAliasByUuid(int $customerId, string $aliasUuid): ?array
    {
        if ($customerId <= 0 || $aliasUuid === '') {
            return null;
        }

        $row = Db::getInstance()->getRow(sprintf(
            "SELECT * FROM `%ssimpay_blik_alias` WHERE `id_customer` = %d AND `alias_uuid` = '%s' AND `status` = '%s'",
            _DB_PREFIX_,
            $customerId,
            pSQL($aliasUuid),
            self::STATUS_ACTIVE
        ));

        return is_array($row) && !empty($row) ? $row : null;
    }

    /**
     * Stores an alias confirmed by the blik:alias_status_changed IPN.
     * Each banking app gets its own row, so a second app never overwrites the first one.
     *
     * @param string $label `label` from the IPN: the banking app label, unless SimPay still sends the shop's label
     */
    public function activateAlias(string $aliasValue, string $aliasUuid, string $status, string $label = ''): bool
    {
        $customerId = $this->getCustomerIdFromAliasValue($aliasValue);
        if ($customerId <= 0) {
            SimPayLogger::warning('BLIK alias activation: unknown alias value', [
                'alias_value' => $aliasValue,
                'alias_uuid' => $aliasUuid,
            ]);
            return false;
        }

        $appLabel = $this->toAppLabel($customerId, $label);
        if ($appLabel === '') {
            $appLabel = $this->fetchAppLabelFromApi($customerId, $aliasUuid);
        }

        return $this->upsertAlias($customerId, $aliasValue, $aliasUuid, $status, $appLabel);
    }

    /**
     * Update alias status (e.g. unregistered, expired).
     */
    public function updateAliasStatus(string $aliasUuid, string $status): bool
    {
        return (bool) Db::getInstance()->update('simpay_blik_alias', [
            'status' => pSQL($status),
            'updated_at' => date('Y-m-d H:i:s'),
        ], sprintf("`alias_uuid` = '%s'", pSQL($aliasUuid)));
    }

    /**
     * Alias sent with every BLIK code payment of a logged-in customer, so the banking app
     * can offer to save the shop (also in another banking app).
     */
    public function buildRegistrationAliasPayload(int $customerId): array
    {
        return [
            'value' => $this->getAliasValue($customerId),
            'type' => 'UID',
            'label' => $this->getAliasLabel($customerId),
        ];
    }

    /**
     * Customer ID encoded in the alias value (customer_{id}).
     */
    private function getCustomerIdFromAliasValue(string $aliasValue): int
    {
        if (!preg_match('/^' . preg_quote(self::ALIAS_VALUE_PREFIX, '/') . '(\d+)$/', $aliasValue, $m)) {
            return 0;
        }

        return (int) $m[1];
    }

    /**
     * Until BLIK confirms the alias SimPay holds the label sent by the shop - never show it as appLabel.
     */
    private function toAppLabel(int $customerId, string $label): string
    {
        $label = trim($label);
        $shopLabels = [$this->getAliasLabel($customerId), (string) Configuration::get('PS_SHOP_NAME')];

        return in_array($label, $shopLabels, true) ? '' : $label;
    }

    private function upsertAlias(int $customerId, string $aliasValue, string $aliasUuid, string $status, string $appLabel): bool
    {
        $now = date('Y-m-d H:i:s');
        $db = Db::getInstance();

        $data = [
            'status' => pSQL($status),
            'updated_at' => $now,
        ];
        if ($appLabel !== '') {
            $data['app_label'] = pSQL($appLabel);
        }

        $exists = (int) $db->getValue(sprintf(
            "SELECT `id_simpay_blik_alias` FROM `%ssimpay_blik_alias` WHERE `alias_uuid` = '%s'",
            _DB_PREFIX_,
            pSQL($aliasUuid)
        ));

        if ($exists > 0) {
            return (bool) $db->update('simpay_blik_alias', $data, sprintf('`id_simpay_blik_alias` = %d', $exists));
        }

        return (bool) $db->insert('simpay_blik_alias', $data + [
            'id_customer' => $customerId,
            'alias_uuid' => pSQL($aliasUuid),
            'alias_value' => pSQL($aliasValue),
            'alias_label' => pSQL($this->getAliasLabel($customerId)),
            'created_at' => $now,
        ], false, true, Db::INSERT_IGNORE); // a repeated IPN may store the same alias at once
    }

    /**
     * Banking app label of one alias: GET /payment/{serviceId}/blik/aliases?filter[uuid]=...
     * Used only when the IPN did not carry it. Returns '' when unavailable.
     */
    private function fetchAppLabelFromApi(int $customerId, string $aliasUuid): string
    {
        $serviceId = (string) Configuration::get(SimpayDataConfiguration::SERVICE_ID);
        $token = (string) Configuration::get(SimpayDataConfiguration::API_PASSWORD);
        if ($serviceId === '' || $token === '' || $aliasUuid === '') {
            return '';
        }

        $url = sprintf(
            '%s/payment/%s/blik/aliases?%s',
            SdkConfiguration::API_BASE_URL,
            rawurlencode($serviceId),
            http_build_query(['filter' => ['uuid' => $aliasUuid]])
        );

        try {
            $response = ($this->httpClient ?? new CurlHttpClient())->request('GET', $url, [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
                'X-SIM-PLATFORM' => 'prestashop',
                'X-SIM-PLATFORM-VERSION' => _PS_VERSION_,
            ], null, self::API_TIMEOUT);
        } catch (\Throwable $e) {
            SimPayLogger::warning('BLIK alias label fetch failed', ['exception' => $e->getMessage()]);
            return '';
        }

        $json = $response->toArray();
        $alias = $json['data'][0] ?? null;
        if (!$response->isSuccessful() || !is_array($alias)) {
            SimPayLogger::warning('BLIK alias label fetch failed', [
                'http_status' => $response->getStatusCode(),
                'error_code' => $json['errorCode'] ?? null,
                'alias_uuid' => $aliasUuid,
            ]);
            return '';
        }

        return $this->toAppLabel($customerId, (string) ($alias['label'] ?? ''));
    }
}
