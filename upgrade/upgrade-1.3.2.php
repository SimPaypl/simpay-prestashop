<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.3.2: BLIK OneClick - one alias per banking app.
 * A customer may save the shop in several banking apps, each one is a separate alias (UUID),
 * so the unique key moves from alias_value to alias_uuid. New `app_label` column keeps
 * the banking app label (appLabel) shown next to "BLIK without code".
 *
 * @param Simpay $object
 * @return bool
 */
function upgrade_module_1_3_2($object)
{
    $table = '`' . _DB_PREFIX_ . 'simpay_blik_alias`';
    $db = Db::getInstance();

    // Rows waiting for the IPN without a UUID are no longer used - aliases are stored once BLIK confirms them
    $statements = [
        'ALTER TABLE ' . $table . ' ADD COLUMN `app_label` VARCHAR(128) DEFAULT NULL AFTER `alias_label`',
        'DELETE FROM ' . $table . ' WHERE `alias_uuid` IS NULL OR `alias_uuid` = \'\'',
        'ALTER TABLE ' . $table . ' DROP INDEX `uniq_simpay_blik_value`',
        'ALTER TABLE ' . $table . ' ADD KEY `idx_simpay_blik_value` (`alias_value`)',
        'ALTER TABLE ' . $table . ' ADD UNIQUE KEY `uniq_simpay_blik_uuid` (`alias_uuid`)',
    ];

    foreach ($statements as $sql) {
        try {
            $db->execute($sql);
        } catch (\Throwable $e) {
            // Column or index may already be in the target state
            PrestaShopLogger::addLog('[simpay][upgrade 1.3.2] ' . $e->getMessage(), 1);
        }
    }

    return true;
}
