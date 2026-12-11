<?php
declare(strict_types=1);
/**
 * 화물 운임 견적 엔진 (거리 × 차량 → 예상 운반비) — 2026-12-08 새 방식(마스터님 결정 12-01~12-08)
 *
 * - 지역: 시·군 163곳(app/freight_regions.php, 케이토목 목록) + 배편 지역(제주·울릉·옹진 → 별도 안내)
 * - 거리: 견적 때 T map 화물차 경로(차량 폭·길이·중량, 높이는 짐 실은 높이 4.0m 기준) — 결과는 약관상 24시간만 보관.
 *         T map 을 쓸 수 없으면(키 없음·오류·높이 제한 등) 대체용 거리 표(OpenStreetMap)로 계산.
 *         기준 좌표 = 지역별 큰길/IC(12-08).
 * - 차량: 케이토목 8종 자동 배차(1·1.4·2.5·3.5·5·5톤축(최대 11톤)·18·25톤), 길이 긴 상품은 적재함 길이로 최소 차량.
 * - 요율: 콜업체 2곳(전국레츠고화물 1833-7624·전국한백퀵화물) 공시 요금 평균, 14구간(~400km, 넘으면 별도 안내).
 * - 경유: 같은 시·군 = 기본 운임 + 경유비(다불러 전국화물콜 1800-0510 '경유지 추가 금액(한 곳당)'),
 *         다른 시·군 = 구간별 편도 운임 합계(화물링크 '타지역 경유시 편도운임으로 산출').
 * - 할증: 자동 할증 없음(12-08). 특수 지역·현장 할증은 직원 견적 상세에서 담당자가 운반비에 더한다.
 * - 고객 안내 금액(12-11 마스터님): 요율표로 계산한 운임에 5%를 더해 안내한다(freight_guide_amount — 구간 운임·경유비마다,
 *   100원 단위 올림). 실제 운송비는 배송업체에 확인해 견적서에서 담당자가 정한다(추가 할증 칸).
 *   비율은 /app/.env FREIGHT_GUIDE_MARKUP_PCT 로 배포 없이 바꿀 수 있다(0 = 더하지 않음, 0~30).
 * - 중량 없는 품목: 운임에서 빼고 안내 문구만(12-07).
 * 금액은 부가세 별도·지게차 상하차·편도 기준 예상(참고)이다.
 */

require_once __DIR__ . '/freight_regions.php';

// 거리 구간 상한(km) — 요율 배열과 1:1. 400km 초과 = 별도 안내
const FREIGHT_BRACKET_KM = [10, 20, 30, 60, 90, 110, 130, 150, 170, 200, 250, 300, 350, 400];

/*
 * 차량 8종(케이토목). 요율 = 콜업체 2곳 평균(만원, 위 구간 순). bed_m = 적재함 길이(m, 12-04 결정).
 * via = 같은 시·군 경유비(원, 한 곳당). 크기(cm)·공차중량(kg) = T map 화물차 경로용, 근거:
 *   1톤 포터2 슈퍼캡 초장축(전장 5,155·전폭 1,740)·봉고3 킹캡 초장축(공차 1,705) / 1.4톤 봉고3 1.4톤 킹캡(2006 기아 제원표: 5,425·1,750, 차량중량 2,015)
 *   2.5톤 마이티 2.5톤 일반캡 장축(6,210·2,080) / 3.5톤 마이티 3.5톤 일반캡 장축(6,720·2,180)
 *   5톤 파비스 5.5톤 카고 초장축(8,750·2,400, 적재함 6,250) / 5톤축 파비스 8.5톤 고하중 극초장축7.4(9,890·2,420) + 가변축
 *   18·25톤 엑시언트 8x4 19톤·10x4 25톤 초장축(12,710·2,490) — 현대·기아 제원표(2025~2026)
 * 총중량(T map 필수값) = 공차중량 + 화물(1·1.4톤), 그 밖은 제조사 허용총중량(마이티 2.5톤 7.5톤·3.5톤 8톤, 파비스 5.5톤 15.5톤·8.5톤 17톤)
 *   또는 도로법 운행 제한 총중량 40톤(18·25톤) — 무게 제한 도로를 보수적으로 피하게.
 * 높이는 차 높이 대신 짐 실은 높이 4.0m(도로법 운행 제한 높이)를 모든 차에 쓴다(12-08 결정).
 */
const FREIGHT_TRUCKS = [
    ['name' => '1톤',   'kg' => 1000,  'bed_m' => 2.7,  'via' => 10000, 'w' => 174, 'l' => 516,  'curb' => 1705, 'gvw' => 0,      'r' => [4,5,6,7,8,9,10,11,12,13,15,17,19,20]],
    ['name' => '1.4톤', 'kg' => 1400,  'bed_m' => 3.1,  'via' => 10000, 'w' => 175, 'l' => 543,  'curb' => 2015, 'gvw' => 0,      'r' => [5,6,8,8,9,10,11,12,13,14,16,18,20,21]],
    ['name' => '2.5톤', 'kg' => 2500,  'bed_m' => 4.3,  'via' => 20000, 'w' => 208, 'l' => 621,  'curb' => 0, 'gvw' => 7500,      'r' => [7,8,10,10,11,12,13,14,16,19,21,26,28,29]],
    ['name' => '3.5톤', 'kg' => 3500,  'bed_m' => 4.9,  'via' => 20000, 'w' => 218, 'l' => 672,  'curb' => 0, 'gvw' => 8000,      'r' => [8,9,11,11,12,13,14,15,17,20,22,27,29,31]],
    ['name' => '5톤',   'kg' => 5000,  'bed_m' => 6.2,  'via' => 20000, 'w' => 240, 'l' => 875,  'curb' => 0, 'gvw' => 15500,     'r' => [9,10,12,12,13,14,15,16,18,22,25,29,31,32]],
    ['name' => '5톤축', 'kg' => 11000, 'bed_m' => 7.3,  'via' => 20000, 'w' => 242, 'l' => 989,  'curb' => 0, 'gvw' => 17000,     'r' => [11,12,14,14,15,16,17,18,20,23,26,30,33,35]],
    ['name' => '18톤',  'kg' => 18000, 'bed_m' => 10.1, 'via' => 30000, 'w' => 249, 'l' => 1271, 'curb' => 0, 'gvw' => 40000,    'r' => [17,18,20,21,23,25,26,28,29,31,40,45,50,55]],
    ['name' => '25톤',  'kg' => 25000, 'bed_m' => 9.8,  'via' => 30000, 'w' => 249, 'l' => 1271, 'curb' => 0, 'gvw' => 40000,    'r' => [19,20,22,23,25,27,28,30,32,33,42,48,53,58]],
];
// 중량 없는 품목 안내(마스터님 12-07 확정 문구 — 바꾸지 않음)
const FREIGHT_MISSING_WEIGHT_NOTE = '중량 정보를 알기 어려운 품목은 운반비에 포함되지 않았습니다. 담당자 확인 후 안내드립니다.';
const FREIGHT_GUIDE_MARKUP_PCT = 5;  // 고객 안내 운임 = 계산 운임 + 5%(12-11 마스터님). /app/.env FREIGHT_GUIDE_MARKUP_PCT 가 있으면 그 값
const FREIGHT_LOAD_HEIGHT_CM = 400;   // 짐 실은 높이 기준 4.0m(12-08)
const FREIGHT_ROUTE_TTL      = 86400; // T map 결과 보관 한도(약관: 저장 후 24시간 이상 사용 불가)
const FREIGHT_CACHE_DIR      = __DIR__ . '/cache/freight';

// 출하지(시·도) → 출발 지역 키. 업체 출발지가 없을 때만 쓰는 예전 기준(경기 단일 출하, 화성)
const FREIGHT_ORIGIN_REGION = ['경기' => '경기 화성'];
// 출발지 = 상품 업체의 '지역(출발지)'(vendors.region — 마스터님 12-09). 업체에 지역이 없을 때만 이 기준
const FREIGHT_FALLBACK_ORIGIN_KEY = '경기 화성';

// 시·도만 아는 경우(AI 상담 견적 카드)의 대표 지역 = 시·도청 소재지
const FREIGHT_SIDO_DEFAULT_REGION = [
    '서울' => '서울 강북', '부산' => '부산 부산', '대구' => '대구 대구', '인천' => '인천 남동', '광주' => '광주 광주',
    '대전' => '대전 대전', '울산' => '울산 울산', '세종' => '세종 세종', '경기' => '경기 수원', '강원' => '강원 춘천',
    '충북' => '충북 청주', '충남' => '충남 홍성', '전북' => '전북 전주', '전남' => '전남 무안', '경북' => '경북 안동',
    '경남' => '경남 창원', '제주' => '제주 제주시',
];

/** 시·도 이름 목록(화면 순서) */
function freight_sido_list(): array
{
    $out = [];
    foreach (FREIGHT_REGIONS as $r) { $out[$r[0]] = true; }
    foreach (FREIGHT_SHIP_REGIONS as $r) { $out[$r[0]] = true; }
    return array_keys($out);
}

/**
 * 화면용 지역 목록: [['key','sido','name','ship'], ...] — 시·도 순서대로 육로 지역 다음 배편 지역.
 */
function freight_region_options(): array
{
    $rows = [];
    foreach (freight_sido_list() as $sido) {
        foreach (FREIGHT_REGIONS as $k => $r) {
            if ($r[0] === $sido) { $rows[] = ['key' => $k, 'sido' => $sido, 'name' => $r[1], 'ship' => false]; }
        }
        foreach (FREIGHT_SHIP_REGIONS as $k => $r) {
            if ($r[0] === $sido) { $rows[] = ['key' => $k, 'sido' => $sido, 'name' => $r[1], 'ship' => true]; }
        }
    }
    return $rows;
}

// 지역 검색에서 시·군 이름 말고 자주 쓰는 동네 이름 → 지역 키(시안 12-07, 케이토목 검색처럼 동네 이름으로 찾기)
const FREIGHT_REGION_ALIAS = [
    '해운대' => '부산 부산', '서면' => '부산 부산', '강남' => '서울 강남', '역삼' => '서울 강남', '서초' => '서울 강남',
    '송파' => '서울 강남', '노원' => '서울 강북', '일산' => '경기 고양(일산)', '분당' => '경기 성남', '판교' => '경기 성남',
    '동탄' => '경기 화성', '유성' => '대전 대전', '수성' => '대구 대구', '마산' => '경남 창원', '진해' => '경남 창원',
    '서귀포' => '제주 서귀포시', '영종도' => '인천 영종',
];

/** 화면 지역 선택(public/assets/freight-region.js)에 넘길 자료: 시·도 순서, 시·도별 [키, 이름], 동네 이름 */
function freight_region_js_data(): array
{
    $gus = [];
    foreach (freight_region_options() as $o) { $gus[$o['sido']][] = [$o['key'], $o['name']]; }
    return ['sidos' => freight_sido_list(), 'gus' => $gus, 'alias' => FREIGHT_REGION_ALIAS];
}

/**
 * 현장 주소 → 지역 키(직원 견적 상세에서 운반비 계산 지역 미리 고르기). 시·도와 시·군 이름이 모두 주소에 있을 때만, 아니면 null.
 * 예: '경기도 수원시 권선구 …' → '경기 수원', '부산광역시 해운대구 …' → '부산 부산'
 */
function freight_region_from_address(string $addr): ?string
{
    $t = preg_replace('/\s+/u', ' ', trim($addr)) ?? '';
    if ($t === '') { return null; }
    $first = explode(' ', $t)[0];
    $sido  = freight_region_normalize($first) ?? (in_array(mb_substr($first, 0, 2), freight_sido_list(), true) ? mb_substr($first, 0, 2) : null);
    if ($sido === null) { return null; }
    $best = null;
    foreach (array_merge(FREIGHT_REGIONS, FREIGHT_SHIP_REGIONS) as $k => $r) {
        if ($r[0] !== $sido) { continue; }
        $name = preg_replace('/\(.*\)$/u', '', $r[1]) ?? $r[1];   // '고양(일산)' → '고양'
        if ($name === $sido || ($name !== '' && mb_strpos($t, $name, mb_strlen($first)) !== false)) {
            if ($best === null || mb_strlen($name) > mb_strlen($best[1])) { $best = [$k, $name]; }
        }
    }
    if ($best === null && count(array_filter(FREIGHT_REGIONS, fn($r) => $r[0] === $sido)) === 1) {
        foreach (FREIGHT_REGIONS as $k => $r) { if ($r[0] === $sido) { return $k; } }
    }
    return $best[0] ?? null;
}

/** 지역 키 또는 시·도 이름 → 지역 키(모르면 null) */
function freight_region_key(string $dest): ?string
{
    $dest = trim($dest);
    if (isset(FREIGHT_REGIONS[$dest]) || isset(FREIGHT_SHIP_REGIONS[$dest])) { return $dest; }
    return FREIGHT_SIDO_DEFAULT_REGION[$dest] ?? null;
}

/** 시·도 이름인지(AI 상담 배송 지역 — 시·도 단위) */
function freight_is_sido(mixed $v): bool
{
    return is_string($v) && in_array($v, freight_sido_list(), true);
}

/** 화면 이름: '부산 부산' → '부산', '경기 수원' → '경기 수원' */
function freight_region_label(string $key): string
{
    $r = FREIGHT_REGIONS[$key] ?? FREIGHT_SHIP_REGIONS[$key] ?? null;
    if (!$r) { return $key; }
    $sido = $r[0]; $name = $r[1];
    return $name === $sido ? $sido : $sido . ' ' . $name;
}

/** 대체용 거리 표(km). 같은 지역 0, 표에 없으면 null */
function freight_table_km(string $a, string $b): ?int
{
    static $idx = null, $vals = null;
    if ($idx === null) {
        $idx  = array_flip(array_keys(FREIGHT_REGIONS));
        $vals = explode(',', FREIGHT_TABLE_KM);
    }
    if (!isset($idx[$a], $idx[$b])) { return null; }
    $i = $idx[$a]; $j = $idx[$b];
    if ($i === $j) { return 0; }
    if ($i > $j) { [$i, $j] = [$j, $i]; }
    $n = count($idx);
    $pos = $i * $n - intdiv($i * ($i + 1), 2) + ($j - $i - 1);
    return isset($vals[$pos]) ? (int) $vals[$pos] : null;
}

/** T map 화물차 경로를 쓸 수 있는지(키가 있고 테스트에서 끄지 않음) */
function freight_tmap_enabled(): bool
{
    return !defined('FREIGHT_TMAP_OFF') && trim((string) (getenv('TMAP_APP_KEY') ?: '')) !== '' && function_exists('curl_init');
}

/**
 * 두 지역 사이 도로 거리(km) — T map 화물차 경로(24시간 보관) → 실패하면 대체용 거리 표.
 * @param array $truck FREIGHT_TRUCKS 의 한 줄(경로 계산 차량 = 배차된 가장 큰 차)
 * @return array{km:float, source:string}|null  source = tmap | table
 */
function freight_route_km(string $from, string $to, array $truck, float $cargoKg): ?array
{
    if ($from === $to) { return ['km' => 0.0, 'source' => 'table']; }
    $a = FREIGHT_REGIONS[$from] ?? null;
    $b = FREIGHT_REGIONS[$to] ?? null;
    if (!$a || !$b) { return null; }

    if (freight_tmap_enabled()) {
        $ck   = sha1($from . '|' . $to . '|' . $truck['name']);
        $file = FREIGHT_CACHE_DIR . '/' . $ck . '.json';
        if (is_file($file)) {
            $c = json_decode((string) @file_get_contents($file), true);
            $age = is_array($c) ? time() - (int) ($c['at'] ?? 0) : PHP_INT_MAX;
            if (isset($c['km']) && $age < FREIGHT_ROUTE_TTL) {
                return ['km' => (float) $c['km'], 'source' => 'tmap'];
            }
            $failed = !empty($c['fail']) && $age < 3600; // 실패(높이 제한·시간 초과 등)는 1시간 동안 다시 부르지 않고 표로
            if (!$failed) { @unlink($file); } // 24시간 지난 결과는 지운다(약관)
        }
        if (empty($failed)) {
            $km = freight_tmap_truck_km($a, $b, $truck, $cargoKg);
            if (!is_dir(FREIGHT_CACHE_DIR)) { @mkdir(FREIGHT_CACHE_DIR, 0755, true); }
            @file_put_contents($file, json_encode($km !== null ? ['km' => $km, 'at' => time()] : ['fail' => 1, 'at' => time()]), LOCK_EX);
            if (random_int(1, 50) === 1) { freight_cache_sweep(); }
            if ($km !== null) { return ['km' => $km, 'source' => 'tmap']; }
        }
    }
    $t = freight_table_km($from, $to);
    return $t === null ? null : ['km' => (float) $t, 'source' => 'table'];
}

/** 24시간 지난 T map 보관 결과를 모두 지운다 */
function freight_cache_sweep(): void
{
    foreach (glob(FREIGHT_CACHE_DIR . '/*.json') ?: [] as $f) {
        if (time() - (int) @filemtime($f) >= FREIGHT_ROUTE_TTL) { @unlink($f); }
    }
}

/** T map 화물차 경로 1회 호출 → km(소수 1자리). 실패(키·네트워크·높이 제한 등)면 null — 원인은 error_log 에만 */
function freight_tmap_truck_km(array $a, array $b, array $truck, float $cargoKg): ?float
{
    $load = (int) max(1, min((float) $truck['kg'], $cargoKg));
    $body = [
        'startX' => (string) $a[3], 'startY' => (string) $a[2],
        'endX'   => (string) $b[3], 'endY'   => (string) $b[2],
        'reqCoordType' => 'WGS84GEO', 'resCoordType' => 'WGS84GEO',
        'truckType'   => '1',
        'truckWidth'  => (string) $truck['w'],
        'truckHeight' => (string) FREIGHT_LOAD_HEIGHT_CM,
        'truckLength' => (string) $truck['l'],
        'truckWeight' => (string) $load,
        'truckTotalWeight' => (string) ($truck['curb'] > 0 ? $truck['curb'] + $load : $truck['gvw']),
        'searchOption' => '0',
        'totalValue'  => '2',
    ];
    $ch = curl_init('https://apis.openapi.sk.com/tmap/truck/routes?version=1&format=json');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'appKey: ' . trim((string) getenv('TMAP_APP_KEY'))],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
    ]);
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = is_string($res) ? json_decode($res, true) : null;
    $m = $d['features'][0]['properties']['totalDistance'] ?? null;
    if ($code !== 200 || !is_numeric($m)) {
        $why = is_array($d) ? (string) ($d['error']['code'] ?? '') : 'no-response';
        error_log('[freight-tmap] http=' . $code . ' code=' . $why);
        return null;
    }
    return round(((float) $m) / 1000, 1);
}

/** 거리(km) → 구간 인덱스, 400km 초과면 null */
function freight_bracket_index(float $km): ?int
{
    foreach (FREIGHT_BRACKET_KM as $i => $max) {
        if ($km <= $max) { return $i; }
    }
    return null;
}

/**
 * 총중량(kg)·제품 길이(m) → 차량 구성. 25톤 넘는 분은 25톤 여러 대 + 나머지 가장 작은 차 1대.
 * 길이 규칙: 적재함이 제품 길이보다 짧은 차는 쓰지 않음. 10.1m 넘는 제품은 null(별도 안내).
 * @return array{list:list<array{i:int,count:int}>, by_len:bool}|null
 */
function freight_pick_trucks(float $totalKg, float $lenM = 0.0): ?array
{
    if ($totalKg <= 0) { return ['list' => [], 'by_len' => false]; }
    $minI = 0;
    if ($lenM > 0) {
        $minI = -1;
        foreach (FREIGHT_TRUCKS as $i => $t) { if ($t['bed_m'] >= $lenM) { $minI = $i; break; } }
        if ($minI < 0) { return null; }
    }
    $big  = count(FREIGHT_TRUCKS) - 1;
    $out  = [];
    $rest = $totalKg;
    if ($rest > FREIGHT_TRUCKS[$big]['kg']) {
        $n = (int) floor($rest / FREIGHT_TRUCKS[$big]['kg']);
        $out[] = ['i' => $big, 'count' => $n];
        $rest -= $n * FREIGHT_TRUCKS[$big]['kg'];
    }
    if ($rest > 0) {
        $pick = $big;
        foreach (FREIGHT_TRUCKS as $i => $t) { if ($t['kg'] >= $rest) { $pick = $i; break; } }
        $out[] = ['i' => $pick, 'count' => 1];
    }
    $byLen = false;
    foreach ($out as &$x) { if ($x['i'] < $minI) { $x['i'] = $minI; $byLen = true; } }
    unset($x);
    return ['list' => $out, 'by_len' => $byLen];
}

/** 구간 인덱스·차량 구성 → 운임(원) */
function freight_fare(array $list, int $bi): int
{
    $sum = 0;
    foreach ($list as $x) { $sum += FREIGHT_TRUCKS[$x['i']]['r'][$bi] * 10000 * $x['count']; }
    return $sum;
}

/** 고객 안내 운임 비율(%) — .env FREIGHT_GUIDE_MARKUP_PCT(0~30, 숫자가 아니면 기본 5) */
function freight_guide_markup_pct(): float
{
    $v = getenv('FREIGHT_GUIDE_MARKUP_PCT');
    if ($v === false || trim((string) $v) === '' || !is_numeric(trim((string) $v))) { return (float) FREIGHT_GUIDE_MARKUP_PCT; }
    return max(0.0, min(30.0, (float) trim((string) $v)));
}

/** 계산 운임(원) → 고객 안내 운임(원): 비율만큼 더하고 100원 단위 올림(12-11) */
function freight_guide_amount(int $won, ?float $pct = null): int
{
    $pct ??= freight_guide_markup_pct();
    if ($won <= 0 || $pct <= 0) { return max(0, $won); }
    return (int) (ceil(round($won * (100 + $pct) / 100, 2) / 100) * 100);
}

/** 차량 구성 → '5톤 1대 + 1톤 1대' */
function freight_trucks_text(array $list): string
{
    return implode(' + ', array_map(fn($x) => FREIGHT_TRUCKS[$x['i']]['name'] . ' ' . $x['count'] . '대', $list));
}

/**
 * 예상 운반비 1건(출발 지역 → [경유지] → 도착 지역).
 * @return array status = ok | negotiate(배편·400km 초과·10m 넘는 제품 — msg 안내) | invalid
 *   ok: total, km, trucks(텍스트), list, by_len, lines(금액 줄), source(tmap|table), legs
 */
function freight_quote(string $origin, string $dest, ?string $via, float $totalKg, float $lenM = 0.0): array
{
    $dest   = freight_region_key($dest) ?? '';
    $viaRaw = trim((string) $via);
    $via    = $viaRaw !== '' ? freight_region_key($viaRaw) : null;
    if ($dest === '' || ($viaRaw !== '' && $via === null)) {
        return ['status' => 'invalid'];
    }
    if (!isset(FREIGHT_REGIONS[$origin]) || $totalKg <= 0) { return ['status' => 'invalid']; }
    foreach ([$dest, $via] as $k) {
        if ($k !== null && isset(FREIGHT_SHIP_REGIONS[$k])) {
            $n = str_starts_with($k, '제주') ? '제주' : FREIGHT_SHIP_REGIONS[$k][1];
            return ['status' => 'negotiate', 'reason' => 'ship', 'msg' => $n . freight_josa($n) . ' 배편 운송이 필요해 운반비를 따로 안내해 드립니다.'];
        }
    }
    $pk = freight_pick_trucks($totalKg, $lenM);
    if ($pk === null) {
        return ['status' => 'negotiate', 'reason' => 'length', 'msg' => '길이가 10m가 넘는 제품은 운반비를 따로 안내해 드립니다.'];
    }
    $list = $pk['list'];
    $maxI = max(array_map(fn($x) => $x['i'], $list));
    $truck = FREIGHT_TRUCKS[$maxI];
    $cargo = min($totalKg, (float) $truck['kg']);

    $same = $via === null || $via === $dest;
    $legs = $same ? [[$origin, $dest]] : [[$origin, $via], [$via, $dest]];
    $kms = []; $source = 'tmap';
    foreach ($legs as [$f, $t]) {
        $r = freight_route_km($f, $t, $truck, $cargo);
        if ($r === null) { return ['status' => 'invalid']; }
        if ($r['source'] !== 'tmap') { $source = 'table'; }
        $kms[] = $r['km'];
    }
    $fares = []; 
    foreach ($kms as $km) {
        $bi = freight_bracket_index($km);
        if ($bi === null) {
            return ['status' => 'negotiate', 'reason' => 'distance', 'km' => array_sum($kms),
                    'msg' => ($same ? '400km가 넘는 장거리는' : '400km가 넘는 구간이 있어') . ' 운반비를 따로 안내해 드립니다.'];
        }
        $fares[] = freight_guide_amount(freight_fare($list, $bi));   // 고객 안내 운임(+5%, 12-11)
    }
    $lines = [];
    if ($same) {
        $base   = $fares[0];
        $viaFee = $via !== null ? freight_guide_amount(array_sum(array_map(fn($x) => FREIGHT_TRUCKS[$x['i']]['via'] * $x['count'], $list))) : 0;
        if ($via !== null) { $lines[] = '기본 운임 ' . number_format($base) . '원 + 경유비 ' . number_format($viaFee) . '원'; }
        $rows  = [['name' => '기본 운임', 'amount' => $base]];
        if ($via !== null) { $rows[] = ['name' => '경유비', 'amount' => $viaFee]; }
        $total = $base + $viaFee;
        $why   = $via !== null ? ['경유지가 도착지와 같은 시·군이라 경유비만 추가됩니다.'] : [];
    } else {
        $lines[] = freight_region_label($origin) . ' → ' . freight_region_label($via) . ' 구간 운임 ' . number_format($fares[0]) . '원';
        $lines[] = freight_region_label($via) . ' → ' . freight_region_label($dest) . ' 구간 운임 ' . number_format($fares[1]) . '원';
        $rows  = [['name' => freight_region_label($origin) . ' → ' . freight_region_label($via), 'amount' => $fares[0]],
                  ['name' => freight_region_label($via) . ' → ' . freight_region_label($dest), 'amount' => $fares[1]]];
        $total = $fares[0] + $fares[1];
        $why   = ['경유지가 다른 시·군이라 구간별 운임을 더해 계산합니다.'];
    }
    if ($pk['by_len']) { $why[] = '제품 길이(' . rtrim(rtrim(number_format($lenM, 1), '0'), '.') . 'm)에 맞는 차량으로 계산합니다.'; }
    return [
        'status' => 'ok',
        'total'  => $total,
        'km'     => round(array_sum($kms), 1),
        'legs'   => $kms,
        'list'   => $list,
        'trucks' => freight_trucks_text($list),
        'by_len' => $pk['by_len'],
        'lines'  => $lines,
        'rows'   => $rows,   // 운임 내역 줄(이름·금액) — 견적 화면 업체별 표시(12-09 시안)
        'why'    => $why,
        'source' => $source,
        'dest'   => $dest,
        'via'    => $via,
    ];
}

/** 받침에 맞는 '은/는' */
function freight_josa(string $w): string
{
    $ch = mb_substr($w, -1);
    $c  = mb_ord($ch);
    return ($c >= 0xAC00 && $c <= 0xD7A3 && ($c - 0xAC00) % 28) ? '은' : '는';
}

/**
 * spec '중량' 값 → 단위중량(kg). 천단위 쉼표 허용('2,640kg' → 2640.0).
 * kg 표기가 없거나 0 이하이면 0.0(중량 정보 없음).
 */
function freight_unit_kg(string $weight): float
{
    if (!preg_match('/([0-9][0-9,]*(?:\.[0-9]+)?)\s*kg/i', $weight, $m)) {
        return 0.0;
    }
    $kg = (float) str_replace(',', '', $m[1]);
    return $kg > 0 ? $kg : 0.0;
}

/**
 * 견적(여러 품목) 예상 운반비. 상품별 운임을 더하지 않고 출하지별 총중량으로 1회 배차해 산출.
 * 중량 없는 품목은 운임에서 빼고(missing 개수로 알림 — 12-07 결정) 나머지로 계산. 모두 없으면 missing_weight.
 *
 * @param list<array{unit_kg:float,qty:int,origin:string,len_m?:float}> $lines
 * @param string $dest 지역 키('경기 수원') 또는 시·도('경기' → 시·도청 소재지)
 * @return array status: ok | missing_weight(중량 있는 품목 없음) | negotiate(배편·400km 초과·10m 넘는 제품 — msg) | invalid
 *   ok: freight, total_kg, km, trucks(텍스트), lines, why, source, origins, missing, dest, via
 */
function freight_estimate_lines(array $lines, string $dest, ?string $via = null): array
{
    $destKey = freight_region_key($dest);
    if (!$lines || $destKey === null) {
        return ['status' => 'invalid'];
    }
    $missing = 0; $kgByOrigin = []; $lenByOrigin = []; $fromByGroup = [];
    foreach ($lines as $l) {
        if (!empty($l['ask'])) {
            $n = (string) $l['ask'];
            return ['status' => 'negotiate', 'reason' => 'item', 'msg' => $n . freight_josa($n) . ' 운반비를 따로 안내해 드립니다.', 'missing' => 0];
        }
    }
    foreach ($lines as $l) {
        $kg = (float) $l['unit_kg'] * (int) $l['qty'];
        if ($kg <= 0) { $missing++; continue; }
        // 업체가 다르면 출발지가 같아도 차를 따로 보냄(업체별 계산 후 합산 — 12-09)
        $origin = (string) $l['origin'];
        $group  = isset($l['group']) && $l['group'] !== '' ? (string) $l['group'] : $origin;
        $fromByGroup[$group] = $origin;
        $kgByOrigin[$group]  = ($kgByOrigin[$group] ?? 0.0) + $kg;
        $lenByOrigin[$group] = max($lenByOrigin[$group] ?? 0.0, (float) ($l['len_m'] ?? 0));
    }
    if (!$kgByOrigin) {
        return ['status' => 'missing_weight', 'missing' => $missing];
    }
    $total = 0; $totalKg = 0.0; $maxKm = 0.0; $trucks = []; $qLines = []; $why = []; $source = 'tmap'; $byLen = false; $parts = [];
    foreach ($kgByOrigin as $group => $kg) {
        $origin = $fromByGroup[$group];
        $from = FREIGHT_ORIGIN_REGION[$origin] ?? freight_region_key((string) $origin);
        if ($from === null) { return ['status' => 'invalid']; }
        $q = freight_quote($from, $destKey, $via, $kg, $lenByOrigin[$group]);
        if ($q['status'] !== 'ok') { return $q + ['missing' => $missing]; }
        $lenNote = $q['by_len'] ? (string) (array_values(array_filter($q['why'], fn($w) => str_starts_with((string) $w, '제품 길이(')))[0] ?? '') : '';
        $parts[] = ['group' => (string) $group, 'from' => $from, 'freight' => $q['total'], 'km' => $q['km'], 'trucks' => $q['trucks'], 'kg' => $kg, 'rows' => $q['rows'], 'len_note' => $lenNote];
        $total  += $q['total'];
        $totalKg += $kg;
        $maxKm   = max($maxKm, (float) $q['km']);
        $trucks[] = $q['trucks'];
        $qLines  = array_merge($qLines, $q['lines']);
        $why     = array_merge($why, $q['why']);
        $byLen   = $byLen || $q['by_len'];
        if ($q['source'] !== 'tmap') { $source = 'table'; }
    }
    return [
        'status'   => 'ok',
        'freight'  => $total, // 부가세 별도·지게차 상하차·편도 기준 예상
        'total_kg' => $totalKg,
        'km'       => $maxKm,
        'trucks'   => implode(' + ', $trucks),
        'by_len'   => $byLen,
        'lines'    => $qLines,
        'why'      => array_values(array_unique($why)),
        'source'   => $source,
        'origins'  => array_values(array_unique(array_values($fromByGroup))),
        'parts'    => $parts, // 출발지(업체)별 운임 — 여러 업체면 줄마다
        'missing'  => $missing,
        'dest'     => $destKey,
        'via'      => $via !== null && trim($via) !== '' ? freight_region_key($via) : null,
    ];
}

// 시도 정식·흔한 이름 → 시·도 키(freight_sido_list) (상담에서 고객이 말한 배송 지역 해석용)
const FREIGHT_SIDO_ALIASES = [
    '서울특별시' => '서울', '서울시' => '서울',
    '부산광역시' => '부산', '부산시' => '부산',
    '대구광역시' => '대구', '대구시' => '대구',
    '인천광역시' => '인천', '인천시' => '인천',
    '광주광역시' => '광주',   // '광주시'는 경기 광주시와 헷갈려 받지 않음
    '대전광역시' => '대전', '대전시' => '대전',
    '울산광역시' => '울산', '울산시' => '울산',
    '세종특별자치시' => '세종', '세종시' => '세종',
    '경기도' => '경기',
    '강원도' => '강원', '강원특별자치도' => '강원',
    '충청북도' => '충북', '충청남도' => '충남',
    '전라북도' => '전북', '전북특별자치도' => '전북', '전라남도' => '전남',
    '경상북도' => '경북', '경상남도' => '경남',
    '제주도' => '제주', '제주특별자치도' => '제주',
];

/**
 * 배송 지역 말 → 시·도 키(freight_sido_list). 공백 무시, 정식 이름('경기도'·'충청남도')·'시' 붙은 이름 허용.
 * 시·군·구 이름('수원')이나 모르는 이름은 null — 추측하지 않는다(호출부가 시·도를 다시 묻게).
 */
function freight_region_normalize(string $text): ?string
{
    $t = preg_replace('/\s+/u', '', $text) ?? '';
    if ($t === '') { return null; }
    if (in_array($t, freight_sido_list(), true)) { return $t; }
    return FREIGHT_SIDO_ALIASES[$t] ?? null;
}

/**
 * 길이 규칙 A(마스터님 12-04·12-08 확정 — 제안서 19장): 아래 분류는 제품 길이(dim_l)로 최소 차량을 정한다.
 * 롤 제품(그리드·부직포·PE망·야자매트)·과속방지턱(조립 전체 길이)·분기구는 대상 아님.
 */
const FREIGHT_LENGTH_CATEGORY_RE = '/이중벽관|다중벽관|HDPE|HIVG|HIVP|PVC관VN|THP|파형강관|(?:^|\s)앵글|방호벽|알루미늄트렌치/u';
const FREIGHT_LENGTH_EXCLUDE_RE  = '/분기구|이경/u';
/** 운반비를 자동 계산하지 않고 따로 안내하는 분류(12-08: PHC파일 — 5~15m, 트레일러 운송) */
const FREIGHT_ASK_CATEGORY_RE    = '/PHC/u';

/**
 * 상품 한 줄의 길이 규칙 정보.
 * @return array{len_m:float, ask:?string} len_m = 차량을 정할 길이(m, 대상 아니면 0), ask = 따로 안내할 상품 이름
 */
function freight_line_length(string $name, string $catName, ?string $midName, $dimL): array
{
    $cats = $catName . ' ' . (string) $midName;
    if (preg_match(FREIGHT_ASK_CATEGORY_RE, $cats . ' ' . $name)) {
        return ['len_m' => 0.0, 'ask' => preg_match('/PHC/u', $name) ? 'PHC파일' : $name];
    }
    $l = (float) $dimL;
    if ($l <= 0 || !preg_match(FREIGHT_LENGTH_CATEGORY_RE, $cats) || preg_match(FREIGHT_LENGTH_EXCLUDE_RE, $cats)) {
        return ['len_m' => 0.0, 'ask' => null];
    }
    return ['len_m' => $l < 100 ? $l : $l / 1000, 'ask' => null]; // 100 미만 = m, 이상 = mm 로 저장된 값
}

/**
 * 견적 품목(상품 id → 수량)의 운임 계산 줄 — 판매 중 상품의 중량(spec)·출하권역(카테고리 대/중분류). IN(...) 단일 쿼리.
 * 견적 화면 운임 API(public/api/freight-cart.php)와 AI 상담 견적 카드(app/quote_draft.php)가 같은 줄을 쓴다.
 *
 * @param  array<int,int> $qtyById [product_id => 수량]
 * @return array{lines:list<array{unit_kg:float,qty:int,origin:string}>, missing_names:list<string>, found:int}|null  조회 실패 시 null
 */
function freight_cart_lines(\PDO $pdo, array $qtyById): ?array
{
    if (!$qtyById) { return ['lines' => [], 'missing_names' => [], 'found' => 0]; }
    try {
        $ids = array_map('intval', array_keys($qtyById));
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $st  = $pdo->prepare(
            "SELECT p.id, p.name, p.spec, p.dim_l, p.external_source,
                    c.name    AS cat_name,
                    mid.name  AS mid_name,
                    root.name AS root_name
             FROM products p
             JOIN categories c         ON c.id    = p.category_id
             LEFT JOIN categories mid  ON mid.id  = c.parent_id
             LEFT JOIN categories root ON root.id = mid.parent_id
             WHERE p.id IN ({$ph}) AND p.is_active = 1"
        );
        $st->execute($ids);
        $rows = $st->fetchAll();
    } catch (\Throwable $e) {
        error_log('[freight-cart] ' . $e->getMessage());
        return null;
    }

    $lines        = [];
    $missingNames = [];
    $vo           = freight_vendor_origins($pdo);
    foreach ($rows as $p) {
        $o = freight_product_origin($p['external_source'] ?? null, $vo, $p['root_name'] ?? null, $p['mid_name'] ?? null);
        $unitKg = freight_unit_kg(parse_spec_field((string) $p['spec'])['weight']);
        if ($unitKg <= 0) { $missingNames[] = (string) $p['name']; }
        $len = freight_line_length((string) $p['name'], (string) ($p['cat_name'] ?? ''), $p['mid_name'] ?? null, $p['dim_l'] ?? null);
        $lines[] = [
            'unit_kg' => $unitKg,
            'qty'     => (int) $qtyById[(int) $p['id']],
            'origin'  => $o['key'],
            'group'   => $o['group'],
            'len_m'   => $len['len_m'],
            'ask'     => $len['ask'],
        ];
    }
    return ['lines' => $lines, 'missing_names' => $missingNames, 'found' => count($rows)];
}

/**
 * 견적 화면 품목 줄의 작은 글(시안 FreightEstAfter 12-08): 상품 id → ['kg' => 단위중량(0 = 모름), 'len' => 길이 규칙 길이(m, 대상 아니면 0)]
 * @param list<int> $ids
 * @return array<int, array{kg:float, len:float}>
 */
function freight_item_infos(?\PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$pdo || !$ids) { return []; }
    try {
        $st = $pdo->prepare(
            'SELECT p.id, p.name, p.spec, p.dim_l, c.name AS cat_name, mid.name AS mid_name
             FROM products p
             JOIN categories c        ON c.id   = p.category_id
             LEFT JOIN categories mid ON mid.id = c.parent_id
             WHERE p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll() as $p) {
            $len = freight_line_length((string) $p['name'], (string) ($p['cat_name'] ?? ''), $p['mid_name'] ?? null, $p['dim_l'] ?? null);
            $out[(int) $p['id']] = ['kg' => freight_unit_kg(parse_spec_field((string) $p['spec'])['weight']), 'len' => (float) $len['len_m']];
        }
        return $out;
    } catch (\Throwable $e) {
        error_log('[freight-item-infos] ' . $e->getMessage());
        return [];
    }
}

/** 품목 줄 작은 글: '단위중량 275kg' · '단위중량 45kg, 길이 6m' · '중량 정보 없음' */
function freight_item_info_text(array $info): string
{
    $kg  = (float) ($info['kg'] ?? 0);
    $len = (float) ($info['len'] ?? 0);
    $t   = $kg > 0 ? '단위중량 ' . rtrim(rtrim(number_format($kg, 1), '0'), '.') . 'kg' : '중량 정보 없음';
    return $len > 0 ? $t . ', 길이 ' . rtrim(rtrim(number_format($len, 1), '0'), '.') . 'm' : $t;
}

/**
 * 업체 출발지 목록(마스터님 12-09): 출처 코드 → 지역 키·화면 이름·업체명.
 * 출처 코드 = vendors.source_code, 비면 'vendor-<id>'(상품 external_source 와 같은 값 — S25).
 * 지역(출발지)이 운반비 지역 목록에 없으면 빼고(그 업체 상품은 예전 기준 경기 화성), 조회 실패면 빈 배열.
 *
 * @return array<string, array{key:string,label:string,vendor:string}>
 */
function freight_vendor_origins(?\PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null || !$pdo) { return $cache ?? []; }
    $cache = [];
    try {
        $rows = $pdo->query('SELECT id, name, source_code, region, address FROM vendors')->fetchAll();
    } catch (\Throwable $e) {
        error_log('[freight-vendor] ' . $e->getMessage());
        return $cache;
    }
    foreach ($rows as $v) {
        $key = trim((string) ($v['region'] ?? ''));
        if (!isset(FREIGHT_REGIONS[$key]) && !isset(FREIGHT_SHIP_REGIONS[$key])) { continue; }
        $code = trim((string) ($v['source_code'] ?? '')) ?: 'vendor-' . (int) $v['id'];
        $cache[$code] = ['key' => $key, 'label' => freight_origin_label((string) ($v['address'] ?? ''), $key), 'vendor' => (string) $v['name']];
    }
    return $cache;
}

/**
 * 상품 출처(products.external_source) → 출발지. 케이토목 옛 출처(dacity·빈 값)는 케이토목.
 * 업체 출발지가 없으면 예전 기준(시·도 → FREIGHT_ORIGIN_REGION, 경기 화성).
 *
 * @param array<string, array{key:string,label:string,vendor:string}> $vendorOrigins freight_vendor_origins()
 * @return array{key:string,group:string,label:string,vendor:string}
 */
function freight_product_origin(?string $externalSource, array $vendorOrigins, ?string $rootName = null, ?string $midName = null): array
{
    $src = trim((string) $externalSource);
    if ($src === '' || $src === 'dacity') { $src = 'ktomok'; }
    if (isset($vendorOrigins[$src])) {
        $v = $vendorOrigins[$src];
        return ['key' => $v['key'], 'group' => $src, 'label' => $v['label'], 'vendor' => $v['vendor']];
    }
    $sido = freight_origin_sido($rootName, $midName);
    $key  = FREIGHT_ORIGIN_REGION[$sido] ?? FREIGHT_FALLBACK_ORIGIN_KEY;
    return ['key' => $key, 'group' => $src, 'label' => freight_origin_label('', $key), 'vendor' => ''];
}

/**
 * 화면의 출발지 글자: 주소 앞부분의 시·도 + 시·군·구(예: '경기도 평택시 청북읍 …' → '경기도 평택시',
 * '경기도 수원시 권선구 …' → '경기도 수원시 권선구'). 주소가 없거나 읽지 못하면 지역 이름('경기 화성').
 */
function freight_origin_label(string $address, string $regionKey): string
{
    $tok = preg_split('/\s+/u', trim($address)) ?: [];
    $out = [];
    if ($tok && $tok[0] !== '' && preg_match('/^(서울|부산|대구|인천|광주|대전|울산|세종|경기|강원|충청|충북|충남|전라|전북|전남|경상|경북|경남|제주)/u', $tok[0])) {
        $out[] = $tok[0];
        for ($i = 1; $i < count($tok) && $i <= 3; $i++) {
            if (!preg_match('/(시|군|구)$/u', $tok[$i])) { break; }
            $out[] = $tok[$i];
        }
    }
    if (count($out) >= 2) { return implode(' ', $out); }
    return freight_region_label($regionKey);
}

/**
 * 화면용 출발지 줄: 출발지(업체)별 운임 parts → [['label','vendor','freight','trucks','km']].
 * 업체가 한 곳이면 줄 하나, 여러 곳이면 줄마다(12-09).
 */
function freight_parts_view(array $parts, array $vendorOrigins): array
{
    $out = [];
    foreach ($parts as $pt) {
        $v = $vendorOrigins[$pt['group']] ?? null;
        $out[] = [
            'label'   => $v['label'] ?? freight_origin_label('', (string) $pt['from']),
            'vendor'  => $v['vendor'] ?? '',
            'from'    => freight_region_label((string) $pt['from']),   // 경로 줄의 출발 지역 이름('경기 평택')
            'freight' => (int) $pt['freight'],
            'trucks'  => (string) $pt['trucks'],
            'km'      => $pt['km'],
            'kg'      => (float) ($pt['kg'] ?? 0),
            'rows'    => array_map(fn($r) => ['name' => (string) $r['name'], 'amount' => (int) $r['amount']], $pt['rows'] ?? []),
            'len_note' => (string) ($pt['len_note'] ?? ''),   // 길이에 맞춘 차량이면 '제품 길이(6m)에 맞는 차량으로 계산합니다.' — 빠른 상담 ⓘ 말풍선(12-10)
        ];
    }
    return $out;
}

/** 상품 id 목록의 출발지 글자(업체 순서대로, 같은 업체는 한 번) — 견적 화면 처음 그릴 때 */
function freight_origin_labels_for_ids(?\PDO $pdo, array $ids): array
{
    return array_map(fn($v) => $v['label'], freight_origin_views_for_ids($pdo, $ids));
}

/**
 * 상품 id 목록의 출발지(업체 순서대로, 같은 업체는 한 번): [['label' => '경기도 평택시', 'vendor' => '상용콘크리트'], …]
 * 빠른 상담 견적 목록의 '출발지' 한 줄(마스터님 12-10 — '경기도 평택시(상용콘크리트), 경기 화성시(동아산업)')
 */
function freight_origin_views_for_ids(?\PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$pdo || !$ids) { return []; }
    try {
        $st = $pdo->prepare('SELECT id, external_source FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $rows = $st->fetchAll();
    } catch (\Throwable $e) {
        return [];
    }
    $vo = freight_vendor_origins($pdo); $out = [];
    foreach ($rows as $r) {
        $o = freight_product_origin($r['external_source'] ?? null, $vo);
        $out[$o['group']] = ['label' => $o['label'], 'vendor' => $o['vendor']];
    }
    return array_values($out);
}
