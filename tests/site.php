<?php
/* Uses the test site through MODX's own manager actions: php site.php <folder> <command> [args] */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
list(, $site, $command) = $argv;
$args = array_slice($argv, 3);
ob_start();
require_once $site . '/config.core.php';
$three = is_file(MODX_CORE_PATH . 'src/Revolution/modX.php');
if ($three) {
    require_once MODX_CORE_PATH . 'vendor/autoload.php';
    $modx = new \MODX\Revolution\modX();
} else {
    require_once MODX_CORE_PATH . 'model/modx/modx.class.php';
    $modx = new modX();
}
$modx->initialize('mgr');
$modx->user = $modx->getObject('modUser', array('username' => 'tester'));
$modx->user->set('sudo', true);
$modx->getService('error', 'error.modError');
$log = array(); // not ECHO: MODX reports anything printed while a plugin runs as that plugin's error
$modx->setLogTarget(array('target' => 'ARRAY', 'options' => array('var' => &$log)));
$modx->setLogLevel($modx::LOG_LEVEL_INFO);
set_error_handler(function ($type, $message, $file, $line) use (&$log) {
    if (strpos($file, 'modplugin') !== false) {
        $log[] = "PHP fault in a plugin: {$message} ({$file}:{$line})";
    }
    return true;
});

$run = function ($two, $newer, $properties = array()) use ($modx, $three, &$log) {
    $response = $modx->runProcessor($three ? $newer : $two, $properties);
    if (!$response || $response->isError()) {
        while (ob_get_level()) {
            ob_end_flush();
        }
        fwrite(STDERR, implode("\n", $log) . "\n" . $two . ' failed: ' . ($response ? json_encode($response->getAllErrors()) : 'not found') . "\n");
        exit(1);
    }
    return $response;
};

$out = array();
switch ($command) {
    case 'install': // path to a .transport.zip
        copy($args[0], MODX_CORE_PATH . 'packages/' . basename($args[0]));
        $run('workspace/packages/scanlocal', 'Workspace/Packages/ScanLocal');
        $run('workspace/packages/install', 'Workspace/Packages/Install', array('signature' => basename($args[0], '.transport.zip')));
        break;

    case 'name-package': // signature, name: modx.com gives a package its own name
        $run('workspace/packages/update', 'Workspace/Packages/Update', array('signature' => $args[0], 'package_name' => $args[1]));
        break;

    case 'uninstall': // signature, 0 preserve | 1 uninstall | 2 restore
        $run('workspace/packages/uninstall', 'Workspace/Packages/Uninstall', array('signature' => $args[0], 'preexisting_mode' => (int) $args[1]));
        break;

    case 'set': // key value, as a system setting
    case 'set-web': // key value, as a setting of the web context
        $class = $command === 'set' ? 'modSystemSetting' : 'modContextSetting';
        $id = $command === 'set' ? array('key' => $args[0]) : array('context_key' => 'web', 'key' => $args[0]);
        $setting = $modx->getObject($class, $id);
        if (!$setting) {
            $setting = $modx->newObject($class);
            $setting->fromArray($id, '', true, true);
        }
        $setting->set('value', $args[1]);
        $setting->save();
        break;

    case 'disable': // plugin name, 0|1
        $plugin = $modx->getObject('modPlugin', array('name' => $args[0]));
        $plugin->set('disabled', (bool) $args[1]);
        $plugin->save();
        break;

    case 'state':
        foreach ($modx->getCollection('modPlugin') as $plugin) {
            $events = array();
            foreach ($plugin->getMany('PluginEvents') as $event) {
                $events[] = $event->get('event');
            }
            $category = $plugin->getOne('Category');
            $out['plugins'][] = array('name' => $plugin->get('name'), 'description' => $plugin->get('description'), 'code' => $plugin->get('plugincode'),
                'disabled' => (bool) $plugin->get('disabled'), 'events' => $events, 'category' => $category ? $category->get('category') : null);
        }
        foreach ($modx->getCollection('modSystemSetting', array('key:LIKE' => 'cloudflare.%')) as $setting) {
            $out['settings'][$setting->get('key')] = $setting->get('value');
        }
        $list = $run('workspace/packages/getlist', 'Workspace/Packages/GetList', array('limit' => 0))->getResponse();
        $list = is_string($list) ? json_decode($list, true) : $list;
        foreach ($list['results'] as $package) {
            if (strpos($package['signature'], 'purgecloudflare-') === 0) {
                $out['listed'][] = $package['signature'] . ' as ' . $package['package_name'];
            }
        }
        $out['categories'] = $modx->getCount('modCategory', array('category' => 'CloudFlare'));
        $out['namespaces'] = $modx->getCount('modNamespace', array('name' => 'cloudflare'));
        break;

    case 'clear-cache': // Manage > Clear Cache
        $run('system/clearcache', 'System/ClearCache');
        break;

    case 'create-page': // parent id
        $page = $run('resource/create', 'Resource/Create', array('pagetitle' => 'Page ' . uniqid(), 'parent' => (int) $args[0], 'context_key' => 'web', 'published' => 1, 'template' => 0))->getObject();
        $out['id'] = $page['id'];
        break;

    case 'save-page': // id
        $run('resource/update', 'Resource/Update', $modx->getObject('modResource', (int) $args[0])->toArray());
        break;

    default:
        fwrite(STDERR, 'Unknown command ' . $command . "\n");
        exit(1);
}
if (in_array($command, array('install', 'uninstall', 'set', 'set-web', 'disable'))) {
    $modx->setLogLevel($modx::LOG_LEVEL_FATAL);
    $modx->cacheManager->deleteTree(MODX_CORE_PATH . 'cache/', array('deleteTop' => false, 'skipDirs' => false, 'extensions' => array()));
}
while (ob_get_level()) {
    ob_end_flush();
}
echo "\n" . implode("\n", $log) . "\nJSON:" . json_encode($out) . "\n";
