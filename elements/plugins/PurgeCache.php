<?php

/**
 * @name PurgeCache
 * @description This is used to clear your CloudFlare cache when the clear cache button is pressed in the main site menu
 * @PluginEvents OnBeforeCacheUpdate
 */

/*
 * API Credentials
 *
 * cloudflare.api_key takes either a scoped API token (recommended) or the
 * legacy Global API Key. Only the Global API Key needs cloudflare.email_address.
 */

$email = trim((string) $modx->getOption('cloudflare.email_address'));
$token = trim((string) $modx->getOption('cloudflare.api_key'));

// Global API Keys start with cfk_, or in the older format are 37-45 lowercase hex characters
$is_global_key = preg_match('/^(cfk_.+|[0-9a-f]{37,45})$/', $token) === 1;

$headers = array('Content-Type: application/json');
if ($is_global_key) {
    $headers[] = 'X-Auth-Email: ' . $email;
    $headers[] = 'X-Auth-Key: ' . $token;
} else {
    $headers[] = 'Authorization: Bearer ' . $token;
}

/*
 * Call the CloudFlare API. Always returns an array with 'success', 'result' and 'error' (readable text)
 */
$cf_request = function ($method, $path, $data = null) use ($headers) {
    $ch = curl_init('https://api.cloudflare.com/client/v4/' . $path);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    }
    $body = curl_exec($ch);
    $curl_error = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $response = is_string($body) ? json_decode($body, true) : null;
    $success = is_array($response) && !empty($response['success']);
    $messages = array();

    if (!$success) {
        $errors = is_array($response) && !empty($response['errors']) ? $response['errors'] : array();
        foreach ($errors as $error) {
            $details = array_merge(array($error), empty($error['error_chain']) ? array() : $error['error_chain']);
            foreach ($details as $detail) {
                $messages[] = $detail['message'] . ' (code ' . $detail['code'] . ')';
            }
        }
        if (!$messages) {
            $messages[] = $curl_error ? $curl_error : 'unexpected response, HTTP ' . $status;
        }
    }

    return array(
        'success' => $success,
        'result' => $success && isset($response['result']) ? $response['result'] : array(),
        'error' => implode('; ', $messages)
    );
};

$contexts = $modx->getCollection('modContext', array('key:NOT IN' => array('mgr')));
foreach ($contexts as $context) {

    $contextObj = $modx->getContext($context->key);
    if ($contextObj->getOption('cf_skip')) {
        continue;
    }

    $http_host = str_replace("www.", "", (string) $contextObj->getOption('http_host'));
    $dev_mode = intval($contextObj->getOption('cloudflare.use_dev'));

    if ($token === '' || $http_host === '') {
        $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $context->key . '): cache not cleared, the ' . ($token === '' ? 'cloudflare.api_key' : 'http_host') . ' setting is empty');
        continue;
    }

    /*
     * Get Zone ID of the context
     */

    $zones = $cf_request('GET', 'zones?name=' . urlencode($http_host) . '&status=active&page=1&per_page=20&order=status&direction=desc&match=all');

    if (!$zones['success']) {
        $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $http_host . '): cache not cleared, zone lookup failed: ' . $zones['error']);
        continue;
    }
    if (empty($zones['result'][0]['id'])) {
        $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $http_host . '): cache not cleared, no active zone found. Check the http_host setting, and that the API token has Zone Read access to this domain');
        continue;
    }
    $zone_id = $zones['result'][0]['id'];

    // purge all cache
    $purge = $cf_request('POST', 'zones/' . $zone_id . '/purge_cache', array('purge_everything' => true));

    if ($purge['success']) {
        $modx->log(MODX_LOG_LEVEL_INFO, 'CloudFlare: cache for ' . $http_host . ' successfully cleared');
    } else {
        $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $http_host . '): cache not cleared: ' . $purge['error']);
    }

    ob_flush();

    // set dev mode to on
    if ($dev_mode == 1) {
        $dev = $cf_request('PATCH', 'zones/' . $zone_id . '/settings/development_mode', array('value' => 'on'));

        if ($dev['success']) {
            $modx->log(MODX_LOG_LEVEL_INFO, 'CloudFlare (' . $http_host . '): Development mode activated');
        } else {
            $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $http_host . '): Development mode not activated: ' . $dev['error']);
        }

        ob_flush();
    }
}
