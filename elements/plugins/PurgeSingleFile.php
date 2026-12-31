<?php
/**
 * @name PurgeSingleFile
 * @description This is used to clear individual URL's from CloudFlare when they are saved
 * @PluginEvents OnDocFormSave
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

$page_url = '';
if ($mode != 'new') {
    $page_url = $modx->makeUrl($resource->get('id'), '', '', 'full');
} else {
    // resource created, clear starting at parent
    $parent_id = $resource->get('parent');
    if ($parent_id != 0) {
        $parent = $modx->getObject('modResource', $parent_id);
        $page_url = $modx->makeUrl($parent->get('id'), '', '', 'full');
    }
}

$context = $modx->getContext($resource->getOne('Context')->key);
$http_host = str_replace("www.", "", (string) $context->getOption('http_host'));

if (!$context->getOption('cf_skip') && $page_url && $token !== '' && $http_host !== '') {

    /*
     * Get Zone ID
     */

    $zones = $cf_request('GET', 'zones?name=' . urlencode($http_host) . '&status=active&page=1&per_page=20&order=status&direction=desc&match=all');

    if (!$zones['success']) {
        $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $http_host . '): zone lookup failed: ' . $zones['error']);
    } elseif (empty($zones['result'][0]['id'])) {
        $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $http_host . '): no active zone found. Check the http_host setting, and that the API token has Zone Read access to this domain');
    } else {
        $purge = $cf_request('POST', 'zones/' . $zones['result'][0]['id'] . '/purge_cache', array('files' => array($page_url)));

        if ($purge['success']) {
            $modx->log(MODX_LOG_LEVEL_INFO, 'File cleared from CloudFlare cache: ' . $page_url);
        } else {
            $modx->log(MODX_LOG_LEVEL_ERROR, 'CloudFlare (' . $http_host . '): ' . $page_url . ' not cleared: ' . $purge['error']);
        }
    }
}
