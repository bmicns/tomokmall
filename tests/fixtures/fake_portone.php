<?php
// tests/payment_flow.test.php 가 php -S 로 띄움. 결제 번호별 상태를 FAKEPG_STATE 파일에 둔다(테스트가 상태를 바꿔 결제·입금·실패를 흉내).
// 가짜 포트원 V2 API (로컬 테스트 전용). 상태 파일: 환경변수 FAKEPG_STATE
$stateFile = getenv('FAKEPG_STATE');
$state = is_file($stateFile) ? (json_decode(file_get_contents($stateFile), true) ?: []) : [];
header('Content-Type: application/json');
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'PortOne test-secret') { http_response_code(401); echo '{"type":"UNAUTHORIZED"}'; return true; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$state['_calls'][] = $_SERVER['REQUEST_METHOD'] . ' ' . $path;
if (preg_match('~^/payments/([^/]+)/pre-register$~', $path, $m) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $b = json_decode(file_get_contents('php://input'), true);
    $id = rawurldecode($m[1]);
    $state[$id] = ['id' => $id, 'status' => 'READY', 'storeId' => $b['storeId'], 'currency' => 'KRW', 'amount' => ['total' => $b['totalAmount'], 'cancelled' => 0], 'channel' => ['type' => 'TEST']];
    echo '{}';
} elseif (preg_match('~^/payments/([^/]+)/cancel$~', $path, $m)) {
    $id = rawurldecode($m[1]);
    $cb = json_decode(file_get_contents('php://input'), true) ?: [];
    // 실제 포트원처럼 하위 상점 결제는 storeId 가 맞아야 찾음(12-03 운영에서 확인)
    if (!isset($state[$id]) || ($cb['storeId'] ?? '') !== ($state[$id]['storeId'] ?? '')) { http_response_code(404); echo '{"type":"PAYMENT_NOT_FOUND"}'; }
    else { $state[$id]['status'] = 'CANCELLED'; $state[$id]['amount']['cancelled'] = $state[$id]['amount']['total']; echo '{"cancellation":{}}'; }
} elseif (preg_match('~^/payments/([^/]+)$~', $path, $m)) {
    $id = rawurldecode($m[1]);
    parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
    if (!isset($state[$id]) || ($q['storeId'] ?? '') !== ($state[$id]['storeId'] ?? '')) { http_response_code(404); echo '{"type":"PAYMENT_NOT_FOUND"}'; }
    else { echo json_encode($state[$id]); }
} else { http_response_code(404); echo '{}'; }
file_put_contents($stateFile, json_encode($state));
return true;
