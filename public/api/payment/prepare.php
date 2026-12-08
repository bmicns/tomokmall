<?php
declare(strict_types=1);
/**
 * 결제 준비 API — POST /api/payment/prepare.php {"estimate_id":N, "method":"CARD|TRANSFER|VIRTUAL_ACCOUNT"}
 * 로그인 + 본인 견적(SENT)만. 금액은 서버가 견적서로 계산하고 포트원에 사전 등록한 뒤, 결제창(브라우저 SDK)에 넘길 값을 돌려준다.
 * 오류도 HTTP 200 + {"ok":false,"error":…}(닷홈 Apache 가 4xx 본문을 바꿈 — api/estimate.php 와 같은 방식).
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
$body = is_array($body) ? $body : [];
$res  = payment_prepare((int) ($body['estimate_id'] ?? 0), $user, (string) ($body['method'] ?? ''));
echo json_encode($res, JSON_UNESCAPED_UNICODE);
