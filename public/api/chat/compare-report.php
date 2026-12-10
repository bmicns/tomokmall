<?php
declare(strict_types=1);
/**
 * POST /api/chat/compare-report.php — 비교견적 오류 신고(마스터님 12-10, 시안 1안).
 *   {sid:'qc…', items:[{kind:'row'|'miss', i:번호, name:품명}], reason:'read'|'num'|'match'|'etc', memo?:'기타 글(200자)'} → {ok} / {ok:false, error}
 * 회원만·본인 상담의 비교 결과만(app/compare_report.php). 저장하는 품목은 상담 로그에서 다시 꺼낸다(가격 없음).
 * 남용 막기: 이 브라우저 세션에서 10분에 10건까지.
 */
require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require __DIR__ . '/../../../app/compare_report.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
$fail = static function (string $msg, int $code = 200): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
};

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
$user = current_user();
$now  = time();
$hits = array_values(array_filter((array) ($_SESSION['cmp_report_hits'] ?? []), static fn($t) => is_int($t) && $t > $now - 600));
$limited = count($hits) >= 10;
if ($user && !$limited) {
    $hits[] = $now;
    $_SESSION['cmp_report_hits'] = $hits;
}
session_write_close();
if (!$user) { $fail('회원 전용 기능입니다. 회원가입이나 로그인을 해주세요.', 401); }
if ($limited) { $fail('잠시 후 다시 신고해 주세요.'); }

$body   = json_decode((string) file_get_contents('php://input', false, null, 0, 8192), true);
$body   = is_array($body) ? $body : [];
$sid    = substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($body['sid'] ?? '')), 0, 64);
$reason = (string) ($body['reason'] ?? '');
$sel    = is_array($body['items'] ?? null) ? array_values($body['items']) : [];
if (!str_starts_with($sid, 'qc') || !cmp_report_reason_ok($reason) || !$sel || count($sel) > CMP_REPORT_MAX_ITEMS) {
    $fail('신고할 품목과 다른 점을 골라 주세요.');
}
$memo = cmp_report_memo($reason, (string) ($body['memo'] ?? ''));

try {
    $pdo = db();
    if (!$pdo || !cmp_report_ready($pdo)) { $fail('지금은 신고할 수 없습니다. 잠시 후 다시 시도해 주세요.'); }
    $found = cmp_report_find_log($pdo, $sid, (int) $user['id'], $sel);
    if ($found === null) { $fail('신고할 비교 결과를 찾지 못했습니다. 화면을 새로 고친 뒤 다시 시도해 주세요.'); }
    cmp_report_save($pdo, (int) $user['id'], $sid, $found[0], $reason, $memo, $found[1]);
} catch (Throwable $e) {
    error_log('compare report: ' . $e->getMessage());
    $fail('일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.');
}
echo json_encode(['ok' => true]);
