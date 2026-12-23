<?php
declare(strict_types=1);
/**
 * 직원 발주서·송장 API (app/po_shipment.php)
 * POST JSON {action, estimate_id, vendor_id, ...}
 *   save_po   — 발주서 작성·수정(매입 단가 → 금액은 서버 계산)
 *   save_ship — 송장 작성·수정
 *   send      — 팩스 전송 {doc:'PO'|'SHIP', id} (바로빌, app/po_fax.php)
 *   logs      — 전송 내역 {doc:'PO'|'SHIP', id}
 *   memo      — 직원 메모만 저장(견적 상태와 관계없이 — estimates.staff_memo, 가격 칸 아님)
 * 오류는 HTTP 200 + {"ok":false,"error":…}(estimates.php 와 같은 방식), 예외 상세는 서버 로그에만.
 */
require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require __DIR__ . '/../../../app/po_shipment.php';
require __DIR__ . '/../../../app/po_fax.php';

header('Content-Type: application/json; charset=utf-8');

set_exception_handler(function (\Throwable $e) {
    error_log('[api/staff/po-shipment] ' . get_class($e) . ': ' . $e->getMessage());
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '서버 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.'], JSON_UNESCAPED_UNICODE);
    exit;
});

$staff = require_staff();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '허용되지 않는 메서드'], JSON_UNESCAPED_UNICODE);
    exit;
}

$out = function (array $a): never {
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
};

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) { $out(['ok' => false, 'error' => '요청 형식이 올바르지 않습니다.']); }
$action = (string) ($body['action'] ?? '');

$estimateId = (int) ($body['estimate_id'] ?? 0);
$st = db()->prepare('SELECT * FROM estimates WHERE id = :id');
$st->execute(['id' => $estimateId]);
$estimate = $st->fetch();
if (!$estimate) { $out(['ok' => false, 'error' => '견적을 찾을 수 없습니다.']); }

if ($action === 'memo') {
    $memo = mb_substr(trim((string) ($body['memo'] ?? '')), 0, 1000);
    db()->prepare('UPDATE estimates SET staff_memo = :m WHERE id = :id')->execute(['m' => $memo, 'id' => $estimateId]);
    $out(['ok' => true]);
}

if (!pos_schema_ready()) { $out(['ok' => false, 'error' => '발주서·송장 기능이 아직 준비되지 않았습니다.']); }

try {
    if ($action === 'save_po') {
        $r = pos_save_po($estimate, (int) ($body['vendor_id'] ?? 0), $body, (int) $staff['id']);
        $out(['ok' => true] + $r);
    }
    if ($action === 'save_ship') {
        $r = pos_save_ship($estimate, (int) ($body['vendor_id'] ?? 0), $body, (int) $staff['id']);
        $out(['ok' => true] + $r);
    }
} catch (\InvalidArgumentException $e) {
    $out(['ok' => false, 'error' => $e->getMessage()]);
}

if ($action === 'send') {
    if (!pos_estimate_open($estimate)) { $out(['ok' => false, 'error' => '완료된 견적만 전송할 수 있습니다.']); }
    $type = ($body['doc'] ?? '') === 'SHIP' ? 'SHIP' : 'PO';
    $doc = pos_load_doc($type, (int) ($body['id'] ?? 0));
    if (!$doc || (int) $doc['estimate_id'] !== $estimateId) { $out(['ok' => false, 'error' => '문서를 찾을 수 없습니다.']); }
    $out(pos_fax_send($type, $doc, (int) $staff['id']));
}

if ($action === 'logs') {
    $type = ($body['doc'] ?? '') === 'SHIP' ? 'SHIP' : 'PO';
    $doc = pos_load_doc($type, (int) ($body['id'] ?? 0));
    if (!$doc || (int) $doc['estimate_id'] !== $estimateId) { $out(['ok' => false, 'error' => '문서를 찾을 수 없습니다.']); }
    pos_fax_refresh($type, (int) $doc['id']);
    $rows = array_map(fn($l) => [
        'at' => date('Y-m-d H:i', strtotime((string) $l['requested_at'])),
        'how' => '팩스',
        'result' => $l['result'],
        'msg' => $l['result'] === 'FAIL' ? (string) ($l['result_message'] ?? '') : '',
    ], pos_send_logs($type, (int) $doc['id']));
    $out(['ok' => true, 'logs' => $rows]);
}

$out(['ok' => false, 'error' => '알 수 없는 요청입니다.']);
