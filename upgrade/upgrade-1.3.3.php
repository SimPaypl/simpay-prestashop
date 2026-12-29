<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.3.3: one-click update - PrestaShop learns about new versions from the actionListModules hook.
 *
 * @param Simpay $object
 * @return bool
 */
function upgrade_module_1_3_3($object)
{
    return $object->registerHook('actionListModules');
}
