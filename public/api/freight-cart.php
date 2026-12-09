<?php
declare(strict_types=1);
/**
 * GET /api/freight-cart.php?dest={지역 키}&via={경유지 키(선택)}&items={product_id}:{수량},{product_id}:{수량},...
 * 견적 화면(여러 품목)의 예상 운임 산출 — 품목 총중량으로 1회 배차(상품별 운임 단순 합산 아님).
 *
 * 인증: 불필요(운임 시세·상품 중량은 민감정보 아님, 읽기 전용 — DB 변경 없음).
 * 검증: dest·via 는 지역 목록(FREIGHT_REGIONS·배편 지역)만, items 는 최대 50개·product_id 양의 정수·수량 1~99999·중복 금지.
 * 응답 status: ok(중량 없는 품목은 빼고 계산, missing 개수) | missing_weight(중량 있는 품목 없음) | negotiate(배편·400km 초과·10m 넘는 제품 → msg)
 * 출처: 화물중개 콜업체 공시 시세(신뢰도 中) — 부가세 별도·지게차 상하차·편도 기준 "예상(참고)".
 */

require __DIR__ . '/../../app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const FREIGHT_CART_MAX_ITEMS = 50;

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'GET only']);
    exit;
}

$dest     = trim((string) ($_GET['dest'] ?? ''));
$via      = trim((string) ($_GET['via'] ?? ''));
$rawItems = trim((string) ($_GET['items'] ?? ''));
$isRegion = fn(string $k): bool => isset(FREIGHT_REGIONS[$k]) || isset(FREIGHT_SHIP_REGIONS[$k]);

if (!$isRegion($dest) || ($via !== '' && !$isRegion($via))) {
    echo json_encode(['ok' => false, 'error' => '배송 지역을 확인해 주세요.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// items 파싱: "12:2,34:4"
$qtyById = [];
if ($rawItems !== '' && strlen($rawItems) <= 1000) {
    foreach (explode(',', $rawItems) as $pair) {
        if (!preg_match('/^([1-9][0-9]{0,9}):([1-9][0-9]{0,4})$/', trim($pair), $m)) {
            $qtyById = [];
            break;
        }
        $pid = (int) $m[1];
        if (isset($qtyById[$pid])) { $qtyById = []; break; } // 중복 product_id 거부
        $qtyById[$pid] = (int) $m[2];                         // 정규식으로 1~99999 보장
    }
}
if (!$qtyById || count($qtyById) > FREIGHT_CART_MAX_ITEMS) {
    echo json_encode(['ok' => false, 'error' => '견적 품목 정보를 확인해 주세요.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
if (!$pdo) {
    echo json_encode(['ok' => false, 'error' => 'DB 연결 불가'], JSON_UNESCAPED_UNICODE);
    exit;
}

$cl = freight_cart_lines($pdo, $qtyById);   // 상품 중량(spec) + 출하권역 — app/freight.php (AI 상담 견적 카드와 같은 계산)
if ($cl === null) {
    echo json_encode(['ok' => false, 'error' => '조회 실패'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($cl['found'] !== count($qtyById)) {
    echo json_encode(['ok' => false, 'error' => '판매 중이 아닌 품목이 포함되어 있습니다. 화면을 새로고침해 주세요.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$lines        = $cl['lines'];
$missingNames = $cl['missing_names'];

$est = freight_estimate_lines($lines, $dest, $via !== '' ? $via : null);
if ($est['status'] === 'invalid') {
    echo json_encode(['ok' => false, 'error' => '운임을 산출할 수 없습니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$out = ['ok' => true, 'status' => $est['status'], 'dest' => freight_region_label($dest)];
if ($est['status'] === 'ok') {
    $out += [
        'freight'  => $est['freight'],   // 예상 운반비(원, 부가세 별도·지게차 상하차·편도)
        'total_kg' => $est['total_kg'],
        'km'       => $est['km'],
        'trucks'   => $est['trucks'],    // '5톤 1대'
        'by_len'   => $est['by_len'],
        'lines'    => $est['lines'],
        'why'      => $est['why'],
        'source'   => $est['source'],
        'via'      => $est['via'] !== null ? freight_region_label($est['via']) : null,
        'missing'  => $est['missing'],
        'missing_names' => $est['missing'] > 0 ? $missingNames : [],
        'origins'  => freight_parts_view($est['parts'], freight_vendor_origins($pdo)), // 출발지(업체)별 줄 — 12-09
    ];
} elseif ($est['status'] === 'missing_weight') {
    $out += ['missing' => $est['missing'], 'missing_names' => $missingNames];
} elseif ($est['status'] === 'negotiate') {
    $out += ['msg' => $est['msg'] ?? '운반비를 따로 안내해 드립니다.'];
}

echo json_encode($out, JSON_UNESCAPED_UNICODE);
