<?php
// Returns current Opepen Edition listings as JSON, cached for 5 minutes.
header('Content-Type: application/json');
header('Cache-Control: no-store');

const CONTRACT = '0x6339e5e072086621540d0362c4e3cea0d643e114';
const SLUG = 'opepen-edition';
const TTL = 300;
$key = require __DIR__ . '/config.php';
$cache = is_writable(__DIR__) ? __DIR__ . '/listings-cache.json'
                              : sys_get_temp_dir() . '/opepen-listings.json';

function serve($file) { readfile($file); exit; }
if (is_file($cache) && time() - filemtime($cache) < TTL) serve($cache);

// After a failed fetch, wait a minute before trying OpenSea again.
$failed = $cache . '.failed';
$backoff = is_file($failed) && time() - filemtime($failed) < 60;

function get($url, $key) {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ["X-API-KEY: $key", 'Accept: application/json']]);
    $body = curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
    if ($body === false || $code !== 200) throw new Exception("OpenSea returned $code");
    return json_decode($body, true);
}

function unavailable($message) {
    http_response_code(503);
    echo json_encode(['error' => $message, 'listings' => (object)[]]);
    exit;
}

try {
    if (!is_string($key) || $key === '') unavailable('OpenSea key is not configured');
    if ($backoff) throw new Exception('Recent OpenSea request failed, retrying shortly');
    $best = [];
    $next = '';
    do {
        $url = 'https://api.opensea.io/api/v2/listings/collection/' . SLUG . '/best?limit=200'
             . ($next ? '&next=' . urlencode($next) : '');
        $body = get($url, $key);
        foreach ($body['listings'] ?? [] as $l) {
            $p = $l['protocol_data']['parameters'] ?? null;
            $item = $p['offer'][0] ?? null;
            $price = $l['price']['current'] ?? null;
            if (!$item || !$price || strtolower($item['token']) !== CONTRACT) continue;
            $id = (string)$item['identifierOrCriteria'];
            if (!ctype_digit($id) || (int)$id < 1 || (int)$id > 16000) continue;
            $amount = (float)$price['value'] / pow(10, $price['decimals']);
            if (!isset($best[$id]) || $amount < $best[$id]['price'])
                $best[$id] = ['price' => $amount, 'currency' => $price['currency'] ?? 'ETH', 'ends' => (int)$p['endTime']];
        }
        $next = $body['next'] ?? '';
    } while ($next);
    $json = json_encode(['updated' => gmdate('c'), 'listings' => (object)$best]);
    file_put_contents($cache, $json, LOCK_EX);
    @unlink($failed);
    echo $json;
} catch (Exception $e) {
    if (!$backoff) @touch($failed);
    if (is_file($cache)) serve($cache);   // old data; the page marks it stale
    http_response_code(502);
    echo json_encode(['error' => $e->getMessage()]);
}
