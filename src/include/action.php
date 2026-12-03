<?php
/*
 * BitLocker USB for Unraid - AJAX endpoint used by the Main page section.
 * The Unraid web UI adds the CSRF token to every jQuery POST automatically.
 */
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Nur POST erlaubt.']);
    exit;
}

$action = (string)($_POST['action'] ?? '');
$dev = (string)($_POST['dev'] ?? '');
$force = blu_bool($_POST['force'] ?? '');

try {
    switch ($action) {
        case 'list':
            $res = ['ok' => true, 'devices' => blu_list(), 'meta' => blu_meta()];
            break;
        case 'open':
            $secret = (string)($_POST['secret'] ?? '');
            $readonly = blu_bool($_POST['readonly'] ?? '');
            $res = blu_with_lock(fn() => blu_open($dev, $secret, $readonly));
            break;
        case 'mount':
            $readonly = blu_bool($_POST['readonly'] ?? '');
            $mp = blu_with_lock(fn() => blu_mount($dev, $readonly));
            $res = ['ok' => true, 'message' => "Eingehängt unter $mp"];
            break;
        case 'lock':
            $res = blu_with_lock(fn() => blu_lock($dev, $force));
            break;
        case 'eject':
            $res = blu_with_lock(fn() => blu_eject($dev, $force));
            break;
        default:
            $res = ['ok' => false, 'error' => 'Unbekannte Aktion.'];
    }
} catch (Throwable $e) {
    $msg = $e->getMessage();
    $busy = strpos($msg, 'BUSY:') === 0;
    $res = ['ok' => false, 'busy' => $busy, 'error' => $busy ? substr($msg, 5) : $msg];
}

echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
