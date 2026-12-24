<?php
// Builds and serves sales.json from OpenSea sale events for Opepen Edition only.
// CLI: php sales.php          incremental if the file is already complete, otherwise a full backfill
//      php sales.php --full   rebuild the whole history
// HTTP: serves the existing sales.json. It does not refresh or rebuild on a normal request.
//      sales.php?download=1  incremental update of an existing complete sales.json, then download it.
// A missing history must be created with the CLI and uploaded. A full HTTP backfill can time out.

const CONTRACT = '0x6339e5e072086621540d0362c4e3cea0d643e114';
const SLUG = 'opepen-edition';
const CHECKSUM = '0x6339e5E072086621540D0362C4e3Cea0d643E114';
const FILE = __DIR__ . '/sales.json';

$cli = PHP_SAPI === 'cli';
$full = $cli && in_array('--full', $argv ?? [], true);
$download = !$cli && isset($_GET['download']);

if (!$cli) {
    header('Cache-Control: no-store');
}

function fail($message, $cli) {
    if ($cli) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message, 'sales' => (object)[]]);
    exit;
}

function serve_sales_file() {
    header('Content-Type: application/json');
    readfile(FILE);
    exit;
}

function download_sales_json($json) {
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="sales.json"');
    echo $json;
    exit;
}

function get($url, $key) {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["X-API-KEY: $key", 'Accept: application/json'],
        ]);
        $body = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $retry = (int)curl_getinfo($c, CURLINFO_RETRY_AFTER);
        if ($body !== false && $code === 200) {
            $json = json_decode($body, true);
            if (!is_array($json)) throw new Exception('OpenSea returned invalid JSON');
            return $json;
        }
        if ($code === 429) {
            sleep(max(1, min(30, $retry ?: 2)));
            continue;
        }
        throw new Exception("OpenSea returned $code");
    }
    throw new Exception('OpenSea returned 429');
}

function sale_from_event($e) {
    if (($e['event_type'] ?? '') !== 'sale') return null;
    $nft = $e['nft'] ?? null;
    $pay = $e['payment'] ?? null;
    if (!$nft || !$pay || !isset($nft['identifier'], $pay['quantity'], $pay['decimals'])) return null;
    if (strtolower($nft['contract'] ?? '') !== CONTRACT) return null;
    $id = (string)$nft['identifier'];
    if (!ctype_digit($id) || (int)$id < 1 || (int)$id > 16000) return null;
    $decimals = (int)$pay['decimals'];
    return [
        'id' => $id,
        'price' => (float)$pay['quantity'] / pow(10, $decimals),
        'currency' => $pay['symbol'] ?? 'ETH',
        'buyer' => strtolower($e['buyer'] ?? ''),
        'seller' => strtolower($e['seller'] ?? ''),
        'timestamp' => (int)($e['event_timestamp'] ?? 0),
        'tx' => strtolower($e['transaction'] ?? ''),
    ];
}

function sale_key($sale) {
    return $sale['tx'] . ':' . $sale['id'] . ':' . $sale['timestamp'];
}

function newest_timestamp($sales) {
    $newest = 0;
    foreach ($sales as $rows) {
        foreach ($rows as $sale) {
            if ($sale['timestamp'] > $newest) $newest = $sale['timestamp'];
        }
    }
    return $newest;
}

function load_existing() {
    if (!is_file(FILE)) return null;
    $json = json_decode(file_get_contents(FILE), true);
    return is_array($json) ? $json : null;
}

function write_sales($sales) {
    foreach ($sales as &$rows) {
        usort($rows, fn($a, $b) => $b['timestamp'] <=> $a['timestamp'] ?: strcmp($b['tx'], $a['tx']));
    }
    unset($rows);
    ksort($sales, SORT_NUMERIC);
    $count = 0;
    foreach ($sales as $rows) $count += count($rows);
    $payload = [
        'updated' => gmdate('c'),
        'contract' => CHECKSUM,
        'complete' => true,
        'count' => $count,
        'sales' => (object)$sales,
    ];
    $json = json_encode($payload);
    if ($json === false) throw new Exception('Could not encode sales');
    if (is_writable(dirname(FILE)) || is_writable(FILE)) {
        $tmp = FILE . '.tmp';
        if (file_put_contents($tmp, $json, LOCK_EX) === false) throw new Exception('Could not write sales.json');
        rename($tmp, FILE);
    }
    return $json;
}

if (!$cli && !$download) {
    if (is_file(FILE)) serve_sales_file();
    fail('sales.json is missing', $cli);
}

$existing = load_existing();
if ($download) {
    set_time_limit(0);
    if (!$existing || empty($existing['complete']) || empty($existing['sales'])) {
        fail('Upload sales.json before downloading an update', $cli);
    }
}

try {
    $key = require __DIR__ . '/config.php';
    if (!is_string($key) || $key === '') throw new Exception('OpenSea key is not configured');

    $rebuild = $full || !$existing || empty($existing['complete']) || empty($existing['sales']);
    if ($download && $rebuild) throw new Exception('Upload sales.json before downloading an update');

    $sales = [];
    $seen = [];
    if (!$rebuild) {
        foreach ($existing['sales'] as $id => $rows) {
            foreach ($rows as $row) {
                $sale = [
                    'id' => (string)$id,
                    'price' => (float)$row['price'],
                    'currency' => $row['currency'] ?? 'ETH',
                    'buyer' => strtolower($row['buyer'] ?? ''),
                    'seller' => strtolower($row['seller'] ?? ''),
                    'timestamp' => (int)$row['timestamp'],
                    'tx' => strtolower($row['tx'] ?? ''),
                ];
                $sales[$sale['id']][] = $sale;
                $seen[sale_key($sale)] = true;
            }
        }
    }

    $after = $rebuild ? 0 : max(0, newest_timestamp($sales) - 1);
    $next = '';
    $pages = 0;
    do {
        $url = 'https://api.opensea.io/api/v2/events/collection/' . SLUG . '?event_type=sale&limit=200'
             . ($after ? '&after=' . $after : '')
             . ($next ? '&next=' . urlencode($next) : '');
        $body = get($url, $key);
        foreach ($body['asset_events'] ?? [] as $event) {
            $sale = sale_from_event($event);
            if (!$sale) continue;
            $keyName = sale_key($sale);
            if (isset($seen[$keyName])) continue;
            $seen[$keyName] = true;
            $id = $sale['id'];
            unset($sale['id']);
            $sale['id'] = $id;
            $sales[$id][] = $sale;
        }
        $next = $body['next'] ?? '';
        $pages++;
        if ($pages > 2000) throw new Exception('OpenSea pagination did not finish');
    } while ($next);

    $json = write_sales($sales);
    if ($cli) {
        $decoded = json_decode($json, true);
        fwrite(STDOUT, 'Wrote sales.json: ' . $decoded['count'] . ' sales, ' . count($decoded['sales']) . " tokens\n");
    } else {
        download_sales_json($json);
    }
} catch (Exception $e) {
    fail($e->getMessage(), $cli);
}
