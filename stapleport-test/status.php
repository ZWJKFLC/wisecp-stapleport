<?php
declare(strict_types=1);

header('Cache-Control: private, no-store');
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
$cap = $_SERVER['HTTP_X_STAPLEPORT_STATUS'] ?? '';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !preg_match('/^[a-f0-9]{64}$/D', $cap)) {
    http_response_code(404);
    exit;
}
try {
    require_once dirname(__DIR__) . '/coremio/modules/Payment/Stapleport/Ledger.php';
    echo json_encode((new Stapleport\Wise\Ledger())->status($cap), JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);
    echo '{}';
}
