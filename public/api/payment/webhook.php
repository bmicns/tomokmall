<?php
declare(strict_types=1);
/**
 * 포트원 V2 웹훅 — POST /api/payment/webhook.php (포트원 콘솔에 이 주소를 등록, 버전 2024-04-25)
 * 서명(webhook-id·webhook-timestamp·webhook-signature, 시크릿 PORTONE_WEBHOOK_SECRET)을 확인하고, 본문의 결제 번호로
 * 포트원에 다시 물어 반영한다(payment_sync — 여러 번 와도 결과는 한 번). 가상계좌 입금·취소가 여기로 온다.
 * 응답: 처리 완료·모르는 결제 = 200, 서명 틀림 = 401, 일시 오류 = 500(포트원이 다시 보냄).
 */
require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/payment.php';

header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo '{"ok":false}';
    exit;
}
$body = (string) file_get_contents('php://input');
$ok = payment_webhook_verify(
    payment_config()['webhook_secret'],
    (string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''),
    (string) ($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? ''),
    (string) ($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''),
    $body
);
if (!$ok) {
    payment_log('webhook_bad_signature', []);
    http_response_code(401);
    echo '{"ok":false}';
    exit;
}
$event = json_decode($body, true);
$type  = is_array($event) ? (string) ($event['type'] ?? '') : '';
$pid   = is_array($event) ? (string) ($event['data']['paymentId'] ?? '') : '';
if (!str_starts_with($type, 'Transaction.') || $pid === '') {
    echo '{"ok":true}';   // 결제와 관계없는 알림(빌링키 등)은 받기만
    exit;
}
$res = payment_sync($pid, 'webhook:' . $type);
if (!$res['ok'] && in_array($res['code'] ?? '', ['remote', 'server'], true)) {
    http_response_code(500);   // 일시 오류 — 포트원이 다시 보냄
}
echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
