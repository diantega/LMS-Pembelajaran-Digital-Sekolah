<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

$action = $_GET['action'] ?? 'health';
$cfg = smart_lms_config();

try {
    if (!smart_lms_supabase_configured($cfg)) {
        http_response_code(503);
        echo json_encode([
            'ok' => false,
            'app' => 'Smart LMS',
            'db_connected' => false,
            'ai_configured' => false,
            'message' => 'File api/config.php belum dikonfigurasi. Salin api/config.example.php menjadi api/config.php dan isi supabase_url serta supabase_service_key.'
        ]);
        exit;
    }

    $aiConfigured = !empty(trim((string)($cfg['gemini_api_key'] ?? '')));

    if ($action === 'health') {
        $res = smart_lms_supabase_request('GET', 'lms_app_state?select=id&limit=1');
        if (!$res['ok']) {
            http_response_code($res['status'] >= 400 ? 502 : 500);
            echo json_encode([
                'ok' => false,
                'app' => 'Smart LMS',
                'mode' => 'PRODUCTION_SUPABASE',
                'db_connected' => false,
                'ai_configured' => $aiConfigured,
                'message' => 'Gagal terhubung ke Supabase: ' . ($res['error'] ?? 'Periksa URL, service_role key, dan pastikan skema smart_lms_supabase.sql sudah dijalankan.')
            ]);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'app' => 'Smart LMS',
            'mode' => 'PRODUCTION_SUPABASE',
            'db_connected' => true,
            'ai_configured' => $aiConfigured,
            'timezone' => date_default_timezone_get(),
            'server_time' => date('c')
        ]);
        exit;
    }

    if ($action === 'load_state' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $res = smart_lms_supabase_request('GET', 'lms_app_state?id=eq.1&select=payload_json,updated_at&limit=1');
        if (!$res['ok']) {
            http_response_code(502);
            echo json_encode([
                'ok' => false,
                'message' => 'Gagal memuat data dari Supabase: ' . ($res['error'] ?? 'Unknown error')
            ]);
            exit;
        }

        $row = (is_array($res['data']) && count($res['data']) > 0) ? $res['data'][0] : null;
        $state = null;
        if ($row && array_key_exists('payload_json', $row)) {
            $state = is_string($row['payload_json'])
                ? json_decode($row['payload_json'], true)
                : $row['payload_json'];
        }

        echo json_encode([
            'ok' => true,
            'state' => $state,
            'updated_at' => $row['updated_at'] ?? null
        ]);
        exit;
    }

    if ($action === 'save_state' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input');
        $body = json_decode($raw ?: '{}', true);
        if (!isset($body['state']) || !is_array($body['state'])) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'message' => 'Payload state tidak valid.']);
            exit;
        }

        $state = $body['state'];
        $nowIso = date('c');

        // 1. Upsert snapshot utama aplikasi ke tabel lms_app_state
        $resState = smart_lms_supabase_request(
            'POST',
            'lms_app_state?on_conflict=id',
            [[
                'id' => 1,
                'payload_json' => $state,
                'updated_at' => $nowIso,
            ]],
            ['Prefer: resolution=merge-duplicates,return=minimal']
        );

        if (!$resState['ok']) {
            http_response_code(502);
            echo json_encode([
                'ok' => false,
                'message' => 'Gagal menyimpan state ke Supabase: ' . ($resState['error'] ?? 'Unknown error')
            ]);
            exit;
        }

        // 2. Sinkronkan profil sekolah ke tabel relasional school_profile
        if (!empty($state['school_profile']) && is_array($state['school_profile'])) {
            $sp = $state['school_profile'];
            smart_lms_supabase_request(
                'POST',
                'school_profile?on_conflict=id',
                [[
                    'id' => (string)($sp['id'] ?? 'sp-1'),
                    'name' => (string)($sp['name'] ?? 'Smart LMS'),
                    'npsn' => (string)($sp['npsn'] ?? ''),
                    'address' => (string)($sp['address'] ?? ''),
                    'email' => (string)($sp['email'] ?? ''),
                    'phone' => (string)($sp['phone'] ?? ''),
                    'principal_name' => (string)($sp['principal_name'] ?? ''),
                    'website' => (string)($sp['website'] ?? ''),
                    'timezone' => (string)($sp['timezone'] ?? 'Asia/Jakarta'),
                    'updated_at' => $nowIso,
                ]],
                ['Prefer: resolution=merge-duplicates,return=minimal']
            );
        }

        // 3. Sinkronkan daftar pengguna ke tabel relasional users
        if (!empty($state['users']) && is_array($state['users'])) {
            $userRows = [];
            foreach ($state['users'] as $u) {
                if (empty($u['id']) || empty($u['username'])) {
                    continue;
                }
                $pwRaw = (string)($u['password_demo'] ?? 'admin123');
                $userRows[] = [
                    'id' => (string)$u['id'],
                    'username' => (string)$u['username'],
                    'password_hash' => password_hash($pwRaw, PASSWORD_BCRYPT),
                    'full_name' => (string)($u['full_name'] ?? 'Pengguna'),
                    'email' => (string)($u['email'] ?? ''),
                    'nip_nis' => (string)($u['nip_nis'] ?? ''),
                    'is_active' => !empty($u['is_active']),
                    'updated_at' => $nowIso,
                ];
            }
            if (!empty($userRows)) {
                smart_lms_supabase_request(
                    'POST',
                    'users?on_conflict=id',
                    $userRows,
                    ['Prefer: resolution=merge-duplicates,return=minimal']
                );
            }
        }

        echo json_encode(['ok' => true, 'saved_at' => $nowIso]);
        exit;
    }

    if ($action === 'ai_generate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$aiConfigured) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'gemini_api_key belum diisi pada public_html/api/config.php.']);
            exit;
        }
        if (!function_exists('curl_init')) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'message' => 'Ekstensi PHP cURL belum aktif di server hosting Anda.']);
            exit;
        }

        $body    = json_decode(file_get_contents('php://input') ?: '{}', true);
        $mode    = trim((string)($body['mode'] ?? 'ide_pembelajaran'));
        $level   = trim((string)($body['level'] ?? 'SMP'));
        $subject = trim((string)($body['subject'] ?? 'Umum'));
        $topic   = trim((string)($body['topic'] ?? ''));

        if ($topic === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'message' => 'Topik atau instruksi tidak boleh kosong.']);
            exit;
        }

        $modeLabels = [
            'ide_pembelajaran'    => 'Ide & Skenario Pembelajaran Mendalam',
            'tujuan_pembelajaran' => 'Rumusan Tujuan Pembelajaran (TP) terukur',
            'bank_soal'           => 'Draf Soal HOTS lengkap dengan kunci jawaban dan pembahasan',
            'rubrik'              => 'Rubrik Penilaian terstruktur (Skala 1-4)',
            'materi'              => 'Ringkasan Materi Ajar yang sistematis',
            'aktivitas'           => 'Rekomendasi Aktivitas Kelas & Asesmen Formatif',
        ];
        $taskLabel = $modeLabels[$mode] ?? 'Bantuan Perancangan Pembelajaran';

        $prompt = "Anda adalah AI Learning Assistant pada Smart LMS untuk guru di Indonesia. "
                . "Gunakan Bahasa Indonesia yang jelas, profesional, dan langsung siap pakai di kelas.\n\n"
                . "Tugas: {$taskLabel}\n"
                . "Jenjang/Kelas: {$level}\n"
                . "Mata Pelajaran: {$subject}\n"
                . "Topik/Instruksi Guru: {$topic}";

        $apiKey = trim((string)$cfg['gemini_api_key']);
        $model = trim((string)($cfg['gemini_model'] ?? 'gemini-3.5-flash-lite'));
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($model) . ':generateContent?key=' . urlencode($apiKey);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode([
                'contents' => [[ 'parts' => [[ 'text' => $prompt ]] ]]
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr || $httpCode >= 400) {
            http_response_code(502);
            $errJson = json_decode((string)$resp, true);
            $errMsg = $errJson['error']['message'] ?? ($curlErr ?: 'HTTP ' . $httpCode);
            echo json_encode(['ok' => false, 'message' => 'Gemini API error: ' . $errMsg]);
            exit;
        }

        $decoded = json_decode((string)$resp, true);
        $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
        echo json_encode(['ok' => true, 'text' => $text]);
        exit;
    }

    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'Endpoint tidak ditemukan.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'db_connected' => false,
        'message' => 'Kesalahan server proxy Supabase: periksa api/config.php dan pastikan skema smart_lms_supabase.sql sudah dijalankan.'
    ]);
}
