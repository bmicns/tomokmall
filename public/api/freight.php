<?php
declare(strict_types=1);
/**
 * GET /api/freight.php?product_id={id}&dest={지역 키}&via={경유지 키(선택)}&qty={수량}
 * 상품 1종의 예상 운반비(T map 화물차 거리 × 자동 배차 차량) 산출 — app/freight.php.
 *
 * 인증: 불필요(운임 시세는 민감정보 아님). 검증: id/qty 정수, dest·via 는 지역 목록(FREIGHT_REGIONS·배편 지역)만.
 * 출처: 화물중개 콜업체 공시 시세(신뢰도 中) — 응답에 "예상·참고" 단서 포함.
 */

require __DIR__ . '/../../app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'GET only']);
    exit;
}

$productId = (int) ($_GET['product_id'] ?? 0);
$dest      = trim((string) ($_GET['dest'] ?? ''));
$via       = trim((string) ($_GET['via'] ?? ''));
$qty       = max(1, min(99999, (int) ($_GET['qty'] ?? 1)));
$isRegion  = fn(string $k): bool => isset(FREIGHT_REGIONS[$k]) || isset(FREIGHT_SHIP_REGIONS[$k]);

if ($productId <= 0 || !$isRegion($dest) || ($via !== '' && !$isRegion($via))) {
    echo json_encode(['ok' => false, 'error' => '도착 지역과 상품을 확인해 주세요.']);
    exit;
}

$pdo = db();
if (!$pdo) {
    echo json_encode(['ok' => false, 'error' => 'DB 연결 불가']);
    exit;
}

try {
    // 상품 + 카테고리 대/중분류(출하권역 판정용)
    $st = $pdo->prepare(
        'SELECT p.spec, p.name, p.dim_l, p.external_source,
                c.name    AS cat_name,
                mid.name  AS mid_name,
                root.name AS root_name
         FROM products p
         JOIN categories c        ON c.id   = p.category_id
         LEFT JOIN categories mid ON mid.id = c.parent_id
         LEFT JOIN categories root ON root.id = mid.parent_id
         WHERE p.id = :id AND p.is_active = 1'
    );
    $st->execute([':id' => $productId]);
    $p = $st->fetch();
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'error' => '조회 실패']);
    exit;
}

if (!$p) {
    echo json_encode(['ok' => false, 'error' => '상품을 찾을 수 없습니다.']);
    exit;
}

// 길이 규칙 A·따로 안내 품목(PHC파일) — app/freight.php freight_line_length
$len = freight_line_length((string) $p['name'], (string) ($p['cat_name'] ?? ''), $p['mid_name'] ?? null, $p['dim_l'] ?? null);

// 단위중량(kg) 추출 (spec의 '중량: 950kg' / '2,640kg' — 천단위 쉼표 허용)
$sp     = parse_spec_field((string) $p['spec']);
$unitKg = freight_unit_kg((string) $sp['weight']);
if ($unitKg <= 0) {
    echo json_encode(['ok' => false, 'error' => '이 상품은 중량 정보가 없어 운임을 예상할 수 없습니다. 견적요청 시 안내드립니다.']);
    exit;
}

// 출발지 = 상품 업체의 지역(출발지) — 업체 관리에서 필수(12-09), 없으면 경기 화성
$origin  = freight_product_origin($p['external_source'] ?? null, freight_vendor_origins($pdo), $p['root_name'] ?? null, $p['mid_name'] ?? null);
$totalKg = $unitKg * $qty;
$est     = freight_estimate_lines([['unit_kg' => $unitKg, 'qty' => $qty, 'origin' => $origin['key'], 'group' => $origin['group'], 'len_m' => $len['len_m'], 'ask' => $len['ask']]], $dest, $via !== '' ? $via : null);

if ($est['status'] === 'negotiate') {
    echo json_encode(['ok' => true, 'status' => 'negotiate', 'msg' => $est['msg'] ?? '운반비를 따로 안내해 드립니다.', 'total_kg' => $totalKg, 'origin' => $origin['label']], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($est['status'] !== 'ok') {
    echo json_encode(['ok' => false, 'error' => '운반비를 계산하지 못했습니다. 담당자 확인 후 안내드립니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'ok'       => true,
    'status'   => 'ok',
    'origin'   => $origin['label'],   // 출발지 글자('경기도 평택시')
    'dest'     => freight_region_label($est['dest']),
    'via'      => $est['via'] !== null ? freight_region_label($est['via']) : null,
    'km'       => $est['km'],
    'unit_kg'  => $unitKg,
    'qty'      => $qty,
    'total_kg' => $totalKg,
    'trucks'   => $est['trucks'],   // '5톤 1대'
    'by_len'   => $est['by_len'],
    'lines'    => $est['lines'],    // 경유 금액 줄
    'why'      => $est['why'],
    'source'   => $est['source'],   // tmap | table(대체용 거리 표)
    'freight'  => $est['freight'],  // 예상 운반비(원, 부가세 별도·지게차 상하차·편도)
], JSON_UNESCAPED_UNICODE);
