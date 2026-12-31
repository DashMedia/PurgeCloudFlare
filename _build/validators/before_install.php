<?php
/**
 * Runs before anything is changed. An upgrade switches disabled plugins back on, so note which ones
 * are disabled. after_install.php switches them off again.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */
$modx = $transport->xpdo;
if ($options[$transport::PACKAGE_ACTION] === $transport::ACTION_UNINSTALL
    || $modx->getOption('cloudflare.disabled_plugins', null, null) !== null) {
    return true; // MODX can run this more than once: only the first run sees the site as it was
}
$disabled = array();
foreach (array('PurgeCache', 'PurgeSingleFile') as $name) {
    $plugin = $modx->getObject('modPlugin', array('name' => $name));
    if ($plugin && $plugin->get('disabled')) {
        $disabled[] = $name;
    }
}
$modx->setOption('cloudflare.disabled_plugins', implode(',', $disabled));
return true;
