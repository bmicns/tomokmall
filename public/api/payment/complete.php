<?php
declare(strict_types=1);
/**
 * 결제창 결과 확인 API — POST /api/payment/complete.php {"paymentId":"…"}
 * 브라우저가 알려 준 결과는 믿지 않고 포트원에 다시 물어 반영한다(payment_sync). 로그인 + 본인 주문만.
 */
require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require __DIR__ . '/../../../app/payment.php';

header('Content-Type: application/json; charset=utf-8');
set_exception_handler(function (\Throwable $e) {
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['ok' => false, 'error' => PAYMENT_ERR_GENERIC], JSON_UNESCAPED_UNICODE);
    exit;
});
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '허용되지 않는 메서드입니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$user = current_user();
if (!$user) {
    echo json_encode(['ok' => false, 'login_required' => true, 'error' => '로그인이 필요합니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$body = json_decode((string) file_get_contents('php://input'), true);
$pid  = is_array($body) ? (string) ($body['paymentId'] ?? '') : '';
echo json_encode(payment_sync($pid, 'client', (int) $user['id']), JSON_UNESCAPED_UNICODE);
