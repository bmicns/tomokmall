<?php
declare(strict_types=1);
/**
 * 발주서·송장(마스터님 12-11 B안, 12-15 개발 시작)
 *  - 견적 1건의 품목을 납품업체(상품 출처 → vendors)별로 묶어, 업체마다 발주서 1장·송장 1장
 *  - 작성 시점 품명·규격·수량·업체 정보를 새 표에 복사해 둔다(database/20261215_po_shipment.sql)
 *  - 발주는 견적 '완료'(APPROVED — 결제 완료 또는 직원 완료 처리) 뒤에만
 *  - 새 가격 칸(매입 단가·발주 금액·확정 운송비)은 새 표에만(P0-4-2). 기존 가격 칸·계산은 읽지도 바꾸지도 않는다
 */

require_once __DIR__ . '/freight.php';

const POS_VAT_RATE = 0.1;

/** 새 표 5개가 있는지(없으면 화면에서 발주서·송장 칸을 숨김) */
function pos_schema_ready(): bool
{
    static $ok = null;
    if ($ok !== null) { return $ok; }
    try {
        $n = (int) db()->query(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME IN ('carriers','purchase_orders','purchase_order_items','shipments','doc_send_logs')"
        )->fetchColumn();
        $ok = $n === 5;
    } catch (\Throwable $e) {
        error_log('[po] schema check: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** 발주서·송장을 쓸 수 있는 견적 상태 */
function pos_estimate_open(array $estimate): bool
{
    return ($estimate['status'] ?? '') === 'APPROVED';
}

/** 화면용 금액 글자 */
function pos_won(int|float $n): string
{
    return number_format((int) $n) . '원';
}

/** 부가세(원 단위 반올림) */
function pos_vat(int $supply): int
{
    return (int) round($supply * POS_VAT_RATE);
}

/** 'Y-m-d\TH:i' 또는 'Y-m-d H:i' → DB DATETIME, 비거나 틀리면 null */
function pos_dt(mixed $v): ?string
{
    $s = trim((string) $v);
    if ($s === '') { return null; }
    $s = str_replace('T', ' ', $s);
    $d = \DateTime::createFromFormat('Y-m-d H:i', substr($s, 0, 16));
    return $d ? $d->format('Y-m-d H:i:00') : null;
}

/** DB DATETIME → 화면 '2026.12.14 09:00', 입력칸 '2026-12-14T09:00' */
function pos_dt_show(?string $v): string
{
    if (!$v) { return '-'; }
    $t = strtotime($v);
    return $t ? date('Y.m.d H:i', $t) : '-';
}
function pos_dt_input(?string $v): string
{
    if (!$v) { return ''; }
    $t = strtotime($v);
    return $t ? date('Y-m-d\TH:i', $t) : '';
}

/** 글자 정리(앞뒤 공백, 최대 길이) */
function pos_str(mixed $v, int $max): string
{
    return mb_substr(trim((string) $v), 0, $max);
}

/** 업체 목록: 출처 코드(vendors.source_code, 비면 vendor-<id>) → 업체 행 */
function pos_vendors_by_code(): array
{
    $out = [];
    $hasCode = true;
    try {
        $rows = db()->query('SELECT id, name, source_code, contact, phone, fax, region, address FROM vendors')->fetchAll();
    } catch (\Throwable $e) {
        $hasCode = false;
        $rows = db()->query('SELECT id, name, contact, phone, fax, region, address FROM vendors')->fetchAll();
    }
    foreach ($rows as $v) {
        $code = $hasCode ? trim((string) ($v['source_code'] ?? '')) : '';
        $out[$code !== '' ? $code : 'vendor-' . (int) $v['id']] = $v;
    }
    return $out;
}

/** 상품 출처 → 출처 코드(케이토목 옛 출처 dacity·빈 값 = ktomok, freight_product_origin 과 같은 규칙) */
function pos_source_code(?string $externalSource): string
{
    $src = trim((string) $externalSource);
    return ($src === '' || $src === 'dacity') ? 'ktomok' : $src;
}

/** 화면 짧은 지역: '경기도 평택시 청북읍 …' → '경기 평택시' */
function pos_short_place(string $address): string
{
    $tok = preg_split('/\s+/u', trim($address)) ?: [];
    if (count($tok) < 2) { return $address !== '' ? $address : '-'; }
    $sido = preg_replace('/(특별자치도|특별자치시|특별시|광역시|도)$/u', '', $tok[0]);
    $map = ['충청북' => '충북', '충청남' => '충남', '전라북' => '전북', '전라남' => '전남', '경상북' => '경북', '경상남' => '경남'];
    $sido = $map[$sido] ?? $sido;
    return $sido . ' ' . $tok[1];
}

/**
 * 견적 품목을 납품업체별로 묶는다(발주서·송장 행 = 묶음 하나).
 * @return list<array{key:string,vendor:?array,items:list<array>,qty:int,kg:int,po:?array,ship:?array}>
 */
function pos_estimate_groups(int $estimateId): array
{
    $st = db()->prepare(
        'SELECT ei.id, ei.product_id, ei.quantity, ei.weight_kg AS line_kg,
                p.name, p.spec, p.unit, p.external_source
         FROM estimate_items ei JOIN products p ON p.id = ei.product_id
         WHERE ei.estimate_id = :id ORDER BY ei.id'
    );
    $st->execute(['id' => $estimateId]);
    $vendors = pos_vendors_by_code();
    $groups = [];
    foreach ($st->fetchAll() as $r) {
        $code = pos_source_code($r['external_source'] ?? null);
        $v = $vendors[$code] ?? null;
        $key = $v ? 'v' . (int) $v['id'] : 'x-' . $code;
        $qty = (int) $r['quantity'];
        // 무게: 직원이 견적 화면에 적은 줄 무게, 없으면 상품 단위중량 × 수량
        // 단위중량·규격·단위는 다른 화면과 같은 방식(parse_spec_field — freight_cart_lines 와 같음)
        $sf = parse_spec_field((string) ($r['spec'] ?? ''));
        $kg = (int) $r['line_kg'] > 0 ? (int) $r['line_kg'] : (int) round(freight_unit_kg($sf['weight']) * $qty);
        $groups[$key] ??= ['key' => $key, 'vendor' => $v, 'items' => [], 'qty' => 0, 'kg' => 0, 'po' => null, 'ship' => null];
        $groups[$key]['items'][] = [
            'estimate_item_id' => (int) $r['id'], 'product_id' => (int) $r['product_id'],
            'name' => (string) $r['name'], 'spec' => spec_size_label((string) ($r['spec'] ?? '')) ?: (string) ($r['spec'] ?? ''),
            'unit' => unit_display_label($sf['unit'] !== '' ? $sf['unit'] : (string) ($r['unit'] ?? '')) ?: '개',
            'qty' => $qty, 'kg' => $kg,
        ];
        $groups[$key]['qty'] += $qty;
        $groups[$key]['kg']  += $kg;
    }
    if (pos_schema_ready()) {
        foreach (pos_docs_for_estimate($estimateId) as $vid => $docs) {
            if (isset($groups['v' . $vid])) {
                $groups['v' . $vid]['po']   = $docs['po'];
                $groups['v' . $vid]['ship'] = $docs['ship'];
            }
        }
    }
    return array_values($groups);
}

/** 견적의 발주서·송장(취소 제외) → 업체 id 별 */
function pos_docs_for_estimate(int $estimateId): array
{
    $out = [];
    $st = db()->prepare("SELECT * FROM purchase_orders WHERE estimate_id = :id AND status <> 'CANCELED' ORDER BY id");
    $st->execute(['id' => $estimateId]);
    foreach ($st->fetchAll() as $po) {
        $it = db()->prepare('SELECT * FROM purchase_order_items WHERE purchase_order_id = :id ORDER BY sort_order, id');
        $it->execute(['id' => $po['id']]);
        $po['items'] = $it->fetchAll();
        $out[(int) $po['vendor_id']]['po'] = $po;
        $out[(int) $po['vendor_id']]['ship'] ??= null;
    }
    $st = db()->prepare("SELECT * FROM shipments WHERE estimate_id = :id AND status <> 'CANCELED' ORDER BY id");
    $st->execute(['id' => $estimateId]);
    foreach ($st->fetchAll() as $sh) {
        $sh['vehicles'] = json_decode((string) ($sh['vehicles'] ?? ''), true) ?: [];
        $out[(int) $sh['vendor_id']]['ship'] = $sh;
        $out[(int) $sh['vendor_id']]['po'] ??= null;
    }
    return $out;
}

/** 다음 문서 번호: 오늘 날짜-순번(표 전체에서 날짜별) */
function pos_next_no(string $table, string $col): string
{
    $day = date('Ymd');
    $st = db()->prepare("SELECT {$col} FROM {$table} WHERE {$col} LIKE :p");
    $st->execute(['p' => $day . '-%']);
    $max = 0;
    foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $no) {
        $max = max($max, (int) substr((string) $no, 9));
    }
    return $day . '-' . ($max + 1);
}

/** 예상 차량(작성 전 표시·송장 기본값): 총중량 → [['type'=>'3.5톤','count'=>1]] */
function pos_guess_vehicles(int $kg): array
{
    $pick = freight_pick_trucks((float) $kg);
    if (!$pick || !$pick['list']) { return [['type' => '1톤', 'count' => 1]]; }
    return array_map(fn($x) => ['type' => FREIGHT_TRUCKS[$x['i']]['name'], 'count' => (int) $x['count']], $pick['list']);
}

/** 차량 목록 → '3.5톤 1대, 1톤 1대' */
function pos_vehicles_text(array $vehicles): string
{
    $t = [];
    foreach ($vehicles as $v) {
        $t[] = ($v['type'] ?? '') . ' ' . max(1, (int) ($v['count'] ?? 1)) . '대';
    }
    return $t ? implode(', ', $t) : '-';
}

/** 차종 이름 목록(송장 작성 창 선택지) */
function pos_vehicle_types(): array
{
    return array_map(fn($t) => $t['name'], FREIGHT_TRUCKS);
}

/** 상차·하차 방법 목록(12-15 마스터님) — 목록에서만 고름('미정' = 빈 값, 직접 입력 없음) */
const POS_HANDLING_METHODS = ['지게차', '카고크레인', '수작업'];
/** 장비 준비 주체 — '미정'은 문서에 괄호를 붙이지 않음 */
const POS_HANDLING_EQUIP = ['미정', '납품업체 준비', '현장 준비', '당사 수배', '운송업체 수배'];

/**
 * 상차·하차 방법 칸 값 만들기: 방법 + 장비 준비 → '지게차 (납품업체 준비)'. 방법이 비면 null(배송의뢰서에 줄 없음)
 */
function pos_handling_value(string $method, string $equip): ?string
{
    $m = trim($method);
    if (!in_array($m, POS_HANDLING_METHODS, true)) { return null; }
    $e = in_array($equip, POS_HANDLING_EQUIP, true) ? $equip : '미정';
    return $e === '미정' ? $m : $m . ' (' . $e . ')';
}

/** 저장된 값을 [방법, 장비 준비] 로 나눔(작성 창 다시 열 때) */
function pos_handling_split(?string $v): array
{
    $v = trim((string) $v);
    if ($v === '') { return ['', '미정']; }
    foreach (POS_HANDLING_EQUIP as $e) {
        $suf = ' (' . $e . ')';
        if ($e !== '미정' && str_ends_with($v, $suf)) { return [mb_substr($v, 0, mb_strlen($v) - mb_strlen($suf)), $e]; }
    }
    return [$v, '미정'];
}

/** 견적 + 묶음 하나를 찾는다(저장 전 확인). 없으면 예외 메시지 */
function pos_find_group(array $estimate, int $vendorId): array
{
    foreach (pos_estimate_groups((int) $estimate['id']) as $g) {
        if ($g['vendor'] && (int) $g['vendor']['id'] === $vendorId) { return $g; }
    }
    throw new \InvalidArgumentException('이 견적에 해당 납품업체 품목이 없습니다.');
}

/**
 * 발주서 저장(새로 쓰기·수정). 금액은 서버에서 다시 계산한다.
 * @param array{out_at?:string,delivery_at?:string,memo?:string,prices?:array<int|string,mixed>} $in
 */
function pos_save_po(array $estimate, int $vendorId, array $in, int $userId): array
{
    if (!pos_estimate_open($estimate)) { throw new \InvalidArgumentException('견적이 완료된 뒤에 발주서를 작성할 수 있습니다.'); }
    $g = pos_find_group($estimate, $vendorId);
    $v = $g['vendor'];
    $prices = is_array($in['prices'] ?? null) ? $in['prices'] : [];
    $lines = [];
    $supply = 0;
    foreach ($g['items'] as $i => $it) {
        $raw = $prices[$it['estimate_item_id']] ?? $prices[(string) $it['estimate_item_id']] ?? '';
        $p = (int) preg_replace('/[^0-9]/', '', (string) $raw);
        if ($p > 100000000) { throw new \InvalidArgumentException('매입 단가를 다시 확인해 주세요.'); }
        $amt = $p * $it['qty'];
        $supply += $amt;
        $lines[] = $it + ['price' => $p, 'amount' => $amt, 'sort' => $i];
    }
    $vat = pos_vat($supply);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $cur = $g['po'];
        $vals = [
            'vn' => (string) $v['name'], 'vc' => $v['contact'] ?: null, 'vp' => $v['phone'] ?: null, 'vf' => $v['fax'] ?: null,
            'oa' => pos_dt($in['out_at'] ?? ''), 'da' => pos_dt($in['delivery_at'] ?? ''),
            'pl' => pos_str($estimate['site_address'] ?? '', 255) ?: null,
            'mm' => pos_str($in['memo'] ?? '', 2000) ?: null, 'sa' => $supply, 'va' => $vat,
        ];
        if ($cur) {
            $poId = (int) $cur['id'];
            // 고치면 다시 보내야 하므로 '작성 완료'로 돌린다(전송 기록은 남김)
            $pdo->prepare(
                "UPDATE purchase_orders SET vendor_name=:vn, vendor_contact=:vc, vendor_phone=:vp, vendor_fax=:vf,
                 out_requested_at=:oa, delivery_at=:da, delivery_place=:pl, request_memo=:mm,
                 supply_amount=:sa, vat_amount=:va, status='WRITTEN' WHERE id=:id"
            )->execute($vals + ['id' => $poId]);
            $pdo->prepare('DELETE FROM purchase_order_items WHERE purchase_order_id = :id')->execute(['id' => $poId]);
        } else {
            $pdo->prepare(
                "INSERT INTO purchase_orders (po_no, estimate_id, vendor_id, vendor_name, vendor_contact, vendor_phone, vendor_fax,
                 out_requested_at, delivery_at, delivery_place, request_memo, supply_amount, vat_amount, status, created_by)
                 VALUES (:no, :eid, :vid, :vn, :vc, :vp, :vf, :oa, :da, :pl, :mm, :sa, :va, 'WRITTEN', :uid)"
            )->execute($vals + ['no' => pos_next_no('purchase_orders', 'po_no'), 'eid' => (int) $estimate['id'], 'vid' => $vendorId, 'uid' => $userId ?: null]);
            $poId = (int) $pdo->lastInsertId();
        }
        $ins = $pdo->prepare(
            'INSERT INTO purchase_order_items (purchase_order_id, estimate_item_id, product_id, product_name, spec, unit, quantity, purchase_unit_price, line_amount, sort_order)
             VALUES (:po, :ei, :pid, :nm, :sp, :un, :q, :pr, :am, :so)'
        );
        foreach ($lines as $l) {
            $ins->execute(['po' => $poId, 'ei' => $l['estimate_item_id'], 'pid' => $l['product_id'], 'nm' => mb_substr($l['name'], 0, 255),
                'sp' => mb_substr($l['spec'], 0, 255) ?: null, 'un' => mb_substr($l['unit'], 0, 20), 'q' => $l['qty'],
                'pr' => $l['price'], 'am' => $l['amount'], 'so' => $l['sort']]);
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['id' => $poId, 'supply' => $supply, 'vat' => $vat];
}

/**
 * 송장 저장(새로 쓰기·수정).
 * @param array{carrier_id?:mixed,unload_address?:string,load_at?:string,unload_at?:string,vehicles?:array,fee?:mixed,memo?:string,load_method?:string,load_equip?:string,unload_method?:string,unload_equip?:string} $in
 */
function pos_save_ship(array $estimate, int $vendorId, array $in, int $userId): array
{
    if (!pos_estimate_open($estimate)) { throw new \InvalidArgumentException('견적이 완료된 뒤에 송장을 작성할 수 있습니다.'); }
    $g = pos_find_group($estimate, $vendorId);
    $v = $g['vendor'];
    $cid = (int) ($in['carrier_id'] ?? 0);
    $st = db()->prepare('SELECT * FROM carriers WHERE id = :id AND is_active = 1');
    $st->execute(['id' => $cid]);
    $car = $st->fetch();
    if (!$car) { throw new \InvalidArgumentException('운송업체를 선택해 주세요.'); }
    $types = pos_vehicle_types();
    $veh = [];
    foreach ((array) ($in['vehicles'] ?? []) as $x) {
        $t = (string) ($x['type'] ?? '');
        if (!in_array($t, $types, true)) { continue; }
        $veh[] = ['type' => $t, 'count' => max(1, min(99, (int) ($x['count'] ?? 1)))];
        if (count($veh) >= 10) { break; }
    }
    if (!$veh) { throw new \InvalidArgumentException('차량을 선택해 주세요.'); }
    $fee = (int) preg_replace('/[^0-9]/', '', (string) ($in['fee'] ?? ''));
    if ($fee > 100000000) { throw new \InvalidArgumentException('확정 운송비를 다시 확인해 주세요.'); }
    $unload = pos_str($in['unload_address'] ?? '', 255) ?: pos_str($estimate['site_address'] ?? '', 255);
    $poId = $g['po'] ? (int) $g['po']['id'] : null;
    $vals = [
        'po' => $poId, 'cid' => $cid, 'cn' => (string) $car['name'], 'cc' => $car['contact'] ?: null, 'cp' => $car['phone'] ?: null, 'cf' => $car['fax'] ?: null,
        'ln' => (string) $v['name'], 'la' => $v['address'] ?: null, 'lat' => pos_dt($in['load_at'] ?? ''), 'lc' => $v['contact'] ?: null, 'lp' => $v['phone'] ?: null,
        'un' => trim((string) ($estimate['company_name'] ?? '')) !== '' ? mb_substr(trim((string) $estimate['company_name']) . ' 현장', 0, 120) : '현장',
        'ua' => $unload ?: null, 'uat' => pos_dt($in['unload_at'] ?? ''),
        'uc' => pos_str($estimate['customer_name'] ?? '', 80) ?: null, 'up' => pos_str($estimate['phone'] ?? '', 40) ?: null,
        'vh' => json_encode($veh, JSON_UNESCAPED_UNICODE), 'kg' => $g['kg'], 'fee' => $fee,
        'mm' => pos_str($in['memo'] ?? '', 2000) ?: null,
        'lm' => pos_handling_value((string) ($in['load_method'] ?? ''), (string) ($in['load_equip'] ?? '')),
        'um' => pos_handling_value((string) ($in['unload_method'] ?? ''), (string) ($in['unload_equip'] ?? '')),
    ];
    $pdo = db();
    if ($g['ship']) {
        $id = (int) $g['ship']['id'];
        $pdo->prepare(
            "UPDATE shipments SET purchase_order_id=:po, carrier_id=:cid, carrier_name=:cn, carrier_contact=:cc, carrier_phone=:cp, carrier_fax=:cf,
             load_name=:ln, load_address=:la, load_at=:lat, load_contact=:lc, load_phone=:lp,
             unload_name=:un, unload_address=:ua, unload_at=:uat, unload_contact=:uc, unload_phone=:up,
             vehicles=:vh, total_weight_kg=:kg, confirmed_freight=:fee, load_method=:lm, unload_method=:um, request_memo=:mm, status='WRITTEN' WHERE id=:id"
        )->execute($vals + ['id' => $id]);
    } else {
        $pdo->prepare(
            "INSERT INTO shipments (ship_no, estimate_id, purchase_order_id, vendor_id, carrier_id, carrier_name, carrier_contact, carrier_phone, carrier_fax,
             load_name, load_address, load_at, load_contact, load_phone, unload_name, unload_address, unload_at, unload_contact, unload_phone,
             vehicles, total_weight_kg, confirmed_freight, load_method, unload_method, request_memo, status, created_by)
             VALUES (:no, :eid, :po, :vid, :cid, :cn, :cc, :cp, :cf, :ln, :la, :lat, :lc, :lp, :un, :ua, :uat, :uc, :up, :vh, :kg, :fee, :lm, :um, :mm, 'WRITTEN', :uid)"
        )->execute($vals + ['no' => pos_next_no('shipments', 'ship_no'), 'eid' => (int) $estimate['id'], 'vid' => $vendorId, 'uid' => $userId ?: null]);
        $id = (int) $pdo->lastInsertId();
    }
    return ['id' => $id];
}

/** 운송업체 목록(사용 중만 또는 전체) */
function pos_carriers(bool $activeOnly = true): array
{
    if (!pos_schema_ready()) { return []; }
    $sql = 'SELECT * FROM carriers' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY is_active DESC, name';
    return db()->query($sql)->fetchAll();
}

/** 문서 1장 읽기(인쇄·팩스용): 'PO' | 'SHIP' */
function pos_load_doc(string $type, int $id): ?array
{
    if ($type === 'PO') {
        $st = db()->prepare('SELECT * FROM purchase_orders WHERE id = :id');
        $st->execute(['id' => $id]);
        $d = $st->fetch();
        if (!$d) { return null; }
        $it = db()->prepare('SELECT * FROM purchase_order_items WHERE purchase_order_id = :id ORDER BY sort_order, id');
        $it->execute(['id' => $id]);
        $d['items'] = $it->fetchAll();
    } else {
        $st = db()->prepare('SELECT * FROM shipments WHERE id = :id');
        $st->execute(['id' => $id]);
        $d = $st->fetch();
        if (!$d) { return null; }
        $d['vehicles'] = json_decode((string) ($d['vehicles'] ?? ''), true) ?: [];
        // 운송 품목 = 같은 견적·같은 업체 품목(작성 시점 발주 품목이 있으면 그것)
        $items = [];
        if ($d['purchase_order_id']) {
            $it = db()->prepare('SELECT product_name AS name, spec, unit, quantity AS qty, estimate_item_id FROM purchase_order_items WHERE purchase_order_id = :id ORDER BY sort_order, id');
            $it->execute(['id' => $d['purchase_order_id']]);
            $items = $it->fetchAll();
        }
        $kgById = [];
        foreach (pos_estimate_groups((int) $d['estimate_id']) as $g) {
            if ($g['vendor'] && (int) $g['vendor']['id'] === (int) $d['vendor_id']) {
                foreach ($g['items'] as $x) { $kgById[$x['estimate_item_id']] = $x; }
            }
        }
        if (!$items) {
            foreach ($kgById as $x) { $items[] = ['name' => $x['name'], 'spec' => $x['spec'], 'unit' => $x['unit'], 'qty' => $x['qty'], 'estimate_item_id' => $x['estimate_item_id']]; }
        }
        foreach ($items as &$x) { $x['kg'] = $kgById[(int) ($x['estimate_item_id'] ?? 0)]['kg'] ?? 0; }
        unset($x);
        $d['items'] = $items;
    }
    $e = db()->prepare('SELECT id, customer_name, company_name, phone, email, site_address FROM estimates WHERE id = :id');
    $e->execute(['id' => $d['estimate_id']]);
    $d['estimate'] = $e->fetch() ?: [];
    return $d;
}

/** 전송 기록(최근 순) */
/** 마지막 전송 결과(REQUESTED·SUCCESS·FAIL) — 전송 기록이 없으면 null */
function pos_last_send_result(string $type, int $id): ?string
{
    $st = db()->prepare('SELECT result FROM doc_send_logs WHERE doc_type = :t AND doc_id = :id ORDER BY id DESC LIMIT 1');
    $st->execute(['t' => $type, 'id' => $id]);
    $r = $st->fetchColumn();
    return $r === false ? null : (string) $r;
}

/** 표 '진행' 글자: 작성 전 / 작성 완료 / 전송 중 / 전송 완료 / 전송 실패(마지막 전송 결과 기준) */
function pos_progress_text(?array $doc, ?string $lastResult): string
{
    if (!$doc) { return '작성 전'; }
    if (($doc['status'] ?? '') !== 'SENT') { return '작성 완료'; }
    return match ($lastResult) {
        'REQUESTED' => '전송 중',
        'FAIL'      => '전송 실패',
        default     => '전송 완료',
    };
}

function pos_send_logs(string $type, int $id): array
{
    $st = db()->prepare('SELECT * FROM doc_send_logs WHERE doc_type = :t AND doc_id = :id ORDER BY id DESC');
    $st->execute(['t' => $type, 'id' => $id]);
    return $st->fetchAll();
}
