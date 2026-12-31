<?php
/**
 * Builds the MODX transport package.
 *
 *   php _build/build.php /path/to/a/modx/site
 *
 * Use a MODX 2.8 site: a package built on 2.8 installs on MODX 2.8 and 3, one built on 3 does not
 * install on 2.8. The site only supplies the packaging classes and is not changed.
 * The package is written to _packages/.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__) . '/';
$config = require __DIR__ . '/build.config.php';
$namespace = $config['namespace'];

$site = isset($argv[1]) ? rtrim($argv[1], '/') . '/' : '';
if (!is_file($site . 'config.core.php')) {
    fwrite(STDERR, "Usage: php _build/build.php /path/to/a/modx/site\n");
    exit(1);
}
require_once $site . 'config.core.php';
if (!is_file(MODX_CORE_PATH . 'model/modx/transport/modpackagebuilder.class.php')) {
    fwrite(STDERR, "Build on a MODX 2.8 site. Packages built on MODX 3 do not install on 2.8.\n");
    exit(1);
}
require_once MODX_CORE_PATH . 'model/modx/modx.class.php';
$modx = new modX();
$modx->initialize('mgr');
$modx->setLogLevel(modX::LOG_LEVEL_WARN);
$modx->setLogTarget('ECHO');
$cache = $modx->getCacheManager();

/* Copy only what a site needs */
$stage = sys_get_temp_dir() . '/purgecloudflare-build-' . getmypid() . '/';
$source = $stage . $namespace;
mkdir($source, 0755, true);
foreach (array('LICENSE', 'README.md', 'docs', 'elements') as $item) {
    $from = $root . $item;
    $ok = is_dir($from) ? $cache->copyTree($from, $source . '/' . $item) : $cache->copyFile($from, $source . '/' . $item);
    if (!$ok) {
        fwrite(STDERR, "Could not copy {$item}\n");
        exit(1);
    }
}

$modx->loadClass('transport.modPackageBuilder', '', false, true);
$builder = new modPackageBuilder($modx);
$builder->directory = $root . '_packages/';
if (!is_dir($builder->directory)) {
    mkdir($builder->directory, 0755, true);
}
$builder->createPackage($config['name'], $config['version'], $config['release']);
$builder->registerNamespace($namespace, false, true, '{core_path}components/' . $namespace . '/');

/* Plugins: the name, description and events come from the comment at the top of each file */
$plugins = array();
foreach (glob($root . 'elements/plugins/*.php') as $file) {
    $code = file_get_contents($file);
    $tags = array();
    foreach (array('name', 'description', 'PluginEvents') as $tag) {
        if (!preg_match('/^ \* @' . $tag . ' (.+)$/m', $code, $match)) {
            fwrite(STDERR, basename($file) . " has no @{$tag}\n");
            exit(1);
        }
        $tags[$tag] = trim($match[1]);
    }
    $plugin = $modx->newObject('modPlugin');
    $plugin->fromArray(array(
        'name' => $tags['name'],
        'description' => $tags['description'],
        'plugincode' => trim(preg_replace('/^<\?php/', '', $code)),
    ));
    $events = array();
    foreach (array_map('trim', explode(',', $tags['PluginEvents'])) as $name) {
        $event = $modx->newObject('modPluginEvent');
        $event->fromArray(array('event' => $name, 'priority' => 0, 'propertyset' => 0), '', true, true);
        $events[] = $event;
    }
    $plugin->addMany($events, 'PluginEvents');
    $plugins[] = $plugin;
}
$category = $modx->newObject('modCategory');
$category->set('category', $config['category']);
$category->addMany($plugins, 'Plugins');

/* Upgrades replace the plugins' code */
$vehicle = $builder->createVehicle($category, array(
    xPDOTransport::PRESERVE_KEYS => false,
    xPDOTransport::UPDATE_OBJECT => false,
    xPDOTransport::UNIQUE_KEY => 'category',
    xPDOTransport::ABORT_INSTALL_ON_VEHICLE_FAIL => true,
    xPDOTransport::RELATED_OBJECTS => true,
    xPDOTransport::RELATED_OBJECT_ATTRIBUTES => array(
        'Plugins' => array(
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => true,
            xPDOTransport::UNIQUE_KEY => 'name',
            xPDOTransport::RELATED_OBJECTS => true,
            xPDOTransport::RELATED_OBJECT_ATTRIBUTES => array(
                'PluginEvents' => array(
                    xPDOTransport::PRESERVE_KEYS => true,
                    xPDOTransport::UPDATE_OBJECT => false,
                    xPDOTransport::UNIQUE_KEY => array('pluginid', 'event'),
                ),
            ),
        ),
    ),
));
$vehicle->validate('php', array('source' => __DIR__ . '/validators/before_install.php'));
$vehicle->resolve('file', array(
    'source' => $source,
    'target' => "return MODX_CORE_PATH . 'components/';",
));
$vehicle->resolve('php', array('source' => __DIR__ . '/resolvers/after_install.php'));
$builder->putVehicle($vehicle);

/* Settings: an upgrade never changes a site's own values, only the version number */
$settings = include __DIR__ . '/settings.php';
$settings[] = array(
    'key' => 'cloudflare.version',
    'value' => $config['version'],
    'xtype' => 'textfield',
    'namespace' => $namespace,
    'area' => 'cloudflare:default',
);
foreach ($settings as $fields) {
    $setting = $modx->newObject('modSystemSetting');
    $setting->fromArray($fields, '', true, true);
    $builder->putVehicle($builder->createVehicle($setting, array(
        xPDOTransport::PRESERVE_KEYS => true,
        xPDOTransport::UPDATE_OBJECT => $fields['key'] === 'cloudflare.version',
        xPDOTransport::UNIQUE_KEY => 'key',
    )));
}

$builder->setPackageAttributes(array(
    'license' => file_get_contents($root . 'docs/license.txt'),
    'readme' => file_get_contents($root . 'docs/readme.txt'),
    'changelog' => file_get_contents($root . 'docs/changelog.txt'),
));

$built = $builder->pack();
$cache->deleteTree($stage, array('deleteTop' => true, 'skipDirs' => false, 'extensions' => array()));
if (!$built) {
    fwrite(STDERR, "The package could not be built.\n");
    exit(1);
}
echo $builder->directory . $builder->getSignature() . ".transport.zip\n";
