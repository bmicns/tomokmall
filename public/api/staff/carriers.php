<?php
declare(strict_types=1);
/**
 * 운송업체(carriers) 등록·수정·사용 여부 — 직원 이상. 업체 관리 화면 '운송업체' 탭(12-15)
 * POST JSON {action:'save', id?, name, contact, phone, fax, memo} | {action:'active', id, is_active}
 * 행은 지우지 않는다(송장에 이름이 복사돼 있지만 연결 id 도 남김) — 활성/비활성만
 */
require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require __DIR__ . '/../../../app/po_shipment.php';

header('Content-Type: application/json; charset=utf-8');
set_exception_handler(function (\Throwable $e) {
    error_log('[api/staff/carriers] ' . get_class($e) . ': ' . $e->getMessage());
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '서버 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.'], JSON_UNESCAPED_UNICODE);
    exit;
});

require_staff();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '허용되지 않는 메서드'], JSON_UNESCAPED_UNICODE);
    exit;
}
$out = function (array $a): never { echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; };
if (!pos_schema_ready()) { $out(['ok' => false, 'error' => '운송업체 기능이 아직 준비되지 않았습니다.']); }

$b = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($b)) { $out(['ok' => false, 'error' => '요청 형식이 올바르지 않습니다.']); }
$id = (int) ($b['id'] ?? 0);

if (($b['action'] ?? '') === 'save') {
    $v = [
        'name' => pos_str($b['name'] ?? '', 120), 'contact' => pos_str($b['contact'] ?? '', 80) ?: null,
        'phone' => pos_str($b['phone'] ?? '', 40) ?: null, 'fax' => pos_str($b['fax'] ?? '', 40) ?: null,
        'memo' => pos_str($b['memo'] ?? '', 255) ?: null,
    ];
    if ($v['name'] === '') { $out(['ok' => false, 'error' => '업체명을 입력해 주세요.']); }
    if ($v['fax'] === null) { $out(['ok' => false, 'error' => '팩스 번호를 입력해 주세요.']); }
    foreach (['phone', 'fax'] as $k) {
        $digits = $v[$k] === null ? '' : preg_replace('/\D/', '', $v[$k]);
        if ($v[$k] !== null && (!preg_match('/^[0-9\-\s()+]{7,40}$/', $v[$k]) || strlen($digits) < 8 || strlen($digits) > 12)) {
            $out(['ok' => false, 'error' => ($k === 'fax' ? '팩스 번호' : '연락처') . '를 다시 확인해 주세요.']);
        }
    }
    if ($id > 0) {
        $st = db()->prepare('UPDATE carriers SET name=:name, contact=:contact, phone=:phone, fax=:fax, memo=:memo WHERE id=:id');
        $st->execute($v + ['id' => $id]);
    } else {
        db()->prepare('INSERT INTO carriers (name, contact, phone, fax, memo) VALUES (:name, :contact, :phone, :fax, :memo)')->execute($v);
        $id = (int) db()->lastInsertId();
    }
    $out(['ok' => true, 'id' => $id]);
}

if (($b['action'] ?? '') === 'active') {
    db()->prepare('UPDATE carriers SET is_active = :a WHERE id = :id')->execute(['a' => empty($b['is_active']) ? 0 : 1, 'id' => $id]);
    $out(['ok' => true]);
}

$out(['ok' => false, 'error' => '알 수 없는 요청입니다.']);
