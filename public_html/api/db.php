<?php
declare(strict_types=1);

function smart_lms_config(): array {
    $cfgFile = __DIR__ . '/config.php';
    if (!file_exists($cfgFile)) {
        return [];
    }
    $cfg = require $cfgFile;
    if (!empty($cfg['timezone'])) {
        date_default_timezone_set($cfg['timezone']);
    }
    return is_array($cfg) ? $cfg : [];
}

function smart_lms_supabase_configured(array $cfg): bool {
    $url = trim((string)($cfg['supabase_url'] ?? ''));
    $key = trim((string)($cfg['supabase_service_key'] ?? ''));
    if ($url === '' || $key === '') {
        return false;
    }
    if (str_contains($url, 'YOUR_PROJECT_REF') || str_contains($key, 'GANTI_DENGAN_')) {
        return false;
    }
    return true;
}

/**
 * Mengirim permintaan HTTPS ke Supabase PostgREST API (/rest/v1/...).
 * Menggunakan cURL agar kompatibel di hampir semua hosting cPanel
 * tanpa memerlukan ekstensi pdo_pgsql atau koneksi port 5432/IPv6.
 *
 * @return array{ok:bool, status:int, data:mixed, error:?string}
 */
function smart_lms_supabase_request(
    string $method,
    string $path,
    ?array $body = null,
    array $extraHeaders = []
): array {
    $cfg = smart_lms_config();
    $baseUrl = rtrim(trim((string)($cfg['supabase_url'] ?? '')), '/');
    $serviceKey = trim((string)($cfg['supabase_service_key'] ?? ''));

    if (!smart_lms_supabase_configured($cfg)) {
        return [
            'ok' => false,
            'status' => 503,
            'data' => null,
            'error' => 'Konfigurasi Supabase di api/config.php belum lengkap.',
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'status' => 500,
            'data' => null,
            'error' => 'Ekstensi PHP cURL belum aktif di server hosting Anda.',
        ];
    }

    $url = $baseUrl . '/rest/v1/' . ltrim($path, '/');
    $headers = array_merge([
        'apikey: ' . $serviceKey,
        'Authorization: Bearer ' . $serviceKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ], $extraHeaders);

    $ch = curl_init($url);
    $options = [
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => $headers,
    ];

    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    }

    curl_setopt_array($ch, $options);
    $rawResp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '') {
        return [
            'ok' => false,
            'status' => 502,
            'data' => null,
            'error' => 'Gagal menghubungi Supabase: ' . $curlErr,
        ];
    }

    $decoded = null;
    if (is_string($rawResp) && trim($rawResp) !== '') {
        $decoded = json_decode($rawResp, true);
    }

    if ($status >= 400) {
        $msg = 'HTTP ' . $status;
        if (is_array($decoded)) {
            $msg = (string)($decoded['message'] ?? $decoded['error_description'] ?? $decoded['error'] ?? $msg);
        }
        return [
            'ok' => false,
            'status' => $status,
            'data' => $decoded,
            'error' => $msg,
        ];
    }

    return [
        'ok' => true,
        'status' => $status,
        'data' => $decoded,
        'error' => null,
    ];
}
