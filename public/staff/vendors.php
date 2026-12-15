<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/auth.php';
require __DIR__ . '/../../app/staff_layout.php';
require __DIR__ . '/../../app/po_shipment.php';

require_staff();

// ── 파라미터 ────────────────────────────────────────────────────
$catId = (int)($_GET['cat'] ?? 0);
$q     = trim($_GET['q'] ?? '');
$view  = in_array($_GET['view'] ?? '', ['products', 'vendors', 'carriers'], true) ? $_GET['view'] : 'products';
$stTab = in_array($_GET['st'] ?? '', ['active', 'inactive', 'all'], true) ? $_GET['st'] : 'all';   // 납품업체·운송업체 상태 칩(기본 전체 — 12-15 시안)

// ── 카테고리 목록 (루트만) ──────────────────────────────────────
$rootCats = db()->query(
    'SELECT id, name FROM categories WHERE is_active=1 AND parent_id IS NULL ORDER BY sort_order, id'
)->fetchAll();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES);

// ── view=products: 품목별 업체 목록 ───────────────────────────
$productRows = [];
if ($view === 'products') {
    // 업체 연결로 만든 업체 상품 줄(출처ID link-…)은 품목이 아님 — 원래 상품에서 관리(app/vendors.php)
    $where  = ['p.is_active=1', "(p.external_id IS NULL OR p.external_id NOT LIKE 'link-%')"];
    $params = [];
    if ($catId) {
        $where[]        = '(p.category_id=:cid OR c.parent_id=:cid2)';
        $params['cid']  = $catId;
        $params['cid2'] = $catId;
    }
    if ($q !== '') {
        $where[]     = '(p.name LIKE :q OR p.spec LIKE :q2)';
        $params['q'] = $params['q2'] = "%{$q}%";
    }
    $w = 'WHERE ' . implode(' AND ', $where);

    $st = db()->prepare(
        "SELECT p.id, p.name, p.spec, p.brand, p.price_b2b,
                c.name AS cat_name,
                (SELECT COUNT(*) FROM product_vendors pv JOIN vendors v ON v.id=pv.vendor_id
                 WHERE pv.product_id=p.id AND v.is_active=1) AS vendor_cnt,
                (SELECT COUNT(*) FROM product_vendors pv JOIN vendors v ON v.id=pv.vendor_id
                 WHERE pv.product_id=p.id AND v.is_active=0) AS vendor_off_cnt,
                (SELECT v.name FROM product_vendors pv JOIN vendors v ON v.id=pv.vendor_id
                 WHERE pv.product_id=p.id AND pv.is_primary=1 LIMIT 1) AS primary_vendor,
                (SELECT v.is_active FROM product_vendors pv JOIN vendors v ON v.id=pv.vendor_id
                 WHERE pv.product_id=p.id AND pv.is_primary=1 LIMIT 1) AS primary_active
         FROM products p JOIN categories c ON c.id=p.category_id
         {$w}
         ORDER BY c.sort_order, c.id, p.id
         LIMIT 300"
    );
    $st->execute($params);
    $productRows = $st->fetchAll();
}

// ── view=vendors: 업체 목록 ────────────────────────────────────
$vendorRows = [];
$stCounts   = ['active' => 0, 'inactive' => 0, 'all' => 0];
if ($view === 'vendors') {
    foreach (db()->query('SELECT is_active, COUNT(*) AS n FROM vendors GROUP BY is_active') as $r) {
        $stCounts[(int)$r['is_active'] === 1 ? 'active' : 'inactive'] = (int)$r['n'];
    }
    $stCounts['all'] = $stCounts['active'] + $stCounts['inactive'];
    $where  = $stTab === 'all' ? ['1=1'] : ['v.is_active=' . ($stTab === 'active' ? 1 : 0)];
    $params = [];
    if ($q !== '') {
        $where[]     = '(v.name LIKE :q OR v.contact LIKE :q2 OR v.region LIKE :q3 OR v.phone LIKE :q4)';
        $params['q'] = $params['q2'] = $params['q3'] = $params['q4'] = "%{$q}%";
    }
    $w = 'WHERE ' . implode(' AND ', $where);
    $st = db()->prepare(
        "SELECT v.*,
                (SELECT COUNT(*) FROM product_vendors pv WHERE pv.vendor_id=v.id) AS product_cnt
         FROM vendors v {$w}
         ORDER BY v.id DESC"
    );
    $st->execute($params);
    $vendorRows = $st->fetchAll();
}

// ── view=carriers: 운송업체(송장 받는 곳, 12-15) ─────────────────
$carrierRows = [];
$carrierReady = pos_schema_ready();
$carrierCounts = ['active' => 0, 'inactive' => 0, 'all' => 0];
if ($view === 'carriers' && $carrierReady) {
    $carrierRows = pos_carriers(false);
    foreach ($carrierRows as $c) { $carrierCounts[(int) $c['is_active'] === 1 ? 'active' : 'inactive']++; }
    $carrierCounts['all'] = count($carrierRows);
    if ($stTab !== 'all') {
        $carrierRows = array_values(array_filter($carrierRows, fn($c) => (int) $c['is_active'] === ($stTab === 'active' ? 1 : 0)));
    }
    if ($q !== '') {
        $carrierRows = array_values(array_filter($carrierRows, fn($c) => mb_stripos($c['name'] . ' ' . $c['contact'] . ' ' . $c['phone'], $q) !== false));
    }
}

render_staff_header('업체 정보', 'vendors');
?>
<style>
.view-toggle{display:flex;gap:0;border:1px solid #e8eaed;border-radius:4px;overflow:hidden;margin-bottom:16px;width:fit-content}
.view-btn{padding:6px 16px;font-size:12px;font-weight:600;background:#fff;color:#888;border:none;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center}
.view-btn.active{background:#003580;color:#fff}
.tag-cnt{background:#e8f0fe;color:#003580;font-size:10px;padding:1px 5px;border-radius:999px;margin-left:4px}
.vendor-chip{display:inline-block;padding:2px 7px;background:#e8f0fe;color:#003580;border-radius:4px;font-size:11px;font-weight:600}
.no-vendor{font-size:11px;color:#ccc}
.vendor-chip.off{background:#f0f0f0;color:#888}
.off-tag{display:inline-block;margin-left:4px;padding:1px 5px;border-radius:4px;font-size:10px;font-weight:600;background:#f0f0f0;color:#666}
.st-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}
.st-tab{padding:6px 14px;min-height:32px;box-sizing:border-box;border:1px solid #e8eaed;border-radius:999px;font-size:12px;font-weight:600;text-decoration:none;color:#555;background:#fff;display:inline-flex;align-items:center;gap:4px}
.st-tab.on{border-color:#003580;color:#003580;background:#e8f0fe}
.btn-sm-off{background:#fce4ec;color:#c62828}
.btn-sm-on{background:#e8f0fe;color:#003580}
#pv-add-btn:disabled{background:#c5cad3;border-color:#c5cad3;cursor:not-allowed}
.vd-warn{background:#fff8e1;border:1px solid #ffe082;color:#6d4c00;border-radius:8px;padding:8px 10px;font-size:12px;margin-bottom:10px}
.vd-list{margin:0 0 4px;padding-left:18px;font-size:13px;line-height:1.7;color:#333}
/* 업체 정보 화면(12-15 시안 '운송업체 등록(After)') — 스타일 가이드 값: 간격 2·4·8·12·16·24, 높이 32/40, 선 #E5E5E5·#DDDDDD, 모서리 4·8·999 */
.vi-head{display:flex;align-items:center;justify-content:space-between;min-height:40px;margin-bottom:16px;gap:8px;flex-wrap:wrap}
.vi-head .page-heading{margin:0;font-weight:700;line-height:1.3}
.vi .btn{height:40px;padding:0 16px;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap}
.vi .btn-secondary{background:#fff;color:#444;border:1px solid #DDDDDD}
.vi .btn-secondary:hover{background:#F5F5F5}
.vi-seg{display:inline-flex;border:1px solid #DDDDDD;border-radius:4px;overflow:hidden;margin-bottom:16px;background:#fff}
.vi-seg a{height:32px;padding:0 16px;display:inline-flex;align-items:center;border-right:1px solid #DDDDDD;font-size:12px;color:#666;text-decoration:none;background:#fff}
.vi-seg a:last-child{border-right:none}
.vi-seg a:hover{background:#F5F5F5}
.vi-seg a.on{background:#003580;color:#fff;font-weight:600}
.vi-flt{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.vi-flt a{height:32px;padding:0 12px;border:1px solid #DDDDDD;border-radius:999px;background:#fff;font-size:12px;color:#444;text-decoration:none;display:inline-flex;align-items:center;gap:4px}
.vi-flt a:hover{background:#F5F5F5}
.vi-flt a.on{border-color:#003580;color:#003580;font-weight:600}
.vi-flt em{font-style:normal;color:#888;font-weight:400}
.vi-srch{display:flex;gap:8px;align-items:center;margin-bottom:16px;flex-wrap:wrap}
.vi-srch input[type=text]{width:320px;max-width:100%;height:40px;border:1px solid #DDDDDD;border-radius:4px;padding:0 12px;font-size:13px;font-family:inherit;outline:none;background:#fff}
.vi-srch input[type=text]:focus{border-color:#003580}
.vi-srch .reset{font-size:12px;color:#888;text-decoration:none}
.vi .card{border:1px solid #DDDDDD;border-radius:8px;overflow:hidden}
.vi .card-header{height:48px;padding:0 16px;border-bottom:1px solid #E5E5E5}
.vi .card-title{font-size:13px;font-weight:700}
.vi-tb{width:100%;border-collapse:collapse;font-size:12px}
.vi-tb th{background:#f8f9fb;height:40px;padding:0 8px;text-align:left;font-weight:600;color:#555;border-bottom:1px solid #E5E5E5;white-space:nowrap}
.vi-tb td{padding:8px;height:48px;border-bottom:1px solid #E5E5E5;vertical-align:middle;line-height:1.4;color:#333}
.vi-tb tr:last-child td{border-bottom:none}
.vi-tb th:first-child,.vi-tb td:first-child{padding-left:16px}
.vi-tb th:last-child,.vi-tb td:last-child{padding-right:16px}
.vi-tb .b{font-weight:600}
.vi-tb .mut{color:#888}
.vi-tb .num{text-align:right;padding-right:32px;white-space:nowrap}
.vi-tb .sub{display:block;color:#888}
.vi-tb .inl{margin-left:4px;color:#888}
.vi-tb .tag{margin-left:8px;font-weight:400;color:#888}
.vi-tb tr.off td{color:#aaa}
.vi-tb tr.off td.b{color:#888}
.vi-tb .acts{display:flex;justify-content:flex-end;gap:8px}
.vi-tb .acts .btn{height:32px;padding:0 12px;font-size:12px;min-width:64px}
.vi .sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.vi-empty{padding:48px 16px;text-align:center;font-size:13px;color:#888}
/* 운송업체 등록·수정 창(시안 560px) */
#carrier-modal .modal-box{width:560px;padding:0}
#carrier-modal .cm-h{display:flex;justify-content:space-between;align-items:center;padding:16px 24px;border-bottom:1px solid #E5E5E5}
#carrier-modal .cm-h h3{margin:0;font-size:16px;font-weight:700;line-height:1.3}
#carrier-modal .cm-x{width:32px;height:32px;border:none;background:none;font-size:20px;color:#888;cursor:pointer;border-radius:50%}
#carrier-modal .cm-x:hover{background:#F5F5F5}
#carrier-modal .cm-b{padding:24px;display:grid;grid-template-columns:1fr 1fr;gap:16px 12px}
#carrier-modal .cm-f{display:flex;flex-direction:column;gap:8px}
#carrier-modal .cm-f.span2{grid-column:span 2}
#carrier-modal label{font-size:12px;color:#666;line-height:1}
#carrier-modal label i{font-style:normal;color:#C0392B;margin-left:2px}
#carrier-modal input,#carrier-modal textarea{height:40px;border:1px solid #DDDDDD;border-radius:4px;padding:0 12px;font-size:13px;font-family:inherit;outline:none;background:#fff;width:100%}
#carrier-modal textarea{height:64px;padding:8px 12px;resize:none;line-height:1.5}
#carrier-modal input:focus,#carrier-modal textarea:focus{border-color:#003580}
#carrier-modal input.err{border-color:#C0392B}
#carrier-modal .help,#carrier-modal .em{font-size:12px;line-height:1.4;margin-top:-4px}
#carrier-modal .help{color:#888}
#carrier-modal .em{color:#C0392B}
#carrier-modal .cm-ft{display:flex;justify-content:flex-end;gap:8px;padding:16px 24px;border-top:1px solid #E5E5E5}
#carrier-modal .cm-ft .btn{height:40px;min-width:96px}
#carrier-modal .cm-ft .btn-secondary{background:#fff;border:1px solid #DDDDDD}
.stf-toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#263238;color:#fff;padding:10px 16px;border-radius:8px;font-size:13px;z-index:9500;max-width:calc(100% - 32px);box-shadow:0 4px 12px rgba(0,0,0,.2)}
</style>

<div class="vi">
<div class="vi-head">
    <div class="page-heading">업체 정보</div>
    <?php if ($view === 'vendors'): ?>
    <button class="btn btn-primary" onclick="openVendorModal()">+ 납품업체 등록</button>
    <?php elseif ($view === 'carriers' && $carrierReady): ?>
    <button class="btn btn-primary" onclick="openCarrierModal(0)">+ 운송업체 등록</button>
    <?php endif; ?>
</div>

<!-- 보기 전환 -->
<div class="vi-seg" role="group" aria-label="보기">
    <a href="?view=products" class="<?= $view==='products'?'on':'' ?>">품목별 납품업체</a>
    <a href="?view=vendors" class="<?= $view==='vendors'?'on':'' ?>">납품업체</a>
    <a href="?view=carriers" class="<?= $view==='carriers'?'on':'' ?>">운송업체</a>
</div>

<?php if ($view === 'products'): ?>
<div class="vi-flt" role="group" aria-label="분류">
    <a href="?view=products&q=<?= $h(urlencode($q)) ?>" class="<?= !$catId ? 'on' : '' ?>">전체</a>
    <?php foreach ($rootCats as $c): ?>
    <a href="?view=products&cat=<?= (int)$c['id'] ?>&q=<?= $h(urlencode($q)) ?>" class="<?= $catId===(int)$c['id'] ? 'on' : '' ?>"><?= $h($c['name']) ?></a>
    <?php endforeach; ?>
</div>
<?php else: $cnts = $view === 'vendors' ? $stCounts : $carrierCounts; ?>
<div class="vi-flt" role="group" aria-label="상태">
    <?php foreach (['all' => '전체', 'active' => '활성', 'inactive' => '비활성'] as $k => $label): ?>
    <a href="?view=<?= $h($view) ?>&st=<?= $k ?>&q=<?= $h(urlencode($q)) ?>" class="<?= $stTab === $k ? 'on' : '' ?>" aria-pressed="<?= $stTab === $k ? 'true' : 'false' ?>"><?= $label ?> <em><?= (int)$cnts[$k] ?></em></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- 검색 -->
<form method="get" class="vi-srch">
    <input type="hidden" name="view" value="<?= $h($view) ?>">
    <?php if ($catId && $view==='products'): ?><input type="hidden" name="cat" value="<?= $catId ?>"><?php endif; ?>
    <?php if ($view!=='products'): ?><input type="hidden" name="st" value="<?= $h($stTab) ?>"><?php endif; ?>
    <input type="text" name="q" value="<?= $h($q) ?>" placeholder="<?= $view==='products' ? '품명, 규격 검색' : ($view==='carriers' ? '업체명, 담당자, 연락처 검색' : '업체명, 담당자, 지역, 연락처 검색') ?>" aria-label="검색어">
    <button type="submit" class="btn btn-secondary">검색</button>
    <?php if ($q): ?>
    <a class="reset" href="?view=<?= $h($view) ?><?= $catId && $view==='products' ? '&cat='.$catId : '' ?><?= $view!=='products' ? '&st='.$h($stTab) : '' ?>">초기화</a>
    <?php endif; ?>
</form>

<?php if ($view === 'products'): ?>
<!-- 품목별 납품업체 -->
<div class="card">
    <div class="card-header"><span class="card-title">품목별 업체 현황</span></div>
    <div style="overflow-x:auto">
    <table class="vi-tb">
        <thead>
            <tr><th style="width:140px">카테고리</th><th style="width:200px">품명</th><th>규격</th><th class="num" style="width:136px">B2B 단가</th><th style="width:200px">주거래업체</th><th style="width:96px">업체수</th><th style="width:112px"><span class="sr-only">관리</span></th></tr>
        </thead>
        <tbody>
        <?php foreach ($productRows as $row): ?>
            <tr>
                <td class="mut"><?= $h($row['cat_name']) ?></td>
                <td class="b"><?= $h($row['name']) ?></td>
                <td><?= $h($row['spec']) ?></td>
                <td class="num"><?= number_format((int)$row['price_b2b']) ?>원</td>
                <td><?php if ($row['primary_vendor']): ?><?= $h($row['primary_vendor']) ?><?php if (!(int)$row['primary_active']): ?><span class="inl">(비활성)</span><?php endif; ?><?php else: ?><span class="mut">미등록</span><?php endif; ?></td>
                <td><?= (int)$row['vendor_cnt'] ?>개<?php if ((int)$row['vendor_off_cnt']): ?><span class="sub">비활성 <?= (int)$row['vendor_off_cnt'] ?>개</span><?php endif; ?></td>
                <td><div class="acts"><button type="button" class="btn btn-secondary" onclick="openProductVendors(<?= (int)$row['id'] ?>, <?= $h(json_encode((string)$row['name'], JSON_UNESCAPED_UNICODE)) ?>, <?= $h(json_encode((string)($row['spec'] ?? ''), JSON_UNESCAPED_UNICODE)) ?>)">업체 관리</button></div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if (!$productRows): ?><div class="vi-empty">검색 결과가 없습니다.</div><?php endif; ?>
</div>

<?php elseif ($view === 'carriers'): ?>
<!-- 운송업체 -->
<div class="card">
    <div class="card-header"><span class="card-title"><?= ['active' => '활성 운송업체', 'inactive' => '비활성 운송업체', 'all' => '전체 운송업체'][$stTab] ?></span></div>
    <div style="overflow-x:auto">
    <table class="vi-tb">
        <thead><tr><th style="width:220px">업체명</th><th style="width:120px">담당자</th><th style="width:150px">연락처</th><th style="width:150px">팩스</th><th>메모</th><th style="width:88px">상태</th><th style="width:156px"><span class="sr-only">관리</span></th></tr></thead>
        <tbody>
        <?php foreach ($carrierRows as $c): $on = (int) $c['is_active'] === 1; ?>
            <tr class="<?= $on ? '' : 'off' ?>">
                <td class="b"><?= $h($c['name']) ?></td>
                <td><?= $h($c['contact'] ?: '-') ?></td>
                <td><?= $h($c['phone'] ?: '-') ?></td>
                <td><?= $h($c['fax'] ?: '-') ?></td>
                <td class="mut"><?= $h($c['memo'] ?: '-') ?></td>
                <td><?= $on ? '활성' : '비활성' ?></td>
                <td><div class="acts">
                    <button type="button" class="btn btn-secondary" onclick='openCarrierModal(<?= (int) $c['id'] ?>, <?= $h(json_encode(['name' => $c['name'], 'contact' => $c['contact'], 'phone' => $c['phone'], 'fax' => $c['fax'], 'memo' => $c['memo']], JSON_UNESCAPED_UNICODE)) ?>)'>수정</button>
                    <button type="button" class="btn btn-secondary" onclick="setCarrierActive(<?= (int) $c['id'] ?>, <?= $on ? 0 : 1 ?>)"><?= $on ? '비활성' : '활성' ?></button>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if (!$carrierReady): ?><div class="vi-empty">운송업체 기능이 아직 준비되지 않았습니다.</div>
    <?php elseif (!$carrierRows): ?><div class="vi-empty"><?= $q !== '' ? '검색 결과가 없습니다.' : '등록된 운송업체가 없습니다.' ?></div><?php endif; ?>
</div>

<!-- 운송업체 등록·수정 창 -->
<div class="modal-overlay" id="carrier-modal" role="dialog" aria-modal="true" aria-labelledby="cm-title">
    <div class="modal-box">
        <div class="cm-h"><h3 id="cm-title">운송업체 등록</h3><button type="button" class="cm-x" onclick="closeModal('carrier-modal')" aria-label="닫기">×</button></div>
        <input type="hidden" id="cm-id" value="">
        <div class="cm-b">
            <div class="cm-f"><label for="cm-name">업체명<i>*</i></label><input type="text" id="cm-name" maxlength="120" placeholder="예) 한빛화물"><div class="em" id="cm-name-err" hidden>업체명을 입력해 주세요.</div></div>
            <div class="cm-f"><label for="cm-contact">담당자</label><input type="text" id="cm-contact" maxlength="80" placeholder="예) 김기사"></div>
            <div class="cm-f"><label for="cm-phone">연락처</label><input type="tel" id="cm-phone" maxlength="40" placeholder="예) 010-0000-0000"><div class="em" id="cm-phone-err" hidden>연락처를 다시 확인해 주세요.</div></div>
            <div class="cm-f"><label for="cm-fax">팩스<i>*</i></label><input type="tel" id="cm-fax" maxlength="40" placeholder="예) 031-000-0000"><div class="em" id="cm-fax-err" hidden></div><div class="help" id="cm-fax-help">배송의뢰서를 이 번호로 팩스 전송합니다.</div></div>
            <div class="cm-f span2"><label for="cm-memo">메모</label><textarea id="cm-memo" maxlength="255" placeholder="차량 종류, 배차 가능 지역 등"></textarea></div>
        </div>
        <div class="cm-ft">
            <button type="button" class="btn btn-secondary" onclick="closeModal('carrier-modal')">취소</button>
            <button type="button" class="btn btn-primary" onclick="saveCarrier()">저장</button>
        </div>
    </div>
</div>

<?php else: ?>
<!-- 납품업체 -->
<div class="card">
    <div class="card-header"><span class="card-title"><?= ['active' => '활성 납품업체', 'inactive' => '비활성 납품업체', 'all' => '전체 납품업체'][$stTab] ?></span></div>
    <div style="overflow-x:auto">
    <table class="vi-tb">
        <thead>
            <tr><th style="width:260px">업체명</th><th style="width:120px">담당자</th><th style="width:150px">연락처</th><th>지역</th><th style="width:88px">품목수</th><th style="width:88px">상태</th><th style="width:156px"><span class="sr-only">관리</span></th></tr>
        </thead>
        <tbody>
        <?php foreach ($vendorRows as $v): $on = (int) $v['is_active'] === 1; ?>
            <tr class="<?= $on ? '' : 'off' ?>">
                <td class="b"><?= $h($v['name']) ?><?php if (trim((string)($v['source_code'] ?? '')) !== ''): ?><span class="tag" title="이 업체 상품은 제품관리에 출처 코드 <?= $h($v['source_code']) ?> 로 저장돼 있습니다">기존 상품 업체</span><?php endif; ?></td>
                <td><?= $h(($v['contact'] ?? '') !== '' ? $v['contact'] : '-') ?></td>
                <td><?= $h(($v['phone'] ?? '') !== '' ? $v['phone'] : '-') ?></td>
                <td><?= $h(($v['region'] ?? '') !== '' ? $v['region'] : '-') ?></td>
                <td><?= (int)$v['product_cnt'] ?>개</td>
                <td><?= $on ? '활성' : '비활성' ?></td>
                <td><div class="acts">
                    <button type="button" class="btn btn-secondary" onclick="editVendor(<?= (int)$v['id'] ?>)">수정</button>
                    <?php if ($on): ?>
                    <button type="button" class="btn btn-secondary" onclick="askVendorOff(<?= (int)$v['id'] ?>)">비활성</button>
                    <?php else: ?>
                    <button type="button" class="btn btn-secondary" onclick="setVendorActive(<?= (int)$v['id'] ?>, 1)">활성</button>
                    <?php endif; ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if (!$vendorRows): ?><div class="vi-empty"><?= ($q !== '') ? '검색 결과가 없습니다.' : '등록된 납품업체가 없습니다.' ?></div><?php endif; ?>
</div>
<?php endif; ?>
</div>

<!-- 업체 등록/수정 모달 -->
<div class="modal-overlay" id="vendor-modal">
    <div class="modal-box" style="width:480px">
        <h3 id="vendor-modal-title">납품업체 등록</h3>
        <button class="modal-close" onclick="closeModal('vendor-modal')">×</button>
        <input type="hidden" id="vm-id" value="">
        <div class="form-2col">
            <div class="form-field"><label>업체명 *</label><input type="text" id="vm-name" placeholder="(주)코리아토목"></div>
            <div class="form-field"><label>담당자</label><input type="text" id="vm-contact" placeholder="김담당"></div>
        </div>
        <div class="form-2col">
            <div class="form-field"><label>연락처</label><input type="tel" id="vm-phone" placeholder="031-297-9800"></div>
            <div class="form-field"><label>팩스</label><input type="tel" id="vm-fax" placeholder="031-297-9801"></div>
        </div>
        <div class="form-2col">
            <div class="form-field"><label>이메일</label><input type="email" id="vm-email" placeholder="vendor@example.com"></div>
            <div class="form-field"><label for="vm-region-sido">지역(출발지) *</label>
                <div style="display:flex;gap:6px">
                    <select id="vm-region-sido" aria-label="지역(출발지) 시·도" onchange="vmFillGu('')" style="flex:1 1 0;min-width:0"><option value="">시·도</option></select>
                    <select id="vm-region" aria-label="지역(출발지) 시·군" style="flex:1 1 0;min-width:0"><option value="">시·군</option></select>
                </div>
            </div>
        </div>
        <div class="form-field"><label for="vm-address">주소 *</label><input type="text" id="vm-address" placeholder="경기도 화성시 서부로 63번길 181"></div>
        <div class="form-field"><label>메모</label><textarea id="vm-memo" rows="2" style="border:1px solid #e8eaed;border-radius:4px;padding:7px 10px;font-size:13px;width:100%;resize:vertical;outline:none"></textarea></div>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeModal('vendor-modal')">취소</button>
            <button class="btn btn-primary" onclick="saveVendor()">저장</button>
        </div>
    </div>
</div>

<!-- 업체 비활성 확인 -->
<div class="modal-overlay" id="vendor-off-modal" role="dialog" aria-modal="true" aria-labelledby="vo-title">
    <div class="modal-box" style="width:460px">
        <h3 id="vo-title">업체를 비활성으로 바꿀까요?</h3>
        <button class="modal-close" onclick="closeModal('vendor-off-modal')" aria-label="닫기">×</button>
        <input type="hidden" id="vo-id" value="">
        <ul class="vd-list" id="vo-body"></ul>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeModal('vendor-off-modal')">취소</button>
            <button class="btn btn-primary" id="vo-ok" style="background:#c62828;border-color:#c62828" onclick="setVendorActive(parseInt(document.getElementById('vo-id').value, 10), 0)">비활성으로 변경</button>
        </div>
    </div>
</div>

<!-- 품목-업체 연결 모달(시안 '업체관리(After)' — 비활성 표시·주거래 지정·추가 가능한 업체만) -->
<div class="modal-overlay" id="pv-modal" role="dialog" aria-modal="true" aria-labelledby="pv-modal-title">
    <div class="modal-box" style="width:520px">
        <h3 id="pv-modal-title" style="margin-bottom:4px">업체 관리</h3>
        <div id="pv-modal-sub" style="font-size:12.5px;color:#666;margin-bottom:16px"></div>
        <button class="modal-close" onclick="closeModal('pv-modal')" aria-label="닫기">×</button>
        <div id="pv-list" style="min-height:52px"></div>
        <hr style="border:none;border-top:1px solid #e8eaed;margin:14px 0">
        <div style="font-size:12px;font-weight:700;margin-bottom:8px;color:#555">업체 추가</div>
        <div class="form-2col">
            <div class="form-field">
                <label for="pv-vendor-sel">업체 선택</label>
                <select id="pv-vendor-sel" onchange="pvSelChanged()"><option value="">-- 선택 --</option></select>
                <span id="pv-no-opts" style="display:none;font-size:11.5px;color:#888">추가할 수 있는 활성 업체가 없습니다</span>
            </div>
            <div class="form-field">
                <label for="pv-price">공급단가 (원)</label>
                <input type="text" inputmode="numeric" id="pv-price" placeholder="0" oninput="this.value=this.value.replace(/[^0-9]/g,'')">
            </div>
        </div>
        <div class="form-2col">
            <div class="form-field">
                <label for="pv-lead">리드타임 (일)</label>
                <input type="text" inputmode="numeric" id="pv-lead" placeholder="0" oninput="this.value=this.value.replace(/[^0-9]/g,'')">
            </div>
            <div class="form-field" style="justify-content:flex-end">
                <label style="display:flex;align-items:center;gap:7px;min-height:34px;font-size:12.5px;font-weight:400;color:#444;cursor:pointer">
                    <input type="checkbox" id="pv-primary" style="width:16px;height:16px;margin:0;accent-color:#003580"> <span>주거래 업체</span>
                </label>
            </div>
        </div>
        <p style="font-size:11.5px;color:#666;line-height:1.6;margin:4px 0 0">추가하면 이 업체가 파는 상품이 제품관리에 <b>비활성</b>으로 따로 생깁니다(매입가 = 공급단가, 정가 = 이 상품 정가, 회원가는 분류 마진율로 자동). 관리자가 제품관리 '모든 업체'에서 활성으로 바꾸면 고객 화면에 보입니다.</p>
        <input type="hidden" id="pv-product-id" value="">
        <div class="modal-footer" style="margin-top:6px">
            <button class="btn btn-secondary" onclick="closeModal('pv-modal')">닫기</button>
            <button class="btn btn-primary" id="pv-add-btn" onclick="addProductVendor()" disabled>추가</button>
        </div>
    </div>
</div>

<!-- 공급 제외 확인(연결 한 줄과 그 공급단가·리드타임이 함께 지워짐) -->
<div class="modal-overlay" id="pv-ex-modal" role="alertdialog" aria-modal="true" aria-labelledby="pv-ex-title" style="z-index:9100">
    <div class="modal-box" style="width:460px">
        <h3 id="pv-ex-title" style="font-weight:600;line-height:1.5"></h3>
        <input type="hidden" id="pv-ex-id" value="">
        <ul class="vd-list" id="pv-ex-body"></ul>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeModal('pv-ex-modal')">취소</button>
            <button class="btn btn-primary" id="pv-ex-ok" style="background:#c62828;border-color:#c62828" onclick="removeProductVendor()">공급 제외</button>
        </div>
    </div>
</div>

<script>
// ── 운송업체 ──
function openCarrierModal(id, c){
    c = c || {};
    document.getElementById('cm-id').value = id || '';
    document.getElementById('cm-title').textContent = id ? '운송업체 수정' : '운송업체 등록';
    ['name','contact','phone','fax','memo'].forEach(k => { document.getElementById('cm-' + k).value = c[k] || ''; });
    cmShowErr({});
    openModal('carrier-modal');
    document.getElementById('cm-name').focus();
}
async function carrierPost(body){
    const r = await fetch('/api/staff/carriers.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body) });
    return r.json().catch(() => null);
}
// 칸 아래 빨간 글자로 알림(브라우저 알림 창 대신 — 12-15 시안)
function cmShowErr(e){
    [['name','cm-name-err'],['phone','cm-phone-err'],['fax','cm-fax-err']].forEach(([k, id]) => {
        const el = document.getElementById(id), inp = document.getElementById('cm-' + k);
        if (e[k]) { if (k === 'fax') el.textContent = e[k]; el.hidden = false; inp.classList.add('err'); }
        else { el.hidden = true; inp.classList.remove('err'); }
    });
    document.getElementById('cm-fax-help').hidden = !!e.fax;
}
async function saveCarrier(){
    const body = { action:'save', id: parseInt(document.getElementById('cm-id').value) || 0 };
    ['name','contact','phone','fax','memo'].forEach(k => { body[k] = document.getElementById('cm-' + k).value.trim(); });
    const e = {}, faxDigits = body.fax.replace(/\D/g, ''), phoneDigits = body.phone.replace(/\D/g, '');
    if (!body.name) e.name = 1;
    if (body.phone && (phoneDigits.length < 8 || phoneDigits.length > 12)) e.phone = 1;
    if (!faxDigits) e.fax = '팩스 번호를 입력해 주세요.';
    else if (faxDigits.length < 8 || faxDigits.length > 12) e.fax = '팩스 번호를 다시 확인해 주세요.';
    cmShowErr(e);
    if (Object.keys(e).length) { document.getElementById('cm-' + Object.keys(e)[0]).focus(); return; }
    const d = await carrierPost(body);
    if(d && d.ok){ closeModal('carrier-modal'); location.reload(); }
    else alert((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.');
}
async function setCarrierActive(id, val){
    const d = await carrierPost({ action:'active', id, is_active: val });
    if(d && d.ok){ location.reload(); }
    else alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
}
function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }

// ── 업체 등록/수정 ─────────────────────────────────────────────
// 지역(출발지) = 운반비 지역 목록(app/freight_regions.php)의 시·도 → 시·군. 값 = 지역 키('경기 화성') — 운반비 출발지(12-09)
const VM_REGIONS = <?= json_encode(array_map(fn($r) => [$r['key'], $r['sido'], $r['name']], freight_region_options()), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
(function(){
    const sel = document.getElementById('vm-region-sido');
    [...new Set(VM_REGIONS.map(r => r[1]))].forEach(sd => sel.add(new Option(sd, sd)));
})();
function vmFillGu(key){
    const sido = document.getElementById('vm-region-sido').value;
    const gu = document.getElementById('vm-region');
    gu.length = 1;
    VM_REGIONS.filter(r => r[1] === sido).forEach(r => gu.add(new Option(r[2], r[0])));
    gu.value = key && VM_REGIONS.some(r => r[0] === key && r[1] === sido) ? key : '';
}
function vmSetRegion(key){
    const r = VM_REGIONS.find(x => x[0] === key);
    document.getElementById('vm-region-sido').value = r ? r[1] : '';
    vmFillGu(r ? r[0] : '');
}
function openVendorModal(){ clearVendorModal(); openModal('vendor-modal'); }
function clearVendorModal(){
    ['vm-id','vm-name','vm-contact','vm-phone','vm-fax','vm-email','vm-region','vm-address','vm-memo'].forEach(id => {
        const el = document.getElementById(id);
        if(el) el.value = '';
    });
    vmSetRegion('');
    document.getElementById('vendor-modal-title').textContent = '납품업체 등록';
}

async function editVendor(id){
    const r = await fetch('/api/staff/vendors.php?id='+id);
    // 오류는 200 + ok:false + error 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
    const d = await r.json().catch(() => null);
    if(!d || !d.ok){ alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.')); return; }
    const v = d.data;
    document.getElementById('vm-id').value      = v.id;
    document.getElementById('vm-name').value    = v.name;
    document.getElementById('vm-contact').value = v.contact||'';
    document.getElementById('vm-phone').value   = v.phone||'';
    document.getElementById('vm-fax').value     = v.fax||'';
    document.getElementById('vm-email').value   = v.email||'';
    vmSetRegion(v.region||'');   // 목록에 없는 예전 값('제주도' 등)은 비움 → 다시 골라야 저장
    document.getElementById('vm-address').value = v.address||'';
    document.getElementById('vm-memo').value    = v.memo||'';
    document.getElementById('vendor-modal-title').textContent = '납품업체 수정';
    openModal('vendor-modal');
}

async function saveVendor(){
    const id   = document.getElementById('vm-id').value;
    const name = document.getElementById('vm-name').value.trim();
    if(!name){ alert('업체명을 입력하세요.'); return; }
    if(!document.getElementById('vm-region').value){ alert('지역(출발지)을 선택하세요.'); document.getElementById('vm-region-sido').focus(); return; }
    if(!document.getElementById('vm-address').value.trim()){ alert('주소를 입력하세요.'); document.getElementById('vm-address').focus(); return; }
    const body = {
        id: id ? parseInt(id) : null,
        name, contact: document.getElementById('vm-contact').value,
        phone: document.getElementById('vm-phone').value,
        fax:   document.getElementById('vm-fax').value,
        email: document.getElementById('vm-email').value,
        region:  document.getElementById('vm-region').value,
        address: document.getElementById('vm-address').value,
        memo:    document.getElementById('vm-memo').value,
    };
    const r = await fetch('/api/staff/vendors.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)
    });
    const d = await r.json().catch(() => null);
    if(d && d.ok){ closeModal('vendor-modal'); location.reload(); }
    else alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
}

// ── 업체 활성/비활성 ───────────────────────────────────────────
// 비활성: 그 업체 상품(제품관리) 전부 비활성 + 고객 화면에서 업체명 빠짐. 재활성: 업체만 — 상품은 제품관리에서 직접 활성으로
function vdToast(msg){
    const t = document.createElement('div');
    t.className = 'stf-toast'; t.setAttribute('role', 'status'); t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(() => t.remove(), 5000);
}
function vdNote(msg){ try { sessionStorage.setItem('vd-note', msg); } catch(e) {} }
(function(){ try { const m = sessionStorage.getItem('vd-note'); if (m) { sessionStorage.removeItem('vd-note'); vdToast(m); } } catch(e) {} })();

async function askVendorOff(id){
    const r = await fetch('/api/staff/vendors.php?impact='+id);
    const d = await r.json().catch(() => null);
    if(!d || !d.ok){ alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.')); return; }
    const v = d.data;
    document.getElementById('vo-id').value = v.id;
    document.getElementById('vo-title').textContent = v.name + '을(를) 비활성으로 바꿀까요?';
    const li = [];
    li.push(v.products
        ? `이 업체 상품 <b>${v.products.toLocaleString()}개</b>가 모두 비활성이 되어 고객 화면에서 사라집니다(지금 활성 ${v.products_active.toLocaleString()}개).`
        : '제품관리에 등록된 이 업체 상품은 없습니다.');
    li.push('고객 화면의 상품 업체명에서 이 업체 이름이 빠집니다' + (v.primary_items ? ` (주거래 품목 ${v.primary_items}개 — 품목별 납품업체에서 주거래를 다시 지정해 주세요).` : '.'));
    li.push(`연결된 품목 ${v.items}개의 공급단가·리드타임 기록은 지워지지 않습니다.`);
    li.push("다시 활성으로 바꿔도 상품은 비활성 그대로입니다. 상품은 제품관리에서 직접 활성으로 바꿔야 합니다.");
    document.getElementById('vo-body').innerHTML = li.map(x => '<li>' + x + '</li>').join('');
    openModal('vendor-off-modal');
}

async function setVendorActive(id, val){
    const ok = document.getElementById('vo-ok');
    if (val === 0 && ok) ok.disabled = true;
    const r = await fetch('/api/staff/vendors.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'set_vendor_active', id, is_active:val})
    });
    const d = await r.json().catch(() => null);
    if (ok) ok.disabled = false;
    if(!d || !d.ok){ alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.')); return; }
    vdNote(val === 0
        ? '비활성으로 바꿨습니다' + (d.products_off ? ` · 상품 ${d.products_off.toLocaleString()}개를 비활성으로 바꿨습니다` : '')
        : '다시 활성으로 바꿨습니다' + (d.products ? ` · 상품 ${d.products.toLocaleString()}개는 비활성 그대로입니다 — 제품관리에서 직접 활성으로 바꿔 주세요` : ''));
    location.reload();
}

// ── 품목-업체 연결 ─────────────────────────────────────────────
let pvCur = { id: 0, name: '', links: [] };
async function openProductVendors(productId, productName, productSpec){
    pvCur = { id: productId, name: productName, links: [] };
    document.getElementById('pv-product-id').value = productId;
    document.getElementById('pv-modal-sub').textContent = productName + (productSpec ? ' · ' + productSpec : '');
    ['pv-price','pv-lead'].forEach(id => document.getElementById(id).value = '');
    await loadProductVendors(productId);
    openModal('pv-modal');
}

function pvEsc(v){ return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
// 업체 추가 목록: 활성 업체 중 아직 연결되지 않은 업체만(이름순). 주거래가 없거나 비활성이면 '주거래 업체'를 미리 체크
async function pvFillVendors(){
    const r = await fetch('/api/staff/vendors.php?list=1');
    const d = await r.json().catch(() => null);
    const linked = new Set(pvCur.links.map(l => String(l.vendor_id)));
    const opts = ((d && d.data) || []).filter(v => !linked.has(String(v.id)));
    const sel = document.getElementById('pv-vendor-sel');
    sel.innerHTML = '<option value="">-- 선택 --</option>' + opts.map(v => `<option value="${parseInt(v.id, 10)}">${pvEsc(v.name)}</option>`).join('');
    document.getElementById('pv-no-opts').style.display = opts.length ? 'none' : '';
    const prim = pvCur.links.find(l => +l.is_primary);
    document.getElementById('pv-primary').checked = !prim || !+prim.vendor_active;
    pvSelChanged();
}
function pvSelChanged(){ document.getElementById('pv-add-btn').disabled = !document.getElementById('pv-vendor-sel').value; }

async function loadProductVendors(productId){
    const r = await fetch('/api/staff/vendors.php?product_id='+productId);
    const d = await r.json().catch(() => null);
    pvCur.links = (d && d.data) || [];
    const list = document.getElementById('pv-list');
    if(!pvCur.links.length){
        list.innerHTML = '<div style="color:#888;font-size:12.5px;padding:14px 0">연결된 업체가 없습니다.</div>';
    } else {
        list.innerHTML = pvCur.links.map(pv => {
            const off = !+pv.vendor_active, prim = +pv.is_primary, id = parseInt(pv.id, 10);
            return `
        <div style="display:flex;align-items:center;gap:8px;min-height:52px;padding:8px 0;border-bottom:1px solid #f3f4f6">
            <span style="flex:1;min-width:0;display:flex;flex-direction:column;gap:3px">
                <span style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                    <b style="font-size:13px;font-weight:600;color:${off ? '#999' : 'inherit'}">${pvEsc(pv.vendor_name)}</b>
                    ${prim ? '<span style="display:inline-flex;align-items:center;height:18px;padding:0 6px;border-radius:4px;background:#003580;color:#fff;font-size:10.5px">주거래</span>' : ''}
                    ${off ? '<span class="off-tag" style="margin-left:0">비활성</span>' : ''}
                </span>
                <span style="font-size:11px;color:#888">공급단가: ${parseInt(pv.supply_price||0, 10).toLocaleString()}원 | 리드타임: ${parseInt(pv.lead_days||0, 10)}일</span>
                ${off ? `<span style="font-size:11px;color:#999">고객 화면에 해당 업체는 표시되지 않습니다.${prim ? ' 주거래 업체를 변경해주세요.' : ''}</span>` : ''}
            </span>
            ${!off && !prim ? `<button onclick="setPrimary(${id})" class="btn-sm btn-sm-on" style="height:28px;font-weight:400">주거래로 지정</button>` : ''}
            <button onclick="askRemoveProductVendor(${id})" class="btn-sm btn-sm-off" style="height:28px;font-weight:400">삭제</button>
        </div>`;
        }).join('');
    }
    await pvFillVendors();
}

async function addProductVendor(){
    const productId = pvCur.id;
    const vendorId  = document.getElementById('pv-vendor-sel').value;
    if(!vendorId){ return; }
    const name = document.getElementById('pv-vendor-sel').selectedOptions[0]?.textContent || '';
    const prim = document.getElementById('pv-primary').checked;
    const body = {
        action: 'add_product_vendor',
        product_id:   parseInt(productId, 10),
        vendor_id:    parseInt(vendorId, 10),
        supply_price: parseInt(document.getElementById('pv-price').value, 10)||0,
        lead_days:    parseInt(document.getElementById('pv-lead').value, 10)||0,
        is_primary:   prim ? 1 : 0,
    };
    const r = await fetch('/api/staff/vendors.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)
    });
    const d = await r.json().catch(() => null);
    if(d && d.ok){
        ['pv-price','pv-lead'].forEach(id => document.getElementById(id).value = '');   // 추가 후 입력칸 비움
        await loadProductVendors(productId);
        vdToast(name + '을(를) 연결했습니다' + (prim ? ' (주거래)' : '') + (d.link_created ? ' — 업체 상품이 비활성으로 만들어졌습니다. 제품관리에서 활성으로 바꿔 주세요' : ''));
    }
    else alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
}

async function setPrimary(pvId){
    const r = await fetch('/api/staff/vendors.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'set_primary', id: pvId})
    });
    const d = await r.json().catch(() => null);
    if(d && d.ok){
        const l = pvCur.links.find(x => +x.id === pvId);
        await loadProductVendors(pvCur.id);
        vdToast('주거래 업체를 ' + (l ? l.vendor_name : '') + '(으)로 바꿨습니다');
    }
    else alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
}

// 삭제 = 공급 제외: 이 품목과 업체의 연결 한 줄(공급단가·리드타임 포함)을 지우고 그 업체 상품 줄은 비활성(행은 남김). 원래 상품·업체 정보는 그대로
function askRemoveProductVendor(pvId){
    const l = pvCur.links.find(x => +x.id === pvId);
    if (!l) return;
    document.getElementById('pv-ex-id').value = pvId;
    document.getElementById('pv-ex-title').textContent = l.vendor_name + '을(를) ‘' + pvCur.name + '’ 공급 업체에서 제외할까요?';
    const li = [
        `이 품목에 저장된 공급단가(${parseInt(l.supply_price||0, 10).toLocaleString()}원)·리드타임(${parseInt(l.lead_days||0, 10)}일) 기록이 함께 지워지며 되돌릴 수 없습니다.`,
        '이 업체 상품(제품관리의 업체 상품 줄)이 비활성이 되어 고객 화면에서 빠집니다. 상품 줄은 지우지 않습니다.',
        '이미 견적·주문 기록에 있는 이 업체 상품은 기록에 그대로 남고, 고객에게는 회색으로 \'지금은 없는 상품입니다\'로 보입니다.',
    ];
    if (+l.is_primary) li.push('주거래 업체입니다. 제외한 뒤 다른 업체를 주거래로 지정해 주세요.');
    li.push('업체 정보와 이 업체의 다른 품목 연결은 그대로 남습니다.');
    document.getElementById('pv-ex-body').innerHTML = li.map(x => '<li>' + pvEsc(x) + '</li>').join('');
    openModal('pv-ex-modal');
}

async function removeProductVendor(){
    const pvId = parseInt(document.getElementById('pv-ex-id').value, 10);
    const l = pvCur.links.find(x => +x.id === pvId);
    const ok = document.getElementById('pv-ex-ok'); ok.disabled = true;
    const r = await fetch('/api/staff/vendors.php', {
        method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({ action: 'remove_product_vendor', id: pvId })
    });
    const d = await r.json().catch(() => null);
    ok.disabled = false;
    if(d && d.ok){
        closeModal('pv-ex-modal');
        await loadProductVendors(pvCur.id);
        vdToast((l ? l.vendor_name : '업체') + '을(를) 공급 업체에서 제외했습니다' + (l && +l.is_primary ? ' — 주거래 업체를 지정해 주세요' : ''));
    }
    else alert('오류: '+((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
}
</script>

<?php render_staff_footer(); ?>
