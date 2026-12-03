<?php
/**
 * Kintun - PHP Backend Handler
 * Mendukung Apache / cPanel / Shared Hosting (PHP 7.4 - 8.x)
 */

@ini_set('display_errors', '0');
ob_start();

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

function sendJson($data, $statusCode = 200) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function resolveUploadDir() {
    $primaryDir = __DIR__ . '/uploads';
    if (!is_dir($primaryDir)) {
        @mkdir($primaryDir, 0755, true);
    }
    if (is_dir($primaryDir) && is_writable($primaryDir)) {
        return $primaryDir;
    }

    $fallbackDir = rtrim(sys_get_temp_dir(), '/\\') . '/kintun-uploads';
    if (!is_dir($fallbackDir)) {
        @mkdir($fallbackDir, 0755, true);
    }
    if (is_dir($fallbackDir) && is_writable($fallbackDir)) {
        return $fallbackDir;
    }

    return $primaryDir;
}

$uploadDir = resolveUploadDir();

// Bersihkan transfer kedaluwarsa secara berkala (Strict 10 Menit)
function cleanupExpiredTransfers($uploadDir) {
    if (!is_dir($uploadDir)) return;
    $now = (int) round(microtime(true) * 1000);
    $nowSec = time();
    $items = @scandir($uploadDir);
    if (!is_array($items)) return;

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $uploadDir . '/' . $item;

        // Bersihkan file link_*.txt yang berumur lebih dari 10 menit (600 detik)
        if (is_file($path) && strpos($item, 'link_') === 0) {
            $mtime = @filemtime($path);
            if ($mtime !== false && ($nowSec - $mtime) >= 600) {
                @unlink($path);
            }
            continue;
        }

        if (is_dir($path)) {
            $metaFile = $path . '/meta.json';
            $shouldDelete = false;

            if (is_file($metaFile)) {
                $rawMeta = @file_get_contents($metaFile);
                $meta = $rawMeta !== false ? json_decode($rawMeta, true) : null;
                if (is_array($meta) && isset($meta['expiresAt']) && $meta['expiresAt'] <= $now) {
                    $shouldDelete = true;
                }
            }

            // Fail-safe: jika folder berumur >= 10 menit (600 detik)
            $dirMtime = @filemtime($path);
            if (!$shouldDelete && $dirMtime !== false && ($nowSec - $dirMtime) >= 600) {
                $shouldDelete = true;
            }

            if ($shouldDelete) {
                deleteDir($path);
            }
        }
    }
}

function deleteDir($dir) {
    if (!is_dir($dir)) return;
    $entries = @scandir($dir);
    if (is_array($entries)) {
        $files = array_diff($entries, ['.', '..']);
        foreach ($files as $file) {
            (is_dir("$dir/$file")) ? deleteDir("$dir/$file") : @unlink("$dir/$file");
        }
    }
    @rmdir($dir);
}

function uploadErrorMessage($code) {
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
            return 'Ukuran berkas melebihi batas upload_max_filesize server (' . ini_get('upload_max_filesize') . ').';
        case UPLOAD_ERR_FORM_SIZE:
            return 'Ukuran berkas melebihi batas maksimum formulir.';
        case UPLOAD_ERR_PARTIAL:
            return 'Unggahan berkas terputus sebelum selesai. Silakan coba lagi.';
        case UPLOAD_ERR_NO_FILE:
            return 'Tidak ada berkas yang dikirim.';
        case UPLOAD_ERR_NO_TMP_DIR:
            return 'Folder sementara (tmp) server tidak tersedia.';
        case UPLOAD_ERR_CANT_WRITE:
            return 'Server gagal menyimpan berkas ke disk.';
        case UPLOAD_ERR_EXTENSION:
            return 'Unggahan dihentikan oleh ekstensi PHP di server.';
        default:
            return 'Gagal mengunggah berkas (kode error PHP: ' . $code . ').';
    }
}

// Jalankan pembersihan berkas kedaluwarsa pada setiap request
cleanupExpiredTransfers($uploadDir);

// Ekstraksi route dari request URL
$route = isset($_GET['route']) ? trim($_GET['route'], '/') : '';
if (empty($route) && !empty($_SERVER['PATH_INFO'])) {
    $route = trim($_SERVER['PATH_INFO'], '/');
}
if (empty($route) && !empty($_SERVER['REQUEST_URI'])) {
    $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_string($uri) && preg_match('#/api(?:\.php)?/(.*)$#', $uri, $m)) {
        $route = trim($m[1], '/');
    }
}

$parts = $route !== '' ? explode('/', $route) : [];
$endpoint = $parts[0] ?? '';

// Endpoint Cron pembersihan berkas (GET api/cron)
if ($endpoint === 'cron') {
    cleanupExpiredTransfers($uploadDir);
    sendJson([
        'status' => 'success',
        'message' => 'Berkas kedaluwarsa (> 10 menit) telah dibersihkan',
        'time' => date('Y-m-d H:i:s')
    ]);
}

// 1. ENDPOINT: Upload File (POST api/upload)
if ($endpoint === 'upload' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Deteksi jika ukuran POST melebihi post_max_size (PHP mengosongkan $_FILES & $_POST)
    if (empty($_FILES) && empty($_POST) && !empty($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > 0) {
        sendJson([
            'error' => 'Ukuran total berkas melebihi batas post_max_size server (' . ini_get('post_max_size') . ').'
        ], 413);
    }

    $uploadedFiles = $_FILES['files'] ?? (!empty($_FILES) ? reset($_FILES) : null);
    if (empty($uploadedFiles) || empty($uploadedFiles['name'])) {
        sendJson(['error' => 'Tidak ada berkas yang diunggah'], 400);
    }

    if (!is_dir($uploadDir) || !is_writable($uploadDir)) {
        sendJson([
            'error' => 'Folder penyimpanan uploads/ di server tidak dapat ditulis. Periksa izin direktori di hosting.'
        ], 500);
    }

    $mode = (isset($_POST['mode']) && $_POST['mode'] === 'link') ? 'link' : 'direct';
    $now = (int) round(microtime(true) * 1000);

    // STRICT 10 MENIT (600.000 ms): Berkas otomatis terhapus setelah 10 menit demi privasi & kapasitas hosting
    $ttl = 10 * 60 * 1000;
    $expiresAt = $now + $ttl;

    // Buat 6-digit key unik
    do {
        $key = (string) rand(100000, 999999);
        $keyDir = $uploadDir . '/' . $key;
    } while (is_dir($keyDir));

    if (!@mkdir($keyDir, 0755, true) && !is_dir($keyDir)) {
        sendJson(['error' => 'Gagal membuat folder transfer di server.'], 500);
    }

    $linkId = substr(md5(uniqid((string) rand(), true)), 0, 8);

    $fileList = [];
    $totalSize = 0;

    $names = is_array($uploadedFiles['name']) ? $uploadedFiles['name'] : [$uploadedFiles['name']];
    $tmpNames = is_array($uploadedFiles['tmp_name']) ? $uploadedFiles['tmp_name'] : [$uploadedFiles['tmp_name']];
    $sizes = is_array($uploadedFiles['size']) ? $uploadedFiles['size'] : [$uploadedFiles['size']];
    $types = is_array($uploadedFiles['type']) ? $uploadedFiles['type'] : [$uploadedFiles['type']];
    $errors = is_array($uploadedFiles['error']) ? $uploadedFiles['error'] : [$uploadedFiles['error']];

    $firstErrorCode = null;
    for ($i = 0; $i < count($names); $i++) {
        $errCode = (int) ($errors[$i] ?? UPLOAD_ERR_OK);
        if ($errCode === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($errCode !== UPLOAD_ERR_OK) {
            $firstErrorCode = $errCode;
            continue;
        }

        $origName = (string) $names[$i];
        $tmpPath = (string) ($tmpNames[$i] ?? '');
        $safeName = time() . '_' . $i . '_' . preg_replace('/[^a-zA-Z0-9_\.-]/', '_', $origName);
        $destPath = $keyDir . '/' . $safeName;

        if ($tmpPath !== '' && move_uploaded_file($tmpPath, $destPath)) {
            $sz = (int) ($sizes[$i] ?? @filesize($destPath));
            $totalSize += $sz;
            $fileList[] = [
                'index' => count($fileList),
                'name' => $origName,
                'filename' => $safeName,
                'size' => $sz,
                'type' => (string) ($types[$i] ?? 'application/octet-stream')
            ];
        }
    }

    if (count($fileList) === 0) {
        deleteDir($keyDir);
        if ($firstErrorCode !== null) {
            $status = ($firstErrorCode === UPLOAD_ERR_INI_SIZE || $firstErrorCode === UPLOAD_ERR_FORM_SIZE) ? 413 : 400;
            sendJson(['error' => uploadErrorMessage($firstErrorCode)], $status);
        }
        sendJson(['error' => 'Gagal menyimpan berkas yang diunggah ke server.'], 500);
    }

    $meta = [
        'key' => $key,
        'linkId' => $linkId,
        'mode' => $mode,
        'createdAt' => $now,
        'expiresAt' => $expiresAt,
        'ttl' => $ttl,
        'totalSize' => $totalSize,
        'filesCount' => count($fileList),
        'downloadCount' => 0,
        'files' => $fileList
    ];

    $metaWritten = @file_put_contents(
        $keyDir . '/meta.json',
        json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
    );
    if ($metaWritten === false) {
        deleteDir($keyDir);
        sendJson(['error' => 'Gagal menulis metadata transfer di server.'], 500);
    }
    @file_put_contents($uploadDir . '/link_' . $linkId . '.txt', $key);

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);
    $protocol = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $baseAppUrl = rtrim($protocol . '://' . $host . ($scriptDir === '/' ? '' : $scriptDir), '/');
    $shareUrl = $baseAppUrl . '/?key=' . $key;

    sendJson([
        'success' => true,
        'key' => $key,
        'linkId' => $linkId,
        'mode' => $mode,
        'expiresAt' => $expiresAt,
        'ttlSeconds' => (int) round($ttl / 1000),
        'totalSize' => $totalSize,
        'filesCount' => count($fileList),
        'files' => array_map(function($f) {
            return [
                'index' => $f['index'],
                'name' => $f['name'],
                'size' => $f['size'],
                'type' => $f['type']
            ];
        }, $fileList),
        'shareUrl' => $shareUrl
    ]);
}

// 2. ENDPOINT: Transfer Info (GET api/transfer/<key>)
if ($endpoint === 'transfer' && isset($parts[1])) {
    $identifier = preg_replace('/[^a-zA-Z0-9_-]/', '', $parts[1]);
    $key = $identifier;
    $linkAliasFile = $uploadDir . '/link_' . $identifier . '.txt';
    if ($identifier !== '' && is_file($linkAliasFile)) {
        $key = trim((string) @file_get_contents($linkAliasFile));
    }

    $keyDir = $uploadDir . '/' . $key;
    $metaFile = $keyDir . '/meta.json';

    if ($key === '' || !is_dir($keyDir) || !is_file($metaFile)) {
        sendJson(['error' => 'Kunci atau tautan transfer tidak ditemukan atau telah kedaluwarsa'], 404);
    }

    $meta = json_decode((string) @file_get_contents($metaFile), true);
    if (!is_array($meta) || !isset($meta['expiresAt'])) {
        sendJson(['error' => 'Metadata transfer rusak atau tidak ditemukan'], 404);
    }

    $now = (int) round(microtime(true) * 1000);
    if ($meta['expiresAt'] <= $now) {
        deleteDir($keyDir);
        sendJson(['error' => 'Transfer telah kedaluwarsa'], 410);
    }

    $remainingSeconds = max(0, (int) round(($meta['expiresAt'] - $now) / 1000));

    sendJson([
        'key' => $meta['key'],
        'linkId' => $meta['linkId'],
        'mode' => $meta['mode'],
        'createdAt' => $meta['createdAt'],
        'expiresAt' => $meta['expiresAt'],
        'remainingSeconds' => $remainingSeconds,
        'totalSize' => $meta['totalSize'],
        'filesCount' => $meta['filesCount'],
        'downloadCount' => $meta['downloadCount'],
        'files' => array_map(function($f) {
            return [
                'index' => $f['index'],
                'name' => $f['name'],
                'size' => $f['size'],
                'type' => $f['type']
            ];
        }, $meta['files'])
    ]);
}

// 3. ENDPOINT: Download Satuan (GET api/download/<key>/<index>)
if ($endpoint === 'download' && isset($parts[1]) && isset($parts[2])) {
    $key = preg_replace('/[^a-zA-Z0-9_-]/', '', $parts[1]);
    $fileIndex = (int) $parts[2];

    $keyDir = $uploadDir . '/' . $key;
    $metaFile = $keyDir . '/meta.json';

    if ($key === '' || !is_dir($keyDir) || !is_file($metaFile)) {
        http_response_code(404);
        die('Transfer tidak ditemukan atau telah kedaluwarsa');
    }

    $meta = json_decode((string) @file_get_contents($metaFile), true);
    if (!is_array($meta) || empty($meta['files'])) {
        http_response_code(404);
        die('Metadata transfer tidak valid');
    }

    $targetFile = null;
    foreach ($meta['files'] as $f) {
        if ((int) $f['index'] === $fileIndex) {
            $targetFile = $f;
            break;
        }
    }

    if (!$targetFile) {
        http_response_code(404);
        die('Berkas tidak ditemukan');
    }

    $filePath = $keyDir . '/' . $targetFile['filename'];
    if (!is_file($filePath)) {
        http_response_code(404);
        die('Berkas fisik tidak ditemukan di server');
    }

    $meta['downloadCount'] = ($meta['downloadCount'] ?? 0) + 1;
    @file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $downloadName = str_replace(['"', "\r", "\n"], '', basename($targetFile['name']));
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($filePath));
    readfile($filePath);
    exit;
}

// 4. ENDPOINT: Download Semua Format ZIP (GET api/download-all/<key>)
if ($endpoint === 'download-all' && isset($parts[1])) {
    $key = preg_replace('/[^a-zA-Z0-9_-]/', '', $parts[1]);
    $keyDir = $uploadDir . '/' . $key;
    $metaFile = $keyDir . '/meta.json';

    if ($key === '' || !is_dir($keyDir) || !is_file($metaFile)) {
        http_response_code(404);
        die('Transfer tidak ditemukan atau telah kedaluwarsa');
    }

    $meta = json_decode((string) @file_get_contents($metaFile), true);
    if (!is_array($meta) || empty($meta['files'])) {
        http_response_code(404);
        die('Metadata transfer tidak valid');
    }

    $meta['downloadCount'] = ($meta['downloadCount'] ?? 0) + 1;
    @file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

    $zipName = 'Kintun_' . $key . '.zip';
    $zipTempPath = $keyDir . '/' . $zipName;

    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($zipTempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach ($meta['files'] as $f) {
                $filePath = $keyDir . '/' . $f['filename'];
                if (is_file($filePath)) {
                    $zip->addFile($filePath, $f['name']);
                }
            }
            $zip->close();

            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $zipName . '"');
            header('Content-Length: ' . filesize($zipTempPath));
            readfile($zipTempPath);
            @unlink($zipTempPath);
            exit;
        }
    }

    http_response_code(500);
    die('Modul ZipArchive belum aktif di server PHP');
}

// Status / Health endpoint (GET api atau GET api/status)
sendJson([
    'status' => 'online',
    'app' => 'Kintun API (PHP Backend)',
    'backend' => 'php',
    'uploadMaxFilesize' => ini_get('upload_max_filesize'),
    'postMaxSize' => ini_get('post_max_size'),
    'time' => date('Y-m-d H:i:s')
]);
