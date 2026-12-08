<?php
declare(strict_types=1);
/**
 * 관리자 결제 취소 API — POST /api/staff/payment-cancel.php {"paymentId":"…","reason":"…"} (관리자만, 전액 취소)
 * 포트원 취소 후 다시 조회해 주문·결제 상태를 반영(app/payment.php payment_admin_cancel). 가상계좌 입금 후 환불은 포트원 콘솔에서.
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
if (!$user || ($user['role'] ?? '') !== 'admin') {
    echo json_encode(['ok' => false, 'error' => '관리자만 결제를 취소할 수 있습니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
echo json_encode(payment_admin_cancel((string) ($body['paymentId'] ?? ''), (string) ($body['reason'] ?? ''), $user), JSON_UNESCAPED_UNICODE);
