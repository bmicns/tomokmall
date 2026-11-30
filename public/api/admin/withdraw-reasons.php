<?php
declare(strict_types=1);
/**
 * 관리자 탈퇴 사유 API (사용자 결정 2026-11-27 — 기한 없이 보관, 관리자가 직접 지움)
 * POST { action:'delete', ids:[N,…] } → 고른 사유 삭제(최대 100건, 관리자 화면 '선택 삭제' — 11-30)
 *      { action:'delete', id:N }     → 한 건 삭제(예전 요청 모양도 받음)
 * 표: withdraw_reasons(회원과 연결 없음 — database/20261127_withdraw_reasons.sql)
 */

require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require_admin();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '허용되지 않는 메서드입니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$pdo = db();
if (!$pdo) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => '서버 오류가 발생했습니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$body   = json_decode(file_get_contents('php://input') ?: '', true);
$body   = is_array($body) ? $body : [];
$action = (string) ($body['action'] ?? '');

if ($action === 'delete') {
    $raw = isset($body['ids']) && is_array($body['ids']) ? $body['ids'] : [$body['id'] ?? 0];
    $ids = [];
    foreach ($raw as $v) {
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            $n = (int) $v;
            if ($n > 0) { $ids[$n] = $n; }
        }
    }
    $ids = array_values($ids);
    if (!$ids || count($ids) > 100 || count($ids) !== count($raw)) {
        echo json_encode(['ok' => false, 'error' => '잘못된 요청입니다.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("DELETE FROM withdraw_reasons WHERE id IN ($in)");
        $st->execute($ids);
        echo json_encode(['ok' => true, 'deleted' => $st->rowCount()], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('admin withdraw-reasons: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => '삭제하지 못했습니다.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

echo json_encode(['ok' => false, 'error' => '알 수 없는 요청입니다.'], JSON_UNESCAPED_UNICODE);
