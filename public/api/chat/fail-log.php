<?php
declare(strict_types=1);
/**
 * POST /api/chat/fail-log.php — 손님 화면에서 생긴 AI 상담 실패 기록(마스터님 요청 2026-12-09 'AI 실패 사항은 항상 기록').
 * 서버가 답을 만들었어도 화면이 받지 못한 경우(응답 끊김·호스팅 오류 화면·화면 기다림 한도)는 서버 쪽 기록(rag_fail)에 남지 않으므로
 * 화면이 알려 준다. 기록 위치는 서버 실패와 같은 app/logs/ai-fail.log(웹루트 밖, 화면 없음) — 질문 100자·전화/이메일 모양 지움.
 *   {where:'quick'|'consult', sid, msg, code:'client_cut'|'client_timeout'|'client_recovered', http?, ms?, detail?} → {ok}
 * 남용 막기: 이 브라우저 세션에서 10분에 20건까지, 글자 길이 제한. 고객에게 보이는 것은 없음.
 */
require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require __DIR__ . '/../../../app/rag.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
$body = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true);
$body = is_array($body) ? $body : [];
$code = (string) ($body['code'] ?? '');
if (!in_array($code, ['client_cut', 'client_timeout', 'client_recovered'], true)) {
    echo json_encode(['ok' => false]);
    exit;
}
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
$now  = time();
$hits = array_values(array_filter((array) ($_SESSION['ai_fail_log_hits'] ?? []), static fn($t) => is_int($t) && $t > $now - 600));
if (count($hits) >= 20) {
    session_write_close();
    echo json_encode(['ok' => false]);
    exit;
}
$hits[] = $now;
$_SESSION['ai_fail_log_hits'] = $hits;
$user = current_user();
session_write_close();

$where  = ($body['where'] ?? '') === 'consult' ? 'consult' : 'quick';
$sid    = substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($body['sid'] ?? '')), 0, 40);
$detail = mb_substr(trim((string) ($body['detail'] ?? '')), 0, 120);
$fail = rag_fail($code, ($where === 'quick' ? '빠른 상담' : 'AI 상담') . ' 화면' . ($detail !== '' ? ' — ' . $detail : ''), false, [
    'http'    => max(0, min(999, (int) ($body['http'] ?? 0))),
    'elapsed' => round(max(0, min(600000, (int) ($body['ms'] ?? 0))) / 1000, 1),
]);
$fail['fail']['type'] = 'client_error';
rag_log_fail($sid, mb_substr((string) ($body['msg'] ?? ''), 0, 200), $fail, isset($user['id']) ? (int) $user['id'] : null);
echo json_encode(['ok' => true]);
