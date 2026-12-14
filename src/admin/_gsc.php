<?php
/**
 * Google Search Console connector (keywords people searched on Google).
 * Uses a Google Cloud *service account*; its JSON key is written by the deploy
 * to admin/_private/gsc.json from the GitHub secret GSC_SERVICE_ACCOUNT_JSON.
 * Results are cached in the analytics database for a few hours.
 */

const RS_GSC_CACHE_HOURS = 6;

function rs_gsc_file() { return __DIR__ . '/_private/gsc.json'; }

function rs_gsc_config() {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $f = rs_gsc_file();
    $cfg = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($cfg) || empty($cfg['client_email']) || empty($cfg['private_key'])) $cfg = false;
    return $cfg;
}

function rs_b64url($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

function rs_http($method, $url, $headers = [], $body = null) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body,
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new RuntimeException('Connection error: ' . $err);
    } else {
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 25, 'ignore_errors' => true]]);
        $res = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach (($http_response_header ?? []) as $h) if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $code = (int)$m[1];
        if ($res === false) throw new RuntimeException('Connection error');
    }
    $json = json_decode((string)$res, true);
    if ($code >= 400) {
        $msg = $json['error']['message'] ?? ($json['error_description'] ?? (is_string($json['error'] ?? null) ? $json['error'] : 'HTTP ' . $code));
        throw new RuntimeException($msg);
    }
    return $json;
}

function rs_gsc_token() {
    $cfg = rs_gsc_config();
    $cacheFile = __DIR__ . '/_private/gsc_token.json';
    $c = is_file($cacheFile) ? json_decode((string)@file_get_contents($cacheFile), true) : null;
    if (is_array($c) && ($c['exp'] ?? 0) > time() + 60) return $c['token'];

    $tokenUri = $cfg['token_uri'] ?? 'https://oauth2.googleapis.com/token';
    $now = time();
    $head = rs_b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claim = rs_b64url(json_encode([
        'iss' => $cfg['client_email'],
        'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
        'aud' => $tokenUri, 'iat' => $now, 'exp' => $now + 3600,
    ]));
    $key = openssl_pkey_get_private($cfg['private_key']);
    if (!$key) throw new RuntimeException('The service account private key is not valid.');
    $sig = '';
    if (!openssl_sign($head . '.' . $claim, $sig, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Could not sign the Google request.');
    $jwt = $head . '.' . $claim . '.' . rs_b64url($sig);
    $r = rs_http('POST', $tokenUri, ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]));
    if (empty($r['access_token'])) throw new RuntimeException('Google did not return an access token.');
    @file_put_contents($cacheFile, json_encode(['token' => $r['access_token'], 'exp' => $now + (int)($r['expires_in'] ?? 3600)]), LOCK_EX);
    return $r['access_token'];
}

function rs_gsc_api() {
    $cfg = rs_gsc_config();
    return rtrim($cfg['api_base'] ?? 'https://www.googleapis.com/webmasters/v3', '/');
}

/** Finds the Search Console property for this site (domain property preferred). */
function rs_gsc_site() {
    $cfg = rs_gsc_config();
    if (!empty($cfg['site_url'])) return $cfg['site_url'];
    $r = rs_http('GET', rs_gsc_api() . '/sites', ['Authorization: Bearer ' . rs_gsc_token()]);
    $sites = array_column($r['siteEntry'] ?? [], 'siteUrl');
    $best = null;
    foreach ($sites as $s) {
        if (stripos($s, 'recommendationsites.com') === false) continue;
        if (str_starts_with($s, 'sc-domain:')) return $s;
        $best = $best ?: $s;
    }
    if (!$best) throw new RuntimeException('NO_ACCESS');
    return $best;
}

function rs_gsc_query($site, $start, $end, $dims, $limit = 50, $extra = []) {
    $body = array_merge(['startDate' => $start, 'endDate' => $end, 'dimensions' => $dims, 'rowLimit' => $limit, 'dataState' => 'all'], $extra);
    $r = rs_http('POST', rs_gsc_api() . '/sites/' . rawurlencode($site) . '/searchAnalytics/query',
        ['Authorization: Bearer ' . rs_gsc_token(), 'Content-Type: application/json'], json_encode($body));
    return $r['rows'] ?? [];
}

function rs_gsc_report($a, $b) {
    if (!rs_gsc_config()) return ['status' => 'not_configured'];
    $db = rs_db();
    $db->exec('CREATE TABLE IF NOT EXISTS gsc_cache (k TEXT PRIMARY KEY, ts INTEGER, data TEXT)');
    $key = "v1|$a|$b";
    $st = $db->prepare('SELECT ts, data FROM gsc_cache WHERE k = ?'); $st->execute([$key]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $fresh = isset($_GET['refresh']) ? 0 : RS_GSC_CACHE_HOURS * 3600;
    if ($row && (time() - $row['ts']) < $fresh) {
        $d = json_decode($row['data'], true); $d['cachedAt'] = (int)$row['ts']; return $d;
    }
    try {
        $site = rs_gsc_site();
        $tot = rs_gsc_query($site, $a, $b, [], 1);
        $map = fn($rows, $n) => array_map(fn($r) => array_merge(
            array_combine($n, $r['keys'] ?? []) ?: [],
            ['clicks' => (int)$r['clicks'], 'impressions' => (int)$r['impressions'], 'ctr' => round($r['ctr'] * 100, 1), 'position' => round($r['position'], 1)]
        ), $rows);
        $d = [
            'status' => 'ok',
            'site' => $site,
            'totals' => $tot ? ['clicks' => (int)$tot[0]['clicks'], 'impressions' => (int)$tot[0]['impressions'], 'ctr' => round($tot[0]['ctr'] * 100, 1), 'position' => round($tot[0]['position'], 1)] : ['clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0],
            'queries' => $map(rs_gsc_query($site, $a, $b, ['query'], 100), ['query']),
            'queryPages' => $map(rs_gsc_query($site, $a, $b, ['query', 'page'], 60), ['query', 'page']),
            'pages' => $map(rs_gsc_query($site, $a, $b, ['page'], 25), ['page']),
            'countries' => $map(rs_gsc_query($site, $a, $b, ['country'], 15), ['country']),
            'devices' => $map(rs_gsc_query($site, $a, $b, ['device'], 5), ['device']),
            'daily' => $map(rs_gsc_query($site, $a, $b, ['date'], 500), ['date']),
        ];
        $db->prepare('INSERT OR REPLACE INTO gsc_cache (k, ts, data) VALUES (?,?,?)')->execute([$key, time(), json_encode($d)]);
        $d['cachedAt'] = time();
        return $d;
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if ($msg === 'NO_ACCESS' || stripos($msg, 'permission') !== false || stripos($msg, 'sufficient') !== false) {
            return ['status' => 'no_access', 'email' => rs_gsc_config()['client_email']];
        }
        if ($row) { $d = json_decode($row['data'], true); $d['cachedAt'] = (int)$row['ts']; $d['warning'] = $msg; return $d; }
        return ['status' => 'error', 'message' => $msg];
    }
}
