<?php
/**
 * Runs after the new files and plugins are in place. Plugins that were disabled before stay disabled.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */
$modx = $transport->xpdo;
if ($options[$transport::PACKAGE_ACTION] === $transport::ACTION_UNINSTALL) {
    return true;
}
foreach (array_filter(explode(',', (string) $modx->getOption('cloudflare.disabled_plugins', null, ''))) as $name) {
    $plugin = $modx->getObject('modPlugin', array('name' => $name));
    if ($plugin) {
        $plugin->set('disabled', true);
        $plugin->save();
        $modx->log($modx::LOG_LEVEL_WARN, '[PurgeCloudFlare] The ' . $name . ' plugin was disabled before this install and still is.');
    }
}
$modx->setOption('cloudflare.disabled_plugins', null);
return true;
