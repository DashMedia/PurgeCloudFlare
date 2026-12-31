<?php
/**
 * Runs after the new files and plugins are in place. Plugins that were disabled before stay disabled.
 * The package takes the name the site already uses for this extra, so it is listed once.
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

/* MODX lists packages by name. modx.com gives this extra its own name, a package added by hand is named after its file */
$class = class_exists('MODX\\Revolution\\Transport\\modTransportPackage') ? 'MODX\\Revolution\\Transport\\modTransportPackage' : 'transport.modTransportPackage';
$query = $modx->newQuery($class, array('signature:LIKE' => 'purgecloudflare-%', 'signature:!=' => $transport->signature));
$query->sortby('installed', 'DESC');
$query->limit(1);
$other = $modx->getObject($class, $query);
$package = $modx->getObject($class, array('signature' => $transport->signature));
if ($other && $package && $other->get('package_name') && $other->get('package_name') !== $package->get('package_name')) {
    $package->set('package_name', $other->get('package_name'));
    $package->save();
}
return true;
