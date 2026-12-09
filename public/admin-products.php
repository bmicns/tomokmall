<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/admin_layout.php';
require_once __DIR__ . '/../app/ktomok_bulk.php';   // 업체(출처) 목록·일괄 등록 칸(app/product_sources.php·syc_bulk.php)

require_admin();

/**
 * 수정 창 이미지 칸 3개(썸네일·상세·규격): 미리보기 + 경로 칸 + [파일 선택](끌어다 놓기 가능) + [비우기].
 * 파일은 고르는 즉시 /api/admin/product-image.php 로 올려 경로를 칸에 채움 — 상품에는 [저장] 때 연결(사용자 결정 2026-11-16)
 */
function admin_img_slots(string $prefix): string
{
    $out = '';
    foreach (['thumb' => '썸네일 이미지(목록)', 'detail' => '상세 이미지', 'spec' => '규격 이미지(상세 화면)'] as $k => $label) {
        $id = $prefix . '-img-' . $k;
        $out .= '<div class="img-slot" ondragover="event.preventDefault();this.classList.add(\'drag\')" ondragleave="this.classList.remove(\'drag\')"'
              . ' ondrop="imgDrop(event,\'' . $id . '\')">'
              . '<div class="img-slot-prev" id="' . $id . '-prev"><span>이미지 없음</span></div>'
              . '<div class="img-slot-body"><label for="' . $id . '" class="img-slot-label">' . $label . '</label>'
              . '<input type="text" id="' . $id . '" maxlength="255" placeholder="/uploads/… 또는 https://…" oninput="imgPrev(\'' . $id . '\')">'
              . '<div class="img-slot-btns"><label class="btn-sm btn-sm-edit img-slot-file">파일 선택'
              . '<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" onchange="imgUpload(this.files[0],\'' . $id . '\');this.value=\'\'"></label>'
              . '<button type="button" class="btn-sm" onclick="imgClear(\'' . $id . '\')">비우기</button>'
              . '<span class="img-slot-msg" id="' . $id . '-msg" aria-live="polite"></span></div></div></div>';
    }
    return $out;
}

// 첫 번째 드롭다운 = 업체: (모든 업체) → 케이토목 → 상용콘크리트 → 업체 목록(직원 '품목별 업체정보')의 활성 업체(사용자 결정 2026-11-13·16)
// '모든 업체'(기본)는 고객용 상품 표 전체(공통 분류)를 업체 칸과 함께 보여 줌 — 일괄 등록·제품 등록은 업체를 고른 뒤
$sources = product_sources(db());
// 일괄 등록 양식(CSV 머리글): 케이토목 = products 칸, 그 밖 = syc_products 칸(출처 칸은 고른 업체로 정해지므로 뺌)
$tplLabels = ['category_slug' => '분류코드', 'name' => '상품명', 'brand' => '업체명', 'spec' => '규격', 'spec_code' => '모델 코드', 'spec_option' => '옵션',
              'unit' => '단위', 'weight_kg' => '중량(kg)', 'load_qty' => '상차수량', 'description' => '설명', 'price_b2c' => '판매가(개인)', 'price_b2b' => '판매가(기업)',
              'cost_price' => '매입가', 'stock_qty' => '재고', 'external_id' => '출처ID', 'source_url' => '출처 주소',
              'image_thumb_url' => '썸네일 이미지 url 경로', 'image_detail_url' => '상세 이미지 url 경로', 'image_spec_url' => '규격 이미지 url 경로', 'image_case_url' => '시공사례 이미지 url 경로'];
$tplImg  = ['image_thumb_url', 'image_detail_url', 'image_spec_url', 'image_case_url'];   // 이미지: ZIP 대신 서버에 올려 둔 파일 경로(2026-11-13)
$tplHead = static fn(array $keys): array => array_map(static fn($k) => ($tplLabels[$k] ?? $k) . " [{$k}]", $keys);
$tplCols = [
    'products' => $tplHead(array_merge(['category_slug'], array_keys(ktomok_bulk_columns()), $tplImg)),
    'syc'      => $tplHead(array_merge(['category_slug'], array_values(array_diff(array_keys(syc_bulk_columns()), ['external_source'])), $tplImg)),
];

// 상품을 붙일 분류: 대·중·품명 3단계의 품명 + 대분류 바로 아래 품명(하위 없음 — 기타·1련암거·2련암거 등). 재질 대분류 6개(2026-11-16)
$catRootIn = implode(',', CATALOG_ROOT_IDS);
$leafCats = db()->query(
    "SELECT c.id, c.slug, c.name, p.name AS mid_name, gp.name AS root_name, gp.sort_order AS s1, p.sort_order AS s2, c.sort_order AS s3
     FROM categories c
     JOIN categories p  ON p.id  = c.parent_id
     JOIN categories gp ON gp.id = p.parent_id
     WHERE c.is_active = 1 AND p.parent_id IN ({$catRootIn})
     UNION ALL
     SELECT c.id, c.slug, c.name, '(바로 아래)' AS mid_name, p.name AS root_name, p.sort_order AS s1, -1 AS s2, c.sort_order AS s3
     FROM categories c
     JOIN categories p ON p.id = c.parent_id
     WHERE c.is_active = 1 AND c.parent_id IN ({$catRootIn})
       AND (NOT EXISTS (SELECT 1 FROM categories k WHERE k.parent_id = c.id) OR EXISTS (SELECT 1 FROM products x WHERE x.category_id = c.id))
     ORDER BY s1, s2, s3, id"
)->fetchAll();
$catGroups = [];
foreach ($leafCats as $c) {
    $catGroups[$c['root_name']][$c['mid_name']][] = $c;
}

render_admin_header('제품관리', 'products');
?>
<style>
.prod-img-thumb{width:38px;height:30px;object-fit:cover;border-radius:4px}
.prod-no-img{width:38px;height:30px;background:#f0f2f5;border-radius:4px;display:inline-block}
.spec-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.spec-grid .sf{display:flex;flex-direction:column;gap:3px}
.spec-grid .sf span{font-size:11px;color:#666;font-weight:600}
.spec-grid .sf input{border:1px solid #e8eaed;border-radius:4px;padding:6px 9px;font-size:12px}
.empty-row{text-align:center;padding:32px;color:#aaa;font-size:13px}
/* 일괄 등록(상용콘크리트 syc_products) — 디자인 '제품관리(일괄 등록)' */
.btn-outline{display:inline-flex;align-items:center;gap:6px;background:#fff;color:#1a2035;border:1px solid #c5cad3;white-space:nowrap}
#btn-create{white-space:nowrap}
.prod-table-wrap{overflow-x:auto}   /* 좁은 화면: 표만 옆으로 넘김(페이지 전체가 넓어지지 않게) */
#filter-cat,#filter-syc-cat,#filter-q{max-width:100%}   /* 긴 카테고리 이름이 좁은 화면 폭을 넘지 않게 */
@media (max-width:640px){#filter-q,.toolbar select{min-width:0;flex:1 1 140px}}   /* 좁은 화면에서 검색칸·선택칸이 폭을 넘지 않게 */
.btn-outline:hover{border-color:#004EA1;color:#004EA1}
.bk-banner{display:flex;align-items:center;gap:10px;padding:12px 16px;margin-bottom:16px;border:1px solid #b9ddbd;border-radius:8px;background:#f1f8f2;font-size:13px;flex-wrap:wrap}
.bk-banner[hidden]{display:none}
.bk-banner button{margin-left:auto;background:none;border:none;color:#004EA1;font-weight:700;font-size:13px;cursor:pointer;min-height:32px;font-family:inherit}
.bk-box{width:640px;padding:0;display:flex;flex-direction:column}
.bk-h{display:flex;align-items:center;padding:18px 22px;border-bottom:1px solid #e8eaed}
.bk-h h3{margin:0;font-size:17px;font-weight:800}
.bk-x{margin-left:auto;width:36px;height:36px;border:0;border-radius:4px;background:transparent;font-size:22px;line-height:1;color:#666;cursor:pointer}
.bk-x:hover{background:#f0f2f5}
.bk-b{padding:18px 22px;display:flex;flex-direction:column;gap:16px}
.bk-note{font-size:12.5px;line-height:1.6;color:#555}
.bk-fld{display:flex;flex-direction:column;gap:8px}
.bk-fld-h{font-size:13px;font-weight:700}
.bk-fld-h em{font-style:normal;margin-left:4px;font-size:11px;font-weight:700;color:#c62828}
.bk-fld-h small{margin-left:6px;font-size:11.5px;font-weight:600;color:#777}
.bk-drop{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;width:100%;min-height:118px;padding:14px;border:1.5px dashed #c5cad3;border-radius:8px;background:#f8f9fb;cursor:pointer;font-family:inherit;text-align:center}
.bk-drop:hover,.bk-drop.over{border-color:#004EA1;background:#f5f9ff}
.bk-drop-t{font-size:13px;font-weight:600;color:#1a2035}
.bk-drop-btn{display:inline-flex;align-items:center;height:32px;padding:0 12px;border-radius:4px;background:#004EA1;color:#fff;font-size:12.5px;font-weight:600}
.bk-file{display:flex;align-items:center;gap:12px;padding:12px 12px 12px 14px;border:1px solid #e8eaed;border-radius:8px}
.bk-ic{width:38px;height:38px;flex-shrink:0;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;background:#e8f0fe;color:#004EA1}
.bk-file.done .bk-ic{background:#e8f5e9;color:#2e7d32}
.bk-file.err .bk-ic{background:#fce4ec;color:#c62828}
.bk-ft{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}
.bk-ft b{font-size:13.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bk-ft span{font-size:12px;color:#555}
.bk-st{font-size:12.5px;font-weight:700;color:#004EA1;white-space:nowrap}
.bk-fx{width:36px;height:36px;flex-shrink:0;border:0;border-radius:4px;background:transparent;color:#777;font-size:18px;cursor:pointer}
.bk-fx:hover{background:#f0f2f5;color:#c62828}
.bk-bar{height:6px;border-radius:3px;background:#e8f0fe;overflow:hidden}.bk-bar div{height:100%;width:0;background:#004EA1;transition:width .2s}
.bk-errs{margin:0;padding:10px 12px 10px 28px;border-radius:8px;background:#fdf2f2;color:#9b1c1c;font-size:12px;line-height:1.6;max-height:140px;overflow:auto}
.bk-f{display:flex;align-items:center;gap:8px;padding:14px 22px;border-top:1px solid #e8eaed;background:#fafbfc;flex-wrap:wrap}
.bk-hint{flex:1 1 200px;font-size:12px;color:#666}
.bk-f .btn{height:40px;font-size:14px}
.bk-f .btn-primary:disabled{background:#c5cad3;cursor:not-allowed}
.bk-run{padding:28px 22px}
.bk-done{align-items:center;text-align:center;padding:30px 22px 22px}
.bk-done-t{font-size:17px;font-weight:800}
.bk-done-s{font-size:13px;line-height:1.6;color:#555}
.bk-hide{display:none!important}
/* 자동 정리 미리보기(업체 표기 → 사이트 표기, app/syc_normalize.php) */
.bk-norm{border:1px solid #d6e4f5;border-radius:8px;background:#f7faff;padding:12px 14px;display:flex;flex-direction:column;gap:8px;font-size:12.5px;color:#333}
.bk-norm-on{display:flex;align-items:center;gap:8px;min-height:40px;font-size:13px;font-weight:700;cursor:pointer}
.bk-norm-on input{width:18px;height:18px;cursor:pointer}
.bk-norm-chips{display:flex;flex-wrap:wrap;gap:6px}
.bk-norm-chips span{padding:3px 8px;border-radius:999px;background:#e8f0fe;color:#004EA1;font-size:11.5px;font-weight:600}
.bk-norm details summary{cursor:pointer;min-height:32px;display:flex;align-items:center;font-weight:600;color:#004EA1}
.bk-norm-tbl{max-height:220px;overflow:auto;border:1px solid #e8eaed;border-radius:8px;background:#fff}
.bk-norm-tbl table{width:100%;min-width:560px;border-collapse:collapse;font-size:11.5px}   /* 좁은 화면: 표 안에서만 옆으로 넘김 */
.bk-norm-tbl td:first-child,.bk-norm-tbl td:nth-child(3){white-space:nowrap}
.bk-norm-tbl th,.bk-norm-tbl td{padding:5px 8px;border-bottom:1px solid #f0f2f5;text-align:left;vertical-align:top}
.bk-norm-tbl th{position:sticky;top:0;background:#f8f9fb;font-weight:700;white-space:nowrap}
/* 고객 화면 규격 정리 상태(업체 상품, 2026-11-24) — 목록 표시·수정 창 */
.spec-st{display:inline-block;margin-left:4px;padding:1px 6px;border-radius:999px;font-size:10.5px;font-weight:700;vertical-align:1px}
.spec-st-unread{background:#fdecea;color:#b71c1c}.spec-st-partial{background:#fff8e1;color:#7a5200}
.sc-std{margin-bottom:14px;padding:12px 14px;border:1px solid #d6e4f5;border-radius:8px;background:#f7faff}
.sc-std[hidden]{display:none}
.sc-std-st{font-size:12.5px;line-height:1.6;margin:4px 0 8px}
.sc-std-read{font-size:12.5px;line-height:1.7;color:#333;margin-top:8px}
.sc-std-btn{min-height:36px;padding:0 12px;border:1px solid #c5cad3;border-radius:4px;background:#fff;font-size:12.5px;font-weight:600;cursor:pointer;font-family:inherit;margin-top:8px}
.bk-spec{margin-top:12px;text-align:left;width:100%}
.bk-spec .bk-norm-tbl table{min-width:760px}
.bk-spec .bk-norm-tbl td{white-space:normal!important}
.bk-spec .bk-norm-tbl td:nth-child(3){white-space:nowrap!important}
.bk-norm-tbl del{color:#9b1c1c}.bk-norm-tbl ins{color:#1b5e20;text-decoration:none;font-weight:600}
.bk-norm-warn{margin:0;padding:8px 10px 8px 26px;border-radius:8px;background:#fff8e1;color:#7a5200;font-size:12px;line-height:1.6}
.bk-auto select{width:100%;min-width:180px;min-height:36px;font-size:12px;font-family:inherit;border:1px solid #c5cad3;border-radius:4px;background:#fff}
.bk-auto .bk-norm-tbl{max-height:300px}
.bk-auto .bk-norm-tbl td{vertical-align:middle}
.bk-how{display:inline-block;padding:2px 7px;border-radius:8px;font-size:11px;font-weight:700;white-space:nowrap}
.bk-how-sure,.bk-how-exact{background:#e8f5e9;color:#2e7d32}.bk-how-check,.bk-how-alias{background:#fff3cd;color:#7a5200}
.bk-how-none{background:#fce4ec;color:#c62828}.bk-how-manual{background:#e8f0fe;color:#004EA1}.bk-how-skip,.bk-how-off{background:#eceff1;color:#546e7a}
.bk-auto tr.bk-row-none td{background:#fff5f5}.bk-auto tr.bk-row-check td{background:#fffbea}
.bk-norm-dl{align-self:flex-start;min-height:32px;padding:0 10px;border:1px solid #c5cad3;border-radius:4px;background:#fff;font-size:12px;font-weight:600;cursor:pointer;font-family:inherit}
.syc-bulkbar{display:flex;align-items:center;gap:8px 12px;flex-wrap:wrap;margin:-4px 0 12px;font-size:13px}
.syc-bulkbar label{display:inline-flex;align-items:center;gap:6px;min-height:36px;cursor:pointer}
.syc-bulkbar input,.syc-chk{width:18px;height:18px;cursor:pointer}
.syc-sel{display:inline-flex;align-items:center;justify-content:center;min-width:36px;min-height:36px;cursor:pointer;vertical-align:middle}
.syc-all-link{min-height:36px;padding:0 4px;border:0;background:none;color:#004EA1;font-size:13px;font-weight:600;text-decoration:underline;cursor:pointer;font-family:inherit}
.syc-all-on #syc-sel-count{color:#004EA1;font-weight:700}
.syc-brand{display:block;font-size:11.5px;font-weight:500;color:#888;margin-top:2px}
.btn-sm:disabled,.syc-bulkbar button:disabled{opacity:.45;cursor:not-allowed}
.bk-tpl{display:flex;gap:8px;flex-wrap:wrap}
#filter-source{font-weight:700}
/* 가격 4칸(매입가·비회원가·개인회원가·기업회원가, 2026-11-17)·상태 배지는 한 줄 — 칸 순서: 이미지·제품명·업체·카테고리·규격·가격 4칸. B2B단가는 목록에서 뺌(수정 창에만) */
.prod-table-wrap td:nth-child(2),.prod-table-wrap td:nth-child(n+6):nth-child(-n+9),.prod-table-wrap td .badge{white-space:nowrap}   /* 제품명·가격 4칸 한 줄 */
/* 관리(수정·활성) 칸은 오른쪽에 고정 — 표가 넓어 가로로 넘겨도 버튼이 보이게 */
.prod-table-wrap th:last-child,.prod-table-wrap td:last-child{position:sticky;right:0;z-index:1;box-shadow:-6px 0 8px -6px rgba(0,0,0,.12)}
.prod-table-wrap td:last-child{background:#fff}
.prod-table-wrap th:last-child{background:#f8f9fb}
.prod-table-wrap td.empty-row{position:static;box-shadow:none}   /* "불러오는 중·없음" 한 칸은 고정하지 않음 */
.pt-calc{color:#555}   /* 회원가(계산값, 읽기 전용) */
.btn:disabled{opacity:.45;cursor:not-allowed}
/* 수정·등록 창 세부 치수 칸 */
.sc-dims-box{margin-bottom:14px}
.sc-dims{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px 10px}
.sc-dims .form-field{margin:0}
.sc-dims label small{font-weight:400;color:#888}
/* 수정 창 이미지 칸(썸네일·상세·규격) */
.img-slots{display:grid;gap:10px;margin-bottom:14px}
.img-slots-h{font-size:13px;font-weight:600;color:#1a2035;margin-bottom:2px}
.img-slots-note{font-size:12px;color:#888;margin:-2px 0 2px}
.img-slot{display:flex;gap:12px;align-items:flex-start;border:1px dashed #d5d9e0;border-radius:8px;padding:10px}
.img-slot.drag{border-color:#004EA1;background:#f2f7fd}
.img-slot-prev{flex:0 0 72px;height:72px;border-radius:4px;background:#f4f5f7;display:flex;align-items:center;justify-content:center;overflow:hidden;font-size:11px;color:#999;text-align:center}
.img-slot-prev img{width:100%;height:100%;object-fit:contain}
.img-slot-body{flex:1;min-width:0;display:grid;gap:6px}
.img-slot-label{font-size:12.5px;font-weight:600;color:#444}
.img-slot-body input[type=text]{width:100%;min-width:0;border:1px solid #e8eaed;border-radius:4px;padding:8px 10px;font-size:13px;background:#fff;outline:none}
.img-slot-body input[type=text]:focus{border-color:#004EA1}
.img-slot-btns{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.img-slot-btns .btn-sm{min-height:32px;display:inline-flex;align-items:center}
.img-slot-file{cursor:pointer;position:relative}
.img-slot-file input{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%}
.img-slot-msg{font-size:12px;color:#666}
.img-slot-msg.err{color:#c62828}   /* 모든 업체: 일괄 등록·제품 등록은 업체를 고른 뒤 */
@media (max-width:640px){.bk-b,.bk-h,.bk-f{padding-left:16px;padding-right:16px}.bk-hint{flex-basis:100%}}
/* 활성/비활성 바꾸는 동안 바로 보이는 표시(2026-11-24 — 서버 반영에 몇 초 걸려도 눌렀다는 것을 바로 알림) */
tr.row-busy td{opacity:.55;transition:opacity .15s}
tr.row-busy td:last-child{opacity:1}
tr.row-busy td:last-child .btn-sm:not(:last-child),tr.row-busy td:last-child label{opacity:.45}
tr.row-busy td:last-child .btn-sm:last-child:disabled{opacity:1;cursor:progress}
.busy-dot{display:inline-block;width:10px;height:10px;margin-right:5px;vertical-align:-1px;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;animation:busy-spin .7s linear infinite}
@keyframes busy-spin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.busy-dot{animation:none;border-right-color:currentColor;opacity:.6}}
.ap-toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:900;max-width:calc(100% - 32px);padding:11px 18px;border-radius:8px;background:#222;color:#fff;font-size:13.5px;line-height:1.5;box-shadow:0 6px 20px rgba(0,0,0,.18)}
.ap-toast.is-error{background:#d93025}
</style>

<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:20px">
    <div class="page-heading" style="margin:0">제품관리</div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button type="button" class="btn btn-outline" id="btn-bulk" onclick="bkOpen()">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>일괄 등록
        </button>
        <button type="button" class="btn btn-primary" id="btn-create" onclick="createOpen()">+ 제품 등록</button>
    </div>
</div>

<!-- 일괄 등록 뒤 안내 -->
<div class="bk-banner" id="bk-banner" role="status" hidden>
    <span id="bk-banner-text"></span>
    <button type="button" onclick="bkShowInactive()">비활성 제품 보기</button>
</div>

<!-- 툴바 -->
<div class="toolbar">
    <select id="filter-source" onchange="sourceChanged()" aria-label="업체">
        <option value="all" data-store="all" selected>모든 업체</option>
        <?php foreach ($sources as $src): ?>
        <option value="<?= htmlspecialchars($src['code'], ENT_QUOTES) ?>" data-store="<?= $src['store'] ?>"<?= $src['active'] ? '' : ' data-inactive="1"' ?>><?= htmlspecialchars($src['name'], ENT_QUOTES) ?><?= $src['active'] ? '' : ' (비활성)' ?></option>
        <?php endforeach; ?>
    </select>
    <select id="filter-status" onchange="load(1)" aria-label="상태">
        <option value="active">활성 제품</option>
        <option value="inactive">비활성 제품</option>
        <option value="all">전체</option>
    </select>
    <select id="filter-spec" onchange="load(1)" aria-label="규격 정리" class="bk-hide">
        <option value="">규격: 전체</option>
        <option value="unread">규격 못 읽음(원문 그대로)</option>
        <option value="partial">일부는 상세 화면으로</option>
    </select>
    <select id="filter-syc-cat" onchange="load(1)" aria-label="카테고리" class="bk-hide">
        <option value="">전체 카테고리</option>
    </select>
    <select id="filter-cat" onchange="load(1)" aria-label="카테고리">
        <option value="">전체 카테고리</option>
        <?php foreach ($catGroups as $rootName => $mids): ?>
        <optgroup label="<?= htmlspecialchars($rootName, ENT_QUOTES) ?>">
            <?php foreach ($mids as $midName => $subs): ?>
            <?php foreach ($subs as $sub): ?>
            <option value="<?= (int)$sub['id'] ?>" data-slug="<?= htmlspecialchars((string) $sub['slug'], ENT_QUOTES) ?>"><?= htmlspecialchars($midName, ENT_QUOTES) ?> › <?= htmlspecialchars($sub['name'], ENT_QUOTES) ?></option>
            <?php endforeach; ?>
            <?php endforeach; ?>
        </optgroup>
        <?php endforeach; ?>
    </select>
    <input type="text" id="filter-q" placeholder="제품명 검색" oninput="debounce()">
</div>

<!-- 모든 업체(케이토목·상용콘크리트·업체 목록): 여러 상품 한 번에 활성/비활성 — 바꾸면 고객 화면(공통 분류)에 바로 반영(활성 = 보임, 2026-11-16) -->
<!-- 사이트 반영·전환 화면 상자는 뺐음(사용자 요청 2026-11-13). 기능 코드는 그대로 둠: app/syc_publish.php(반영·케이토목으로 되돌리기·전환), API public/api/admin/syc-catalog.php -->

<div class="syc-bulkbar" id="syc-bulkbar">
    <label><input type="checkbox" id="syc-chk-all" onchange="sycCheckAll(this.checked)">이 페이지 전체 선택</label>
    <span id="syc-sel-count" aria-live="polite">선택 0개</span>
    <button type="button" class="syc-all-link" id="syc-all-btn" onclick="sycSelectAllMatching(!sycAllMatching)" hidden></button>
    <button type="button" class="btn-sm btn-sm-edit" onclick="sycBulk(1)" disabled id="syc-bulk-on">활성화</button>
    <button type="button" class="btn-sm btn-sm-del" onclick="sycBulk(0)" disabled id="syc-bulk-off">비활성화</button>
</div>

<!-- 테이블 -->
<div class="card prod-table-wrap">
    <table class="adm-table">
        <thead>
            <tr>
                <th>이미지</th><th>제품명</th><th>업체</th><th>카테고리</th><th>규격</th>
                <th>매입가</th><th title="비회원·일반 고객에게 보이는 가격(판매가, 저장 값)">비회원가</th>
                <th title="매입가 × (1 + 개인 마진율) — 고객 화면과 같은 계산, 읽기 전용">개인회원가</th><th title="매입가 × (1 + 기업 마진율) — 고객 화면과 같은 계산, 읽기 전용">기업회원가</th>
                <th>상차수량</th><th>상태</th><th>관리</th>
            </tr>
        </thead>
        <tbody id="prod-tbody">
            <tr><td colspan="12" class="empty-row">불러오는 중...</td></tr>
        </tbody>
    </table>
</div>
<div class="pagination" id="pagination"></div>

<!-- 일괄 등록 모달: 엑셀 → 고른 업체 상품. 이미지는 ZIP 없이 엑셀의 이미지 경로 3칸(서버에 올려 둔 파일) — 2026-11-13 -->
<div id="bk-modal" class="modal-overlay">
    <div class="modal-box bk-box" role="dialog" aria-modal="true" aria-labelledby="bk-title">
        <div class="bk-h">
            <h3 id="bk-title">일괄 등록</h3>
            <button type="button" class="bk-x" aria-label="닫기" onclick="bkClose()">×</button>
        </div>
        <div id="bk-form">
            <div class="bk-b">
                <div class="bk-note" id="bk-note"></div>
                <div class="bk-tpl">
                    <button type="button" class="bk-norm-dl" onclick="bkTemplate()">엑셀 양식 내려받기(CSV)</button>
                    <button type="button" class="bk-norm-dl" onclick="bkCatCodes()">분류코드 목록 내려받기(CSV)</button>
                </div>
                <div class="bk-fld">
                    <div class="bk-fld-h">엑셀 파일<em>필수</em></div>
                    <div id="bk-ex"></div>
                </div>
            </div>
            <div class="bk-f">
                <span class="bk-hint" id="bk-hint"></span>
                <button type="button" class="btn btn-secondary" onclick="bkClose()">취소</button>
                <button type="button" class="btn btn-primary" id="bk-go" onclick="bkRegister()" disabled>등록하기</button>
            </div>
        </div>
        <div id="bk-running" class="bk-b bk-run bk-hide" role="status">
            <div style="font-size:15px;font-weight:700" id="bk-run-t">등록 중</div>
            <div class="bk-bar" style="height:8px"><div id="bk-run-bar"></div></div>
            <div style="font-size:12.5px;color:#555">이미지 저장 포함 · 창을 닫아도 계속됩니다</div>
        </div>
        <div id="bk-done" class="bk-hide">
            <div class="bk-b bk-done" role="status">
                <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#2E7D32" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="8 12.5 11 15.5 16 9.5"/></svg>
                <div class="bk-done-t" id="bk-done-t"></div>
                <div class="bk-done-s" id="bk-done-s"></div>
                <div class="bk-spec" id="bk-done-spec"></div>
            </div>
            <div class="bk-f" style="justify-content:flex-end;background:transparent">
                <button type="button" class="btn btn-primary" onclick="bkFinish()">확인</button>
            </div>
        </div>
    </div>
</div>
<input type="file" id="bk-ex-input" accept=".xlsx,.csv" class="bk-hide" onchange="bkPicked('ex', this.files[0]); this.value=''">

<!-- 등록/수정 모달 -->
<div id="prod-modal" class="modal-overlay">
    <div class="modal-box">
        <button class="modal-close" onclick="closeModal()">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
        <h3 id="modal-title">제품 등록</h3>
        <input type="hidden" id="f-id">

        <div class="form-field">
            <label>카테고리 *</label>
            <select id="f-cat">
                <option value="">선택하세요</option>
                <?php foreach ($catGroups as $rootName => $mids): ?>
                <optgroup label="<?= htmlspecialchars($rootName, ENT_QUOTES) ?>">
                    <?php foreach ($mids as $midName => $subs): ?>
                    <?php foreach ($subs as $sub): ?>
                    <option value="<?= (int)$sub['id'] ?>"><?= htmlspecialchars($midName, ENT_QUOTES) ?> › <?= htmlspecialchars($sub['name'], ENT_QUOTES) ?></option>
                    <?php endforeach; ?>
                    <?php endforeach; ?>
                </optgroup>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-2col">
            <div class="form-field">
                <label>제품명 *</label>
                <input type="text" id="f-name" placeholder="예) U형수로관 300x300">
            </div>
            <div class="form-field">
                <label>브랜드</label>
                <input type="text" id="f-brand" placeholder="선택사항">
            </div>
        </div>

        <div class="form-field">
            <label>규격 (spec)</label>
            <div class="spec-grid">
                <div class="sf"><span>규격</span><input type="text" id="f-sv" placeholder="예) 300x300"></div>
                <div class="sf"><span>단위</span><input type="text" id="f-su" placeholder="예) 개"></div>
                <div class="sf"><span>중량</span><input type="text" id="f-sw" placeholder="예) 50kg"></div>
                <div class="sf"><span>상차수량</span><input type="text" id="f-sl" placeholder="예) 32"></div>
                <div class="sf"><span>운반비예상</span><input type="text" id="f-sf" placeholder="예) 50,000"></div>
                <div class="sf"><span>설치비예상</span><input type="text" id="f-si" placeholder="예) 100,000"></div>
            </div>
        </div>

        <div class="form-field">
            <label for="f-cost">매입가 (원)</label>
            <input type="number" id="f-cost" placeholder="0" min="0">
        </div>
        <div class="form-2col">
            <div class="form-field">
                <label>B2B단가 (원) <small style="font-weight:400;color:#888">참고 — 고객 화면 가격에 쓰지 않음</small></label>
                <input type="number" id="f-pb2b" placeholder="0" min="0">
            </div>
            <div class="form-field">
                <label>판매가 (원) <small style="font-weight:400;color:#888">일반·비회원</small></label>
                <input type="number" id="f-pb2c" placeholder="0" min="0">
            </div>
        </div>

        <div class="img-slots">
            <div class="img-slots-h">이미지</div>
            <div class="img-slots-note">파일을 고르거나 끌어다 놓으면 서버에 올리고 경로를 채웁니다. 서버에 있는 파일 경로(/…)나 외부 주소를 직접 적어도 됩니다. [저장]을 눌러야 상품에 반영됩니다.</div>
            <?= admin_img_slots('f') ?>
        </div>

        <div class="form-2col">
            <div class="form-field" id="f-active-wrap" style="display:none">
                <label>상태<?= PRODUCT_ACTIVE_TOGGLE_ENABLED ? '' : ' <small style="font-weight:400;color:#888">(변경은 추후 지원)</small>' ?></label>
                <select id="f-active"<?= PRODUCT_ACTIVE_TOGGLE_ENABLED ? '' : ' disabled' ?>>
                    <option value="1">활성</option>
                    <option value="0">비활성</option>
                </select>
            </div>
        </div>

        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeModal()">취소</button>
            <button class="btn btn-primary" onclick="save()">저장</button>
        </div>
    </div>
</div>

<!-- 제품 1건 등록: 상용콘크리트·업체 목록 업체(syc_products, 비활성으로 저장) -->
<div id="syc-modal" class="modal-overlay">
    <div class="modal-box">
        <button class="modal-close" onclick="sycCreateClose()" aria-label="닫기">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
        <h3 id="sc-title">제품 등록</h3>
        <input type="hidden" id="sc-id">
        <div class="bk-note" style="margin-bottom:12px" id="sc-note-new">새 상품은 <strong>비활성</strong>으로 저장됩니다.</div>
        <div class="bk-note" style="margin-bottom:12px" id="sc-note-edit" hidden>저장하면 고객 화면에 바로 반영됩니다.</div>
        <div class="form-field">
            <label for="sc-cat">카테고리 *</label>
            <select id="sc-cat" onchange="scDimsRender()"><option value="">선택하세요</option></select>
        </div>
        <div class="form-2col">
            <div class="form-field"><label for="sc-name">제품명 *</label><input type="text" id="sc-name" maxlength="160"></div>
            <div class="form-field"><label for="sc-brand">업체명</label><input type="text" id="sc-brand" maxlength="100"></div>
        </div>
        <div class="form-2col">
            <div class="form-field"><label for="sc-spec">규격</label><input type="text" id="sc-spec" maxlength="180" placeholder="예) 300*300*2000"></div>
            <div class="form-field"><label for="sc-code">모델 코드</label><input type="text" id="sc-code" maxlength="30"></div>
        </div>
        <div class="form-2col">
            <div class="form-field"><label for="sc-opt">옵션</label><input type="text" id="sc-opt" maxlength="160"></div>
            <div class="form-field"><label for="sc-unit">단위</label><input type="text" id="sc-unit" maxlength="20" placeholder="예) 본"></div>
        </div>
        <!-- 고객 화면 규격(2026-11-24): 업체 원본 분류에 이름표가 없는 업체 상품 — 고객 화면 분류 이름표로 어떻게 읽히는지 보고, 못 읽으면 직접 적기 -->
        <div class="sc-std" id="sc-std" hidden>
            <div class="img-slots-h">고객 화면 규격</div>
            <div class="sc-std-st" id="sc-std-st"></div>
            <div class="sc-dims" id="sc-std-dims"></div>
            <div class="sc-std-read" id="sc-std-read"></div>
            <button type="button" class="sc-std-btn" onclick="scStdPreview()">규격 다시 읽기</button>
        </div>
        <!-- 세부 치수: 고른 분류의 칸(이름표 — 일괄 등록 엑셀의 치수 칸과 같음). 분류를 바꾸면 칸이 바뀌고 같은 칸 값은 그대로 -->
        <div class="sc-dims-box" id="sc-dims-box">
            <div class="img-slots-h">세부 치수</div>
            <div class="img-slots-note" id="sc-dims-note">분류를 고르면 그 분류의 치수 칸이 나옵니다. 상세 화면 '세부 치수'와 목록 '규격(치수)' 필터에 쓰입니다.</div>
            <div class="sc-dims" id="sc-dims"></div>
        </div>
        <div class="form-2col">
            <div class="form-field"><label for="sc-weight">중량(kg)</label><input type="number" id="sc-weight" min="0" step="0.01"></div>
            <div class="form-field"><label for="sc-cost">매입가 (원)</label><input type="number" id="sc-cost" min="0" placeholder="0"></div>
        </div>
        <div class="form-2col">
            <div class="form-field"><label for="sc-pb2c">판매가 (원) <small style="font-weight:400;color:#888">일반·비회원</small></label><input type="number" id="sc-pb2c" min="0" placeholder="0"></div>
            <div class="form-field"><label for="sc-pb2b">B2B단가 (원) <small style="font-weight:400;color:#888">참고</small></label><input type="number" id="sc-pb2b" min="0" placeholder="0"></div>
        </div>
        <div class="form-field"><label for="sc-desc">설명</label><textarea id="sc-desc" rows="3" style="width:100%;border:1px solid #e8eaed;border-radius:4px;padding:8px;font-family:inherit"></textarea></div>
        <div class="img-slots">
            <div class="img-slots-h">이미지</div>
            <div class="img-slots-note">파일을 고르거나 끌어다 놓으면 서버에 올리고 경로를 채웁니다. 서버에 있는 파일 경로(/…)나 외부 주소를 직접 적어도 됩니다. [저장]을 눌러야 상품에 반영됩니다.</div>
            <?= admin_img_slots('sc') ?>
        </div>
        <div class="form-field" id="sc-active-wrap" hidden>
            <label for="sc-active">상태</label>
            <select id="sc-active"<?= PRODUCT_ACTIVE_TOGGLE_ENABLED ? '' : ' disabled' ?>><option value="1">활성</option><option value="0">비활성</option></select>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="sycCreateClose()">취소</button>
            <button class="btn btn-primary" id="sc-save" onclick="sycCreateSave()">저장(비활성)</button>
        </div>
    </div>
</div>

<script>
const API = '/api/admin/products.php';
const ACTIVE_TOGGLE = <?= PRODUCT_ACTIVE_TOGGLE_ENABLED ? 'true' : 'false' ?>;   // 활성/비활성 바꾸기(2026-11-16 다시 켬 — 활성 = 고객 화면에 보임)
// 원본을 바꾼 뒤 고객 화면 반영이 실패하면(공통 분류 DB 반영 전 등) 알림 — 원본 저장은 끝난 상태
function pubWarn(d) { if (d && d.publish_error) alert('고객 화면 반영 안 됨: ' + d.publish_error); }
const ACTIVE_OFF_MSG = <?= json_encode(PRODUCT_ACTIVE_TOGGLE_OFF_MSG, JSON_UNESCAPED_UNICODE) ?>;
const TPL_COLS = <?= json_encode($tplCols, JSON_UNESCAPED_UNICODE) ?>;
// 업체 엑셀 칸 맞추기(2026-11-23): 고를 수 있는 칸과 이름(가격 칸은 자동으로 짐작하지 않음 — 직접 고름)
const BK_COL_KEYS = <?= json_encode(syc_bulk_mappable_keys(), JSON_UNESCAPED_UNICODE) ?>;
const BK_COL_LABEL = <?= json_encode($tplLabels + ['category_name' => '업체 분류명', 'category_group' => '업체 중분류', 'category_top' => '업체 대분류'], JSON_UNESCAPED_UNICODE) ?>;
let curPage = 1, debTimer;

function debounce() { clearTimeout(debTimer); debTimer = setTimeout(() => load(1), 380); }

const SYC_API = '/api/admin/syc-products.php';
// 고른 업체: store = 'products'(케이토목, 고객용 상품 표) | 'syc'(상용콘크리트·업체 목록 업체, 원본 표 — 출처 코드로 구분)
function srcOpt() { const s = document.getElementById('filter-source'); return s.options[s.selectedIndex]; }
function srcCode() { return document.getElementById('filter-source').value; }
function srcName() { return srcOpt()?.textContent.trim() || ''; }
function isSyc() { return srcOpt()?.dataset.store === 'syc'; }
function isAll() { return srcOpt()?.dataset.store === 'all'; }   // 모든 업체: 고객용 상품 표 전체(API source=all)

let sycCatsLoaded = false;
async function sourceChanged() {
    const syc = isSyc();
    document.getElementById('filter-cat').classList.toggle('bk-hide', syc);
    document.getElementById('filter-syc-cat').classList.toggle('bk-hide', !syc);
    document.getElementById('filter-spec').classList.toggle('bk-hide', !syc);
    if (!syc) document.getElementById('filter-spec').value = '';
    // 모든 업체: 일괄 등록·제품 등록은 업체를 고른 뒤(덮어쓰기는 업체 안에서만)
    ['btn-bulk', 'btn-create'].forEach(id => {
        const b = document.getElementById(id);
        b.disabled = isAll();
        b.title = isAll() ? '업체를 먼저 고르세요' : '';
    });
    document.getElementById('bk-banner').hidden = true;
    if (syc && !sycCatsLoaded) {
        const d = await fetch(`${SYC_API}?action=categories`).then(r => r.json()).catch(() => ({ok:false}));
        if (d.ok) {
            const groups = {};
            d.categories.forEach(c => (groups[c.group_name] ??= []).push(c));
            document.getElementById('filter-syc-cat').innerHTML = '<option value="">전체 카테고리</option>' +
                Object.entries(groups).map(([g, cs]) => `<optgroup label="${x(g)}">${cs.map(c => `<option value="${c.id}">${x(c.name)}</option>`).join('')}</optgroup>`).join('');
            sycCatsLoaded = true;
        }
    }
    load(1);
}

async function load(page) {
    curPage = page;
    const syc    = isSyc();
    const status = document.getElementById('filter-status').value;
    const catId  = document.getElementById(syc ? 'filter-syc-cat' : 'filter-cat').value;
    const q      = document.getElementById('filter-q').value;
    const spec   = syc ? document.getElementById('filter-spec').value : '';
    document.getElementById('prod-tbody').innerHTML = '<tr><td colspan="12" class="empty-row">불러오는 중...</td></tr>';
    const r = await fetch(`${syc ? SYC_API : API}?source=${encodeURIComponent(srcCode())}&status=${status}&cat_id=${catId}&q=${encodeURIComponent(q)}&spec=${spec}&page=${page}`);
    // 오류는 200 + ok:false + error 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
    const d = await r.json().catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    if (!d.ok) { alert(d.error); return; }
    sycTotal = d.total; sycAllMatching = false;
    sycFilter = {source: srcCode(), status, cat_id: catId, q, spec};
    if (syc) renderSyc(d.products); else render(d.products);
    sycSelCount();
    renderPaging(d.total, d.limit, page);
}

// 개인회원가·기업회원가: 서버가 고객 화면과 같은 계산으로 보냄(읽기 전용, 2026-11-17 B안). 0 = 견적문의
function memberCells(p) {
    const f = v => +v ? Number(v).toLocaleString() + '원' : '-';
    return `<td style="font-size:13px" class="pt-calc">${f(p.price_customer)}</td><td style="font-size:13px" class="pt-calc">${f(p.price_corporate)}</td>`;
}

// 상용콘크리트 목록: 썸네일이 없으면 기존 빈 이미지 표시(.prod-no-img) 그대로
function renderSyc(rows) {
    const tb = document.getElementById('prod-tbody');
    if (!rows.length) { tb.innerHTML = '<tr><td colspan="12" class="empty-row">제품이 없습니다.</td></tr>'; return; }
    tb.innerHTML = rows.map(p => {
        const active = p.is_active == 1;
        return `<tr>
            <td>${(p.image_thumb_file || p.image_file) ? `<img src="${x(p.image_thumb_file || p.image_file)}" class="prod-img-thumb" alt="">` : '<span class="prod-no-img"></span>'}</td>
            <td style="font-weight:600;color:#1a2035">${x(p.name)}${p.brand ? `<span class="syc-brand">${x(p.brand)}</span>` : ''}</td>
            <td style="font-size:12px;white-space:nowrap">${x(srcName())}</td>
            <td style="font-size:12px;color:#888">${x(p.cat_name)}</td>
            <td style="font-size:12px;max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${x(p.spec)}">${x(p.spec || '-')}${SPEC_ST[p.spec_state] ? `<br><span class="spec-st spec-st-${p.spec_state}">${SPEC_ST[p.spec_state]}</span>` : ''}</td>
            <td style="font-size:13px;color:#004EA1">${+p.cost_price ? Number(p.cost_price).toLocaleString()+'원' : '-'}</td>
            <td style="font-size:13px">${+p.price_b2c ? Number(p.price_b2c).toLocaleString()+'원' : '-'}</td>
            ${memberCells(p)}
            <td style="font-size:12px">-</td>
            <td><span class="badge ${active?'badge-on':'badge-off'}">${active?'활성':'비활성'}</span></td>
            <td style="white-space:nowrap">
                <label class="syc-sel"><input type="checkbox" class="syc-chk" value="${+p.id}" aria-label="${x(p.name)} ${x(p.spec)} 선택" onchange="sycSelCount()"></label>
                <button class="btn-sm btn-sm-edit" onclick="sycEditOpen(srcCode(), srcName(), {id: ${+p.id}})">수정</button>
                <button class="btn-sm ${active?'btn-sm-del':'btn-sm-edit'}" style="margin-left:4px" onclick="sycToggle(${+p.id}, ${active?0:1})"${ACTIVE_TOGGLE ? '' : ` disabled title="${x(ACTIVE_OFF_MSG)}"`}>${active?'비활성으로':'활성으로'}</button>
            </td>
        </tr>`;
    }).join('');
}

// 선택(모든 업체): 이 페이지 체크 + '검색 결과 전체 N개 선택'(모든 페이지, 지금 목록 조건 그대로 — 서버가 같은 조건으로 바꿈)
// 케이토목 → API(bulk_toggle·set_active_filter), 상용콘크리트·업체 → SYC_API(set_active·set_active_filter)
let sycTotal = 0, sycFilter = null, sycAllMatching = false;
function sycSelCount() {
    const all = document.querySelectorAll('.syc-chk');
    const n = document.querySelectorAll('.syc-chk:checked').length;
    const pageAll = all.length > 0 && n === all.length;
    if (!pageAll) sycAllMatching = false;            // 하나라도 해제하면 '전체 선택'도 풀림
    const shown = sycAllMatching ? sycTotal : n;
    document.getElementById('syc-sel-count').textContent = sycAllMatching ? `검색 결과 전체 ${shown.toLocaleString()}개 선택됨` : `선택 ${n}개`;
    document.getElementById('syc-bulkbar').classList.toggle('syc-all-on', sycAllMatching);
    document.getElementById('syc-bulk-on').disabled = document.getElementById('syc-bulk-off').disabled = shown === 0 || !ACTIVE_TOGGLE;
    // 상태 드롭다운: 비활성 제품 → '활성화'만, 활성 제품 → '비활성화'만, 전체 → 둘 다
    const st = document.getElementById('filter-status').value;
    document.getElementById('syc-bulk-on').hidden  = st === 'active';
    document.getElementById('syc-bulk-off').hidden = st === 'inactive';
    document.getElementById('syc-chk-all').checked = pageAll;
    const btn = document.getElementById('syc-all-btn');
    btn.hidden = !(pageAll && sycTotal > all.length);    // 여러 페이지일 때만
    btn.textContent = sycAllMatching ? '선택 해제' : `검색 결과 전체 ${sycTotal.toLocaleString()}개 선택`;
}
function sycCheckAll(on) {
    document.querySelectorAll('.syc-chk').forEach(c => { c.checked = on; });
    sycSelCount();
}
function sycSelectAllMatching(on) {
    sycAllMatching = on;
    sycCheckAll(on);
}
async function sycBulk(val) {
    const word = val ? '활성' : '비활성';
    if (sycAllMatching) {
        if (!confirm(`검색 결과 전체 ${sycTotal.toLocaleString()}개(모든 페이지)를 ${word}으로 바꿀까요?`)) return;
        sycRowsBusy([...document.querySelectorAll('.syc-chk')].map(c => +c.value), val); sycBulkBusy(true);
        apToast(`${sycTotal.toLocaleString()}개를 ${word}으로 바꾸는 중…`);
        const r = await fetch(isSyc() ? SYC_API : API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'set_active_filter', filter:sycFilter, expect:sycTotal, is_active:val})});
        const d = await r.json().catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
        if (!d.ok) { apToast(d.error, true); load(curPage); return; }
        pubWarn(d);
        apToast(`${sycTotal.toLocaleString()}개를 ${word}으로 바꿨습니다.`);
        load(1);
        return;
    }
    const ids = [...document.querySelectorAll('.syc-chk:checked')].map(c => +c.value);
    if (!ids.length) return;
    if (!confirm(`선택한 ${ids.length}개를 ${word}으로 바꿀까요?`)) return;
    await sycToggle(ids, val);
}

// 처리 중 표시: 누른 줄을 흐리게 + 상태 칸 '바꾸는 중…' + 버튼 잠금(고객 화면 반영까지 몇 초 걸림), 끝나면 알림
let apToastTimer;
function apToast(msg, err) {
    let el = document.getElementById('ap-toast');
    if (!el) { el = document.createElement('div'); el.id = 'ap-toast'; el.setAttribute('role', 'status'); el.setAttribute('aria-live', 'polite'); document.body.appendChild(el); }
    el.className = 'ap-toast' + (err ? ' is-error' : ''); el.textContent = msg; el.hidden = false;
    clearTimeout(apToastTimer); apToastTimer = setTimeout(() => { el.hidden = true; }, 2600);
}
function sycRowsBusy(ids, val) {
    const set = new Set(ids.map(Number));
    const rows = [...document.querySelectorAll('.syc-chk')].filter(c => set.has(+c.value)).map(c => c.closest('tr'));
    rows.forEach(tr => {
        tr.classList.add('row-busy'); tr.setAttribute('aria-busy', 'true');
        tr.querySelectorAll('button, input').forEach(el => { el.disabled = true; });
        const b = [...tr.querySelectorAll('button')].find(el => /활성으로$/.test(el.textContent.trim()));
        if (b) b.innerHTML = '<span class="busy-dot" aria-hidden="true"></span>바꾸는 중…';
    });
}
function sycBulkBusy(on) {
    ['syc-bulk-on', 'syc-bulk-off'].forEach(id => { const b = document.getElementById(id); if (b) b.disabled = on || !document.querySelector('.syc-chk:checked'); });
}
async function sycToggle(id, val) {
    const ids = Array.isArray(id) ? id : [id];
    const syc = isSyc();
    sycRowsBusy(ids, val); sycBulkBusy(true);
    const r = await fetch(syc ? SYC_API : API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action: syc ? 'set_active' : 'bulk_toggle', ids, is_active:val, source: srcCode()})}).catch(() => null);
    const d = r ? await r.json().catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'})) : {ok:false, error:'서버에 연결하지 못했습니다. 잠시 후 다시 시도해 주세요.'};
    if (!d.ok) { apToast(d.error, true); load(curPage); return; }
    pubWarn(d);
    apToast(`${ids.length > 1 ? ids.length + '개를 ' : ''}${val ? '활성' : '비활성'}으로 바꿨습니다.`);
    load(curPage);
}

/* ── 일괄 등록 ── 상태: empty → busy(올리는 중) → done(검증 완료) | err */
const bk = {ex: {state:'empty'}};
const BK_IC = {
    ex: '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/></svg>'
};
const BK_LABEL = {ex: ['엑셀 파일(csv, xlsx)을 끌어다 놓거나', '엑셀 파일']};
function bkSize(n) { return n >= 1048576 ? (n/1048576).toFixed(1)+' MB' : Math.max(1, Math.round(n/1024))+' KB'; }

// 일괄 등록 대상 = 지금 고른 업체(덮어쓰기도 그 업체 안에서만). 케이토목은 고객용 상품 표, 이미지 ZIP 없음(이미지 주소 칸)
function bkApi() { return isSyc() ? SYC_API : API; }
function bkOpen() {
    bk.ex = {state:'empty'}; bk.norm = true;   // 자동 정리 기본 켬
    bk.src = srcCode(); bk.srcName = srcName(); bk.syc = isSyc();
    if (bk.syc && !bk.std) fetch(`${SYC_API}?action=categories`).then(r => r.json()).then(d => { if (d.ok) { bk.std = d.std || []; bk.stdPath = Object.fromEntries(bk.std.map(c => [c.slug, c.path])); bkRender(); } }).catch(() => {});
    document.getElementById('bk-title').textContent = `${bk.srcName} 일괄 등록`;
    document.getElementById('bk-note').innerHTML = `엑셀을 올리면 <strong>${x(bk.srcName)}</strong> 상품을 한 번에 등록합니다. 새 상품은 <strong>비활성</strong>으로 저장됩니다.`
        + ` 이미 있는 상품은 엑셀 값으로 고칩니다(활성 상태 그대로) — 같은 상품 = 출처ID, 출처ID가 없으면 제품명·규격${bk.syc ? '·옵션' : ''}이 같은 상품. <strong>다른 업체 상품은 바뀌지 않습니다.</strong>`
        + (bk.syc ? `<br><strong>업체에서 받은 엑셀을 그대로 올려도 됩니다</strong> — 머리글로 칸을 맞추고(<strong>칸 맞추기</strong>), 분류코드가 비어 있으면 업체 분류명·상품명으로 고객 화면 분류를 추천합니다(<strong>분류 정하기</strong> — 노란 줄·빨간 줄만 확인). 고친 내용은 이 업체용으로 기억합니다. 가격 칸은 자동으로 맞추지 않으니 직접 고르세요.` : '')
        + `<br>이미지: 엑셀의 <strong>썸네일·상세·규격 이미지 url 경로</strong> 칸에 서버에 올려 둔 파일 경로(/로 시작) 또는 외부 주소를 적습니다. 서버에서 못 찾은 이미지는 빈칸으로 두고(기존 이미지는 그대로) 알려 드립니다.`;
    ['bk-running','bk-done'].forEach(id => document.getElementById(id).classList.add('bk-hide'));
    document.getElementById('bk-form').classList.remove('bk-hide');
    bkRender();
    document.getElementById('bk-modal').classList.add('open');
}
function bkClose() {
    if (!document.getElementById('bk-running').classList.contains('bk-hide')) { document.getElementById('bk-modal').classList.remove('open'); return; }
    bk.ex.xhr?.abort();
    document.getElementById('bk-modal').classList.remove('open');
}

function bkRender() {
    ['ex'].forEach(k => {
        const s = bk[k], el = document.getElementById('bk-' + k);
        if (s.state === 'empty') {
            el.innerHTML = `<button type="button" class="bk-drop" data-k="${k}" onclick="document.getElementById('bk-${k}-input').click()">
                <span style="color:#004EA1">${BK_IC[k]}</span><span class="bk-drop-t">${BK_LABEL[k][0]}</span><span class="bk-drop-btn">파일 선택</span></button>`;
            const drop = el.firstElementChild;
            drop.addEventListener('dragover', e => { e.preventDefault(); drop.classList.add('over'); });
            drop.addEventListener('dragleave', () => drop.classList.remove('over'));
            drop.addEventListener('drop', e => { e.preventDefault(); drop.classList.remove('over'); bkPicked(k, e.dataTransfer.files[0]); });
            return;
        }
        const busy = s.state === 'busy', cls = s.state === 'done' ? ' done' : (s.state === 'err' ? ' err' : '');
        let sub = bkSize(s.size), st = '';
        if (busy) st = s.pct < 100 ? `업로드 중 ${s.pct}%` : '확인 중…';
        else if (s.state === 'done') sub += k === 'ex' ? ` · ${Number(s.rows).toLocaleString()}행 업로드 완료` : ` · 이미지 파일 ${Number(s.images).toLocaleString()}개 업로드 완료`;
        else sub += ' · ' + s.error;
        el.innerHTML = `<div class="bk-file${cls}"><span class="bk-ic">${BK_IC[k]}</span><span class="bk-ft"><b>${x(s.name)}</b><span>${x(sub)}</span></span>`
            + (st ? `<span class="bk-st">${st}</span>` : '')
            + `<button type="button" class="bk-fx" aria-label="${BK_LABEL[k][1]} ${busy?'업로드 취소':'파일 삭제'}" onclick="bkClear('${k}')">×</button></div>`
            + (busy ? `<div class="bk-bar" role="progressbar" aria-label="${BK_LABEL[k][1]} 업로드 진행률" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${s.pct}"><div style="width:${s.pct}%"></div></div>` : '')
            + (k === 'ex' && s.state !== 'busy' ? bkAutoHtml(s) : '')
            + (s.errors?.length ? `<ul class="bk-errs">${s.errors.map(e => `<li>${x(e)}</li>`).join('')}${s.errorCount > s.errors.length ? `<li>…외 ${s.errorCount - s.errors.length}행</li>` : ''}</ul>` : '')
            + (s.imgWarn?.length ? `<ul class="bk-norm-warn"><li><b>서버에서 못 찾은 이미지 ${Number(s.imgWarnCount).toLocaleString()}건</b> — 등록은 되고 그 이미지만 빈칸(기존 이미지는 그대로)</li>${s.imgWarn.map(w => `<li>${x(w)}</li>`).join('')}${s.imgWarnCount > s.imgWarn.length ? `<li>…외 ${s.imgWarnCount - s.imgWarn.length}건</li>` : ''}</ul>` : '')
            + (k === 'ex' && s.state === 'done' ? bkNormHtml(s.normalize) : '');
    });
    const exOk = bk.ex.state === 'done', ready = exOk;
    let hint = '';
    if (bk.ex.state === 'err') hint = bk.ex.groups?.some(g => g.how === 'none') ? "'분류 정하기'에서 빨간 줄의 분류를 고르면 등록할 수 있습니다." : '엑셀 오류를 고친 뒤 다시 올려 주세요.';
    else if (!exOk) hint = '엑셀 파일을 올리면 등록할 수 있습니다.';
    document.getElementById('bk-hint').textContent = hint;
    const go = document.getElementById('bk-go');
    go.disabled = !ready;
    go.textContent = exOk ? `${Number(bk.ex.rows).toLocaleString()}건 등록하기` : '등록하기';
}

// 자동 정리 미리보기: 서버가 등록 때와 같은 규칙으로 계산한 '바뀌는 곳'. 끄면 엑셀 그대로 등록
const BK_FIELD = {category_slug:'분류코드', name:'상품명', spec:'규격', spec_code:'모델 코드', spec_option:'옵션', dim_a_w:'부속 폭', dim_a_l:'부속 길이', dim_a_t:'부속 두께',
    dim_a2_w:'부속2 폭', dim_a2_l:'부속2 길이', dim_a2_t:'부속2 두께', dim_x1:'기타 x1', dim_x2:'기타 x2', dim_t:'두께'};
const bkV = v => v === null || v === undefined || v === '' ? '(빈칸)' : String(v);
function bkNormHtml(n) {
    if (!n) return '';
    if (!n.changes) return `<div class="bk-norm"><b>자동 정리</b><span>정리할 곳이 없습니다 — 엑셀이 사이트 표기(품명·모델 코드·옵션·치수·분류)에 이미 맞습니다.</span></div>`;
    const on = bk.norm !== false;
    const rows = n.items.slice(0, 200).map(c => `<tr><td>${x(c.id)}</td><td>${x(c.name)}</td><td>${x(BK_FIELD[c.field] || c.field)}</td><td><del>${x(bkV(c.before))}</del> → <ins>${x(bkV(c.after))}</ins></td><td>${x(c.rule)}</td></tr>`).join('');
    return `<div class="bk-norm" role="group" aria-labelledby="bk-norm-t">
        <label class="bk-norm-on" id="bk-norm-t"><input type="checkbox" ${on ? 'checked' : ''} onchange="bk.norm = this.checked; bkRender()">등록 전에 자동 정리 (권장)</label>
        <span>${on ? '' : '<b style="color:#c62828">끔 — 엑셀 값 그대로 등록합니다.</b> '}업체 표기를 사이트 표기로 고칩니다: 상품 <b>${n.changed_rows.toLocaleString()}</b>개, <b>${n.changes.toLocaleString()}</b>곳.</span>
        <div class="bk-norm-chips">${Object.entries(n.by_rule).map(([k, v]) => `<span>${x(k)} ${Number(v).toLocaleString()}</span>`).join('')}</div>
        ${n.warning_count ? `<ul class="bk-norm-warn">${n.warnings.map(w => `<li>${x(w)}</li>`).join('')}${n.warning_count > n.warnings.length ? `<li>…외 ${n.warning_count - n.warnings.length}건</li>` : ''}</ul>` : ''}
        <details><summary>바뀌는 곳 보기${n.changes > 200 ? ' (앞 200곳)' : ''}</summary>
          <div class="bk-norm-tbl"><table><thead><tr><th>출처ID</th><th>상품명(원래)</th><th>칸</th><th>원래 → 정리</th><th>규칙</th></tr></thead><tbody>${rows}</tbody></table></div>
        </details>
        <button type="button" class="bk-norm-dl" onclick="bkNormCsv()">정리 내역 전체 내려받기(CSV)</button>
    </div>`;
}
function bkNormCsv() {
    const n = bk.ex.normalize; if (!n) return;
    const q = v => '"' + bkV(v).replace(/"/g, '""') + '"';
    const lines = [['출처ID', '상품명(원래)', '칸', '원래', '정리', '규칙'].map(q).join(',')]
        .concat(n.items.map(c => [c.id, c.name, BK_FIELD[c.field] || c.field, c.before, c.after, c.rule].map(q).join(',')));
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['\ufeff' + lines.join('\r\n')], {type: 'text/csv;charset=utf-8'}));
    a.download = 'syc-normalize-' + new Date().toISOString().slice(0, 10).replace(/-/g, '') + '.csv';   // 영문 이름(한글 이름은 일부 브라우저가 'download' 로 바꿈)
    document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}

function bkPicked(k, file) {
    if (!file) return;
    bk[k].xhr?.abort();
    const s = bk[k] = {state:'busy', name:file.name, size:file.size, pct:0};
    const fd = new FormData();
    fd.append('action', k === 'ex' ? 'stage_excel' : 'stage_zip');
    fd.append('source', bk.src);
    if (bk.syc && k === 'ex') { fd.append('mapping', JSON.stringify(bkLsGet('map'))); fd.append('cats', JSON.stringify(bkLsGet('cats'))); }
    fd.append('file', file);
    const xhr = s.xhr = new XMLHttpRequest();
    xhr.open('POST', bk.syc ? SYC_API : API);
    xhr.upload.onprogress = e => { if (e.lengthComputable && bk[k] === s) { s.pct = Math.floor(e.loaded / e.total * 100); bkRender(); } };
    xhr.onload = () => {
        if (bk[k] !== s) return;
        let d; try { d = JSON.parse(xhr.responseText); } catch (e) { d = {ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}; }
        bkApplyStage(s, d);
        bkRender();
    };
    xhr.onerror = () => { if (bk[k] === s) { Object.assign(s, {state:'err', error:'업로드에 실패했습니다.'}); bkRender(); } };
    xhr.send(fd);
    bkRender();
}

// 검사 결과 → 화면 상태(처음 올릴 때·칸/분류를 고쳐 다시 검사할 때 같음)
function bkApplyStage(s, d) {
    if (!d.ok) { Object.assign(s, {state:'err', error:d.error, errors:null}); return; }
    const base = {rows:d.rows, normalize:d.normalize || null, imgWarn:d.image_warnings || [], imgWarnCount:d.image_warning_count || 0,
                  columns:d.columns || null, groups:d.cat_groups || [], groupCount:d.cat_group_count || 0, skipped:d.skipped || 0};
    if (d.error_count > 0) Object.assign(s, base, {state:'err', error:`오류 ${d.error_count}행`, errors:d.errors, errorCount:d.error_count});
    else Object.assign(s, base, {state:'done', errors:null, errorCount:0});
}

// 업체 엑셀 자동 정리(2026-11-23): 칸 맞추기·분류 고르기를 업체별로 이 브라우저에 기억(다음에 같은 업체 엑셀을 올리면 그대로)
function bkLsKey(kind) { return `tomok.bulk.${kind}.${bk.src}`; }
function bkLsGet(kind) { try { const v = JSON.parse(localStorage.getItem(bkLsKey(kind)) || '{}'); return v && typeof v === 'object' ? v : {}; } catch (e) { return {}; } }
function bkLsSet(kind, v) { try { localStorage.setItem(bkLsKey(kind), JSON.stringify(v)); } catch (e) {} }
async function bkRestage() {
    const s = bk.ex;
    Object.assign(s, {state:'busy', pct:100});
    bkRender();
    const d = await fetch(SYC_API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'restage', mapping:bkLsGet('map'), cats:bkLsGet('cats')})})
        .then(r => r.json()).catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    if (bk.ex !== s) return;
    bkApplyStage(s, d);
    bkRender();
}
function bkColPick(i, key) { const c = bk.ex.columns[i], m = bkLsGet('map'); m[c.header] = key; bkLsSet('map', m); bkRestage(); }
function bkCatPick(i, slug) { const g = bk.ex.groups[i], m = bkLsGet('cats'); if (slug === '') delete m[g.key]; else m[g.key] = slug; bkLsSet('cats', m); bkRestage(); }
function bkAutoReset() { if (!confirm('이 업체용으로 기억한 칸 맞추기·분류 고르기를 지우고 자동 짐작으로 되돌릴까요?')) return; bkLsSet('map', {}); bkLsSet('cats', {}); bkRestage(); }
function bkCatFill(sel) {   // 분류 목록(200여 개)은 고를 때만 채움(묶음이 많아도 창이 가볍게)
    if (sel.dataset.filled || !bk.std) return;
    const cur = sel.value;
    sel.innerHTML = `<option value="">(추천대로)</option><option value="-">등록 안 함</option>` + bk.std.map(c => `<option value="${x(c.slug)}">${x(c.path)}</option>`).join('');
    sel.value = cur; sel.dataset.filled = '1';
}
const BK_HOW = {exact:'양식 칸', alias:'짐작', manual:'직접 고름', none:'안 씀', sure:'확실', check:'확인 필요', skip:'등록 안 함'};
function bkHow(h, none) { return `<span class="bk-how bk-how-${h === 'none' && none ? 'none' : (h === 'none' ? 'off' : h)}">${h === 'none' && none ? none : BK_HOW[h]}</span>`; }
function bkAutoHtml(s) {
    if (!bk.syc || !s.columns) return '';
    const cols = s.columns, noName = !cols.some(c => c.key === 'name');
    const colRows = cols.map((c, i) => `<tr><td>${x(c.header || '(빈 머리글)')}</td>
        <td><select aria-label="${x(c.header)} → 칸" onchange="bkColPick(${i}, this.value)"><option value="">(사용 안함)</option>${BK_COL_KEYS.map(k => `<option value="${k}"${k === c.key ? ' selected' : ''}>${x(BK_COL_LABEL[k] || k)}</option>`).join('')}</select></td>
        <td>${bkHow(c.how)}${c.note ? `<br><small>${x(c.note)}</small>` : ''}</td></tr>`).join('');
    const nUsed = cols.filter(c => c.key).length, nGuess = cols.filter(c => c.how === 'alias').length;
    let html = `<div class="bk-norm bk-auto"><b>칸 맞추기</b>
        <span>엑셀 머리글 ${cols.length}개 중 <b>${nUsed}</b>개를 씁니다${nGuess ? ` (이름으로 짐작한 칸 ${nGuess}개 — 맞는지 보세요)` : ''}. 가격 칸은 짐작하지 않습니다. 필요하면 직접 고르세요.</span>
        ${noName ? `<ul class="bk-norm-warn"><li><b>상품명 칸을 찾지 못했습니다</b> — 아래에서 상품명 칸을 골라 주세요.</li></ul>` : ''}
        <details${noName || nGuess ? ' open' : ''}><summary>칸 맞추기 보기·고치기</summary>
          <div class="bk-norm-tbl"><table><thead><tr><th>엑셀 머리글</th><th>넣을 칸</th><th>상태</th></tr></thead><tbody>${colRows}</tbody></table></div>
        </details></div>`;
    const gs = s.groups || [];
    if (gs.length) {
        const cnt = h => gs.filter(g => g.how === h).length;
        const row = (g, i) => `<tr class="bk-row-${g.how}"><td>${x(g.key)}</td><td>${x(g.sample)}</td><td style="text-align:right">${Number(g.count).toLocaleString()}</td>
            <td><select aria-label="${x(g.key)} 분류" onfocus="bkCatFill(this)" onpointerdown="bkCatFill(this)" onchange="bkCatPick(${i}, this.value)">
                <option value="${g.how === 'manual' || g.how === 'skip' ? x(g.slug) : ''}" selected>${g.how === 'skip' ? '등록 안 함' : (g.slug ? x(bk.stdPath?.[g.slug] || g.slug) : '— 골라 주세요 —')}</option></select></td>
            <td>${bkHow(g.how, '못 정함')}</td></tr>`;
        const head = `<thead><tr><th>업체 분류(묶음)</th><th>예시 상품</th><th>상품 수</th><th>고객 화면 분류</th><th>상태</th></tr></thead>`;
        const todo = gs.map((g, i) => [g, i]).filter(([g]) => g.how !== 'sure'), sure = gs.map((g, i) => [g, i]).filter(([g]) => g.how === 'sure');
        html += `<div class="bk-norm bk-auto"><b>분류 정하기</b>
            <span>분류코드가 빈 상품을 업체 분류명·상품명으로 고객 화면 분류에 넣습니다. 묶음 ${s.groupCount.toLocaleString()}개: 
              ${bkHow('sure')} ${cnt('sure')} · ${bkHow('check')} ${cnt('check')} · ${bkHow('none', '못 정함')} ${cnt('none')}${cnt('manual') ? ` · ${bkHow('manual')} ${cnt('manual')}` : ''}${cnt('skip') ? ` · ${bkHow('skip')} ${cnt('skip')} (상품 ${Number(s.skipped).toLocaleString()}건 제외)` : ''}.
              <b>노란 줄·빨간 줄</b>만 보고 맞는 분류를 고르세요. 맞는 분류가 없거나 취급하지 않는 상품은 '등록 안 함'.</span>
            ${todo.length ? `<div class="bk-norm-tbl"><table>${head}<tbody>${todo.map(([g, i]) => row(g, i)).join('')}</tbody></table></div>` : ''}
            ${sure.length ? `<details><summary>이름이 같은 분류(확실) ${sure.length}개 보기</summary><div class="bk-norm-tbl"><table>${head}<tbody>${sure.map(([g, i]) => row(g, i)).join('')}</tbody></table></div></details>` : ''}
            ${s.groupCount > gs.length ? `<span>묶음이 많아 앞 ${gs.length}개만 보입니다.</span>` : ''}
            </div>`;
    }
    html += `<button type="button" class="bk-norm-dl" onclick="bkAutoReset()">이 업체용 기억 지우기</button>`;
    return html;
}

function bkClear(k) {
    bk[k].xhr?.abort();
    bk[k] = {state:'empty'};
    if (bk.syc) fetch(SYC_API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'clear', slot: k === 'ex' ? 'excel' : 'zip'})}).catch(() => {});
    bkRender();
}

async function bkRegister() {
    const total = bk.ex.rows;
    const job = Array.from(crypto.getRandomValues(new Uint8Array(12)), b => b.toString(16).padStart(2, '0')).join('');
    document.getElementById('bk-form').classList.add('bk-hide');
    document.getElementById('bk-running').classList.remove('bk-hide');
    const setRun = (done) => {
        document.getElementById('bk-run-t').textContent = `등록 중 — ${Number(done).toLocaleString()} / ${Number(total).toLocaleString()}건`;
        document.getElementById('bk-run-bar').style.width = (total ? Math.floor(done / total * 100) : 0) + '%';
    };
    setRun(0);
    const timer = setInterval(async () => {
        const p = await fetch(`${SYC_API}?action=progress&job=${job}`).then(r => r.json()).catch(() => null);
        if (p?.ok && p.progress && !p.progress.finished) setRun(p.progress.done);
    }, 800);
    const r = await fetch(bk.syc ? SYC_API : API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(bk.syc ? {action:'commit', job, normalize: bk.norm !== false} : {action:'bulk_commit', job})});
    clearInterval(timer);
    const d = await r.json().catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    document.getElementById('bk-running').classList.add('bk-hide');
    if (!d.ok) {
        alert('등록 실패: ' + d.error);
        bkOpen();
        return;
    }
    const n = d.insert + d.update + d.same;
    document.getElementById('bk-done-t').textContent = `${n.toLocaleString()}건을 등록했습니다`;
    const parts = [`새 상품 ${d.insert.toLocaleString()}건은 <strong style="color:#1a2035">비활성</strong>으로 저장됐습니다.`];
    if (d.update || d.same) parts.push(`이미 있던 상품 ${(d.update + d.same).toLocaleString()}건은 엑셀 값으로 고쳤습니다(활성 상태 그대로).`);
    if (d.images || d.images_missing) parts.push(`이미지 경로 ${Number(d.images).toLocaleString()}건 연결` + (d.images_missing ? ` · 서버에서 못 찾은 이미지 ${Number(d.images_missing).toLocaleString()}건은 빈칸(기존 이미지 그대로)` : ''));
    if (d.skipped) parts.push(`'등록 안 함'으로 고른 묶음의 상품 ${Number(d.skipped).toLocaleString()}건은 등록하지 않았습니다.`);
    if (d.normalized_rows) parts.push(`자동 정리: 상품 ${d.normalized_rows.toLocaleString()}건의 품명·모델 코드·옵션·치수·분류를 사이트 표기로 고쳐 저장했습니다.`);
    parts.push(ACTIVE_TOGGLE ? '제품관리에서 내용을 확인한 뒤 활성으로 바꾸면 고객 화면에 보입니다.' : '활성/비활성 변경은 추후 지원 예정입니다.');
    if (d.publish) parts.push(`고객 화면 반영: 상품 ${Number(d.publish.products).toLocaleString()}건` + (d.publish.unmapped ? ` · 공통 분류 매핑 없음 ${d.publish.unmapped}건(반영 안 됨)` : ''));
    if (d.publish && d.publish.spec_unread && !(d.publish.spec_status || {})[bk.src]) parts.push(`규격을 칸별로 못 읽은 업체 상품 ${Number(d.publish.spec_unread).toLocaleString()}건은 고객 목록에 규격 원문 한 줄로 보입니다` + (d.publish.spec_unread_top ? ` (${Object.entries(d.publish.spec_unread_top).map(([k, v]) => `${x(k)} ${v}`).join(', ')})` : '') + '.');
    if (d.publish_error) parts.push(`<b style="color:#c62828">고객 화면 반영 안 됨:</b> ${x(d.publish_error)}`);
    document.getElementById('bk-done-s').innerHTML = parts.join('<br>');
    document.getElementById('bk-done-spec').innerHTML = bkSpecHtml(d.publish, bk.src);
    document.getElementById('bk-done').classList.remove('bk-hide');
    bk.last = d;
    if (!document.getElementById('bk-modal').classList.contains('open')) bkFinish();   // 창을 닫은 뒤 끝나면 안내 띠만
}

function bkFinish() {
    document.getElementById('bk-modal').classList.remove('open');
    const d = bk.last;
    if (!d) return;
    const all = d.insert + d.update + d.same;
    document.getElementById('bk-banner-text').innerHTML = all === d.insert
        ? `방금 등록한 <strong>${all.toLocaleString()}건</strong>이 <strong>비활성</strong> 상태로 저장됐습니다.`
        : `방금 등록한 <strong>${all.toLocaleString()}건</strong> 중 새 상품 <strong>${d.insert.toLocaleString()}건</strong>이 <strong>비활성</strong> 상태로 저장됐고, ${(d.update + d.same).toLocaleString()}건은 고쳤습니다(활성 상태 그대로).`;
    document.getElementById('bk-banner').hidden = false;
    bkShowInactive();
}

function bkShowInactive() {
    if (bk.src) document.getElementById('filter-source').value = bk.src;   // 방금 등록한 업체
    document.getElementById('filter-status').value = 'inactive';
    const banner = !document.getElementById('bk-banner').hidden;
    sourceChanged().then(() => { if (banner) document.getElementById('bk-banner').hidden = false; });
}

// 양식·분류코드 CSV(엑셀에서 열 수 있게 BOM). 머리글 '한글 이름 [칸 이름]' — 칸 이름으로 읽음(app/syc_bulk.php syc_bulk_header_key)
function bkCsv(name, lines) {
    const q = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['\ufeff' + lines.map(r => r.map(q).join(',')).join('\r\n')], {type: 'text/csv;charset=utf-8'}));
    a.download = name;
    document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
function bkTemplate() { bkCsv(`bulk-template-${bk.syc ? 'vendor' : 'ktomok'}.csv`, [TPL_COLS[bk.syc ? 'syc' : 'products']]); }
async function bkCatCodes() {
    let rows;
    if (bk.syc) {
        const d = await fetch(`${SYC_API}?action=categories`).then(r => r.json()).catch(() => ({ok:false}));
        if (!d.ok) { alert('분류 목록을 불러오지 못했습니다.'); return; }
        // 공통 분류(고객 화면 분류, 권장 — S30) 먼저, 그다음 업체 원본 분류(같은 slug 는 한 번)
        const seen = new Set((d.std || []).map(c => c.slug));
        rows = (d.std || []).map(c => [c.slug, '고객 화면 분류(권장)', c.path])
            .concat(d.categories.filter(c => !seen.has(c.slug)).map(c => [c.slug, '업체 원본 분류 · ' + c.group_name, c.name]));
    } else {
        rows = [...document.querySelectorAll('#filter-cat option[data-slug]')].map(o => [o.dataset.slug, o.parentElement.label, o.textContent.trim()]);
    }
    bkCsv(`category-codes-${bk.syc ? 'vendor' : 'ktomok'}.csv`, [['분류코드 [category_slug]', bk.syc ? '종류' : '대분류', bk.syc ? '분류' : '카테고리']].concat(rows));
}

// 제품 등록: 케이토목 = 기존 등록 창(고객용 상품 표), 그 밖 = 원본 표 등록 창. 모두 비활성으로 저장
function createOpen() { if (isSyc()) sycCreateOpen(); else openModal(); }
let sycCatsAll = null;
let sycEdit = null;   // 수정 중인 상품 {source, name} — null 이면 새 상품 등록
let sycAxes = {}, scDimVals = {};   // 분류별 세부 치수 칸 {분류 id: [{key,label,symbol,unit}]} · 창에 적은 치수 값 {축 키: 값}
function scAxisCol(k) { return k === 'wire_no' ? 'spec_wire_no' : 'dim_' + k; }
function scNum(v) { if (v === null || v === undefined || v === '') return ''; const n = Number(v); return Number.isFinite(n) && String(v).trim() !== '' && !/[^0-9.\-]/.test(String(v)) ? String(n) : String(v); }
// 고른 분류의 치수 칸 그리기 — 분류를 바꿔도 같은 축 키 값은 그대로(scDimVals)
function scDimsRender() {
    const axes = sycAxes[document.getElementById('sc-cat').value] || [];
    // 업체 원본 분류에 이름표가 없으면(새 업체·동아산업) 기존 세부 치수 칸 대신 '고객 화면 규격'
    const std = !!document.getElementById('sc-cat').value && !axes.length;
    document.getElementById('sc-dims-box').hidden = std;
    document.getElementById('sc-std').hidden = !std;
    if (std && scStdReady) scStdPreview();
    const box = document.getElementById('sc-dims');
    document.getElementById('sc-dims-note').textContent = !document.getElementById('sc-cat').value
        ? '분류를 고르면 그 분류의 치수 칸이 나옵니다.'
        : (axes.length ? "상세 화면 '세부 치수'와 목록 '규격(치수)' 필터에 쓰입니다. 빈칸은 값 없음." : '이 분류는 세부 치수 칸이 없습니다(규격 원문만 보임).');
    box.innerHTML = axes.map(a => {
        const id = 'sc-dim-' + a.key;
        const unit = a.unit && a.unit !== 'no' ? a.unit : '';
        const text = a.key === 'd_inlet' || a.key === 'd_outlet';
        return `<div class="form-field"><label for="${id}">${x(a.label)}${a.symbol ? ' ' + x(a.symbol) : ''}${unit ? ` <small>(${x(unit)})</small>` : ''}</label>`
             + `<input type="${text ? 'text' : 'number'}" id="${id}" data-key="${x(a.key)}" ${text ? 'maxlength="20"' : 'step="0.1" min="0"'} value="${x(scDimVals[a.key] ?? '')}" oninput="scDimVals[this.dataset.key]=this.value"></div>`;
    }).join('');
}
function scDimsPayload() {
    const out = {};
    document.querySelectorAll('#sc-dims input[data-key]').forEach(i => { out[i.dataset.key] = i.value.trim(); });
    return out;
}
async function sycCatsReady() {
    if (sycCatsAll) return true;
    const d = await fetch(`${SYC_API}?action=categories`).then(r => r.json()).catch(() => ({ok:false}));
    if (!d.ok) { alert('분류 목록을 불러오지 못했습니다.'); return false; }
    sycCatsAll = d.categories;
    sycAxes = d.axes || {};
    const groups = {};
    d.categories.forEach(c => (groups[c.group_name] ??= []).push(c));
    document.getElementById('sc-cat').innerHTML = '<option value="">선택하세요</option>' +
        Object.entries(groups).map(([g, cs]) => `<optgroup label="${x(g)}">${cs.map(c => `<option value="${c.id}">${x(c.name)}</option>`).join('')}</optgroup>`).join('');
    return true;
}
const SC_FIELDS = {'sc-cat':'category_id','sc-name':'name','sc-brand':'brand','sc-spec':'spec','sc-code':'spec_code','sc-opt':'spec_option','sc-unit':'unit',
    'sc-weight':'weight_kg','sc-cost':'cost_price','sc-pb2c':'price_b2c','sc-pb2b':'price_b2b','sc-desc':'description'};
const SC_IMGS = {'sc-img-thumb':'image_thumb_file','sc-img-detail':'image_file','sc-img-spec':'image_spec_file'};
function sycModalShow(edit, title) {
    document.getElementById('sc-title').textContent = title;
    document.getElementById('sc-note-new').hidden = edit;
    document.getElementById('sc-note-edit').hidden = !edit;
    document.getElementById('sc-active-wrap').hidden = !edit;
    document.getElementById('sc-save').textContent = edit ? '저장' : '저장(비활성)';
    Object.keys(SC_IMGS).forEach(id => imgPrev(id, true));
    document.getElementById('syc-modal').classList.add('open');
}
async function sycCreateOpen() {
    if (!await sycCatsReady()) return;
    sycEdit = null;
    document.getElementById('sc-id').value = '';
    [...Object.keys(SC_FIELDS), ...Object.keys(SC_IMGS)].forEach(id => { document.getElementById(id).value = ''; });
    document.getElementById('sc-brand').value = srcName();
    scDimVals = {}; scStd = null; scStdVals = {}; scStdReady = true;
    scDimsRender();
    sycModalShow(false, `${srcName()} 제품 등록`);
}
// 수정: 업체 화면은 원본 id, '모든 업체' 화면은 출처 + 출처ID 로 원본을 찾아 엶
async function sycEditOpen(source, srcLabel, ref) {
    if (!await sycCatsReady()) return;
    const q = ref.id ? `id=${+ref.id}` : `external_id=${encodeURIComponent(ref.external_id || '')}`;
    const d = await fetch(`${SYC_API}?action=get&source=${encodeURIComponent(source)}&${q}`).then(r => r.json()).catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    if (!d.ok) { alert(d.error); return; }
    const p = d.product;
    sycEdit = {source};
    document.getElementById('sc-id').value = p.id;
    Object.entries(SC_FIELDS).forEach(([id, k]) => { document.getElementById(id).value = p[k] ?? ''; });
    Object.entries(SC_IMGS).forEach(([id, k]) => { document.getElementById(id).value = p[k] ?? ''; });
    document.getElementById('sc-active').value = String(+p.is_active === 1 ? 1 : 0);
    scDimVals = {};
    Object.values(sycAxes).flat().forEach(a => { const v = p[scAxisCol(a.key)]; if (v !== null && v !== undefined) scDimVals[a.key] = scNum(v); });
    scStd = d.std_spec || null; scStdVals = {}; scStdReady = false;
    if (scStd && scStd.manual) Object.entries(scStd.values || {}).forEach(([k, v]) => { scStdVals[k] = scNum(v); });
    scDimsRender();
    scStdRender();
    scStdReady = true;
    sycModalShow(true, `${srcLabel} 제품 수정`);
}
/* ── 고객 화면 규격(업체 원본 분류에 이름표가 없는 업체 상품, 2026-11-24): 고객 화면 분류 이름표로 읽은 결과 + 못 읽으면 직접 적기 ── */
const SPEC_ST = {unread: '규격 못 읽음', partial: '일부 상세로'};
const SPEC_ST_LONG = {full: '정리됨', partial: '일부만 정리', nodims: '치수 없음 — 규격외정보로 보임', unread: '못 읽음 — 고객 목록에 규격 원문 한 줄로 보임'};
let scStd = null, scStdVals = {}, scStdReady = false;
function scStdRender() {
    const st = document.getElementById('sc-std-st'), box = document.getElementById('sc-std-dims'), rd = document.getElementById('sc-std-read');
    if (!scStd) { st.textContent = '규격 다시 읽기를 누르면 고객 화면에서 어떻게 보이는지 나옵니다.'; box.innerHTML = ''; rd.innerHTML = ''; return; }
    if (!scStd.category) { st.innerHTML = `<b style="color:#b71c1c">${x(scStd.reason)}</b>`; box.innerHTML = ''; rd.innerHTML = ''; return; }
    const color = {full: '#1b5e20', partial: '#7a5200', nodims: '#555', unread: '#b71c1c'}[scStd.status] || '#555';
    st.innerHTML = `고객 화면 분류 <b>${x(scStd.category.name)}</b> · <b style="color:${color}">${x(scStd.manual ? '직접 적은 치수' : (SPEC_ST_LONG[scStd.status] || scStd.status))}</b>${scStd.reason && !scStd.manual ? ` (${x(scStd.reason)})` : ''}`
        + (scStd.editable ? '<br>흐린 숫자는 규격 원문에서 자동으로 읽은 값입니다. 칸을 고치거나 채우면 저장할 때 적은 값(빈칸은 흐린 값)으로 고정되고, 모든 칸을 비우면 다시 자동으로 읽습니다.'
                          : '<br>이 분류는 칸을 직접 적을 수 없어 규격 원문을 고쳐 주세요(예: W300*H200*L1000, 폭300 높이200). 고친 뒤 [규격 다시 읽기].');
    const auto = scStd.values || {};   // 자동으로 읽은 값(빈칸일 때 흐리게)
    box.innerHTML = (scStd.axes || []).filter(a => !a.fixed).map(a => {
        const id = 'sc-std-' + a.key;
        const unit = a.unit && a.unit !== 'no' ? a.unit : '';
        const dis = !scStd.editable || !a.storable;
        return `<div class="form-field"><label for="${id}">${x(a.label)}${a.symbol ? ' ' + x(a.symbol) : ''}${unit ? ` <small>(${x(unit)})</small>` : ''}</label>`
             + `<input type="number" id="${id}" data-key="${x(a.key)}" step="0.1" min="0" value="${x(scStdVals[a.key] ?? '')}" placeholder="${x(auto[a.key] ?? '')}"${dis ? ' disabled' : ''} oninput="scStdVals[this.dataset.key]=this.value"></div>`;
    }).join('');
    const info = [scStd.code, scStd.option ? String(scStd.option).split('_').join(' / ') : ''].filter(Boolean).join(' / ');
    const det = (scStd.detail || []).map(e => `${x(e.label)}${e.symbol ? ' ' + x(e.symbol) : ''} ${x(e.value)}${e.unit ? ' ' + x(e.unit) : ''}`).join(', ');
    rd.innerHTML = (info ? `규격외정보: ${x(info)}` : '') + (det ? `${info ? '<br>' : ''}상세 화면 세부 치수: ${det}` : '');
}
async function scStdPreview() {
    const v = id => document.getElementById(id).value.trim();
    const body = {action: 'spec_preview', source: sycEdit ? sycEdit.source : srcCode(), id: +v('sc-id') || 0, category_id: +v('sc-cat'),
                  name: v('sc-name'), spec: v('sc-spec'), spec_code: v('sc-code'), spec_option: v('sc-opt')};
    if (!body.category_id) return;
    const d = await fetch(SYC_API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)}).then(r => r.json()).catch(() => ({ok:false}));
    if (!d.ok) { document.getElementById('sc-std-st').textContent = '규격을 읽지 못했습니다. 잠시 후 다시 시도해 주세요.'; return; }
    const typed = Object.values(scStdVals).some(val => String(val).trim() !== '');
    scStd = d.std_spec ? Object.assign(d.std_spec, {manual: typed}) : null;
    scStdRender();
}
function scStdPayload() {
    if (document.getElementById('sc-std').hidden || !scStd || !scStd.editable) return {};
    const ins = [...document.querySelectorAll('#sc-std-dims input[data-key]:not([disabled])')];
    const typed = ins.some(i => i.value.trim() !== '');   // 하나라도 적으면 빈칸은 자동으로 읽은 값으로 채워 함께 저장
    const out = {};
    ins.forEach(i => { out[i.dataset.key] = typed ? (i.value.trim() || i.placeholder || '') : ''; });
    return out;
}
// 일괄 등록 결과: 이 업체 상품의 규격 정리 결과(개수 + 일부만·못 읽은 상품 목록)
function bkSpecHtml(pub, src) {
    const c = pub && pub.spec_status ? pub.spec_status[src] : null;
    if (!c) return '';
    const n = k => Number(c[k] || 0).toLocaleString();
    const rows = (pub.spec_rows || []).map(r => `<tr><td>${x(r.name)}</td><td>${x(r.spec || '-')}</td><td>${r.status === 'unread' ? '<b style="color:#b71c1c">못 읽음</b>' : '일부만'}</td><td>${x(r.reason)}</td><td>${x(r.option || '')}</td><td>${x(r.category || '')}</td></tr>`).join('');
    const unread = +c.unread || 0;
    return `<div class="bk-norm"><b>규격 정리 결과</b><div class="bk-norm-chips"><span>정리됨 ${n('full')}</span><span>일부만 ${n('partial')}</span><span>치수 없음 ${n('nodims')}</span><span style="${unread ? 'background:#fdecea;color:#b71c1c' : ''}">못 읽음 ${n('unread')}</span></div>`
        + (rows ? `<div class="bk-norm-tbl"><table><thead><tr><th>제품명</th><th>규격</th><th>결과</th><th>이유</th><th>옵션</th><th>고객 화면 분류</th></tr></thead><tbody>${rows}</tbody></table></div>` : '')
        + (unread ? `<div>못 읽은 상품은 고객 목록에 규격 원문 한 줄로 보입니다. 제품관리 '규격 못 읽음'에서 찾아 [수정]으로 고칠 수 있습니다.</div><button type="button" class="bk-norm-dl" onclick="bkShowUnread()">못 읽은 상품 보기</button>` : '')
        + '</div>';
}
function bkShowUnread() {
    document.getElementById('bk-modal').classList.remove('open');
    if (bk.src) document.getElementById('filter-source').value = bk.src;
    document.getElementById('filter-status').value = 'all';
    sourceChanged().then(() => { document.getElementById('filter-spec').value = 'unread'; load(1); });
}
function sycCreateClose() { document.getElementById('syc-modal').classList.remove('open'); }
async function sycCreateSave() {
    const v = id => document.getElementById(id).value.trim();
    const edit = sycEdit !== null;
    const payload = {action: edit ? 'update' : 'create', source: edit ? sycEdit.source : srcCode()};
    Object.entries(SC_FIELDS).forEach(([id, k]) => { payload[k] = v(id); });
    Object.entries(SC_IMGS).forEach(([id, k]) => { payload[k] = v(id); });
    payload.category_id = +payload.category_id;
    payload.dims = Object.assign(scDimsPayload(), scStdPayload());   // 고른 분류의 치수 칸만(이름표 없는 업체 분류는 고객 화면 규격 칸)
    if (edit) { payload.id = +v('sc-id'); if (ACTIVE_TOGGLE) payload.is_active = +v('sc-active'); }
    if (!payload.category_id) { alert('카테고리를 선택해 주세요.'); return; }
    if (!payload.name) { alert('제품명을 입력해 주세요.'); return; }
    const r = await fetch(SYC_API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload)});
    const d = await r.json().catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    if (!d.ok) { alert('저장 실패: ' + d.error); return; }
    pubWarn(d);
    sycCreateClose();
    if (!edit) document.getElementById('filter-status').value = 'inactive';
    load(edit ? curPage : 1);
}

/* ── 이미지 칸: 파일을 고르면(끌어다 놓으면) 바로 서버에 올려 경로를 채움. 상품에는 [저장] 때 연결 ── */
function imgSlotSource(id) {
    if (id.startsWith('sc-')) return sycEdit ? sycEdit.source : srcCode();
    return 'ktomok';   // 케이토목 수정·등록 창
}
function imgIsPath(v) { return /^(\/[^\s]+|https?:\/\/\S+)$/i.test(v); }
function imgPrev(id, resetMsg) {
    const v = document.getElementById(id).value.trim();
    const box = document.getElementById(id + '-prev');
    box.innerHTML = imgIsPath(v) ? `<img src="${x(v)}" alt="" onerror="this.parentNode.innerHTML='<span>미리보기 없음</span>'">` : '<span>이미지 없음</span>';
    if (resetMsg) imgMsg(id, '');
}
function imgMsg(id, t, err) { const m = document.getElementById(id + '-msg'); m.textContent = t; m.classList.toggle('err', !!err); }
function imgClear(id) { document.getElementById(id).value = ''; imgPrev(id); imgMsg(id, '비움 — 저장하면 이 이미지를 뺍니다'); }
function imgDrop(e, id) {
    e.preventDefault();
    e.currentTarget.classList.remove('drag');
    if (e.dataTransfer.files.length) imgUpload(e.dataTransfer.files[0], id);
}
async function imgUpload(file, id) {
    if (!file) return;
    if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) { imgMsg(id, 'jpg·png·webp·gif 이미지만 올릴 수 있습니다.', true); return; }
    if (file.size > 10 * 1024 * 1024) { imgMsg(id, '이미지가 너무 큽니다(한 장 10MB 까지).', true); return; }
    imgMsg(id, '올리는 중…');
    const fd = new FormData();
    fd.append('file', file);
    fd.append('source', imgSlotSource(id));
    const d = await fetch('/api/admin/product-image.php', {method:'POST', body:fd}).then(r => r.json()).catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    if (!d.ok) { imgMsg(id, d.error, true); return; }
    document.getElementById(id).value = d.path;
    imgPrev(id);
    imgMsg(id, '올림 완료 — [저장]을 눌러야 반영됩니다');
}

function render(rows) {
    const tb = document.getElementById('prod-tbody');
    if (!rows.length) { tb.innerHTML = '<tr><td colspan="12" class="empty-row">제품이 없습니다.</td></tr>'; return; }
    tb.innerHTML = rows.map(p => {
        const sp = parseSpec(p.spec || '');
        const active = p.is_active == 1;
        // 상용콘크리트·업체 반영본(모든 업체 보기): 수정은 원본(syc_products)을 출처 + 출처ID 로 찾아 같은 창(sycEditOpen)으로
        const own = p.store !== 'syc';
        const thumb = p.image_thumb_url || p.image_url;
        return `<tr>
            <td>${thumb ? `<img src="${x(thumb)}" class="prod-img-thumb" alt="">` : '<span class="prod-no-img"></span>'}</td>
            <td>${own ? `<a href="/admin-product.php?id=${p.id}" style="color:#004EA1;font-weight:600;text-decoration:none">${x(p.name)}</a>` : `<span style="font-weight:600;color:#1a2035">${x(p.name)}</span>`}</td>
            <td style="font-size:12px;white-space:nowrap">${x(p.src_name || srcName())}</td>
            <td style="font-size:12px;color:#888">${x(p.cat_name)}</td>
            <td style="font-size:12px;max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${x(sp.spec || p.spec || '')}">${x(sp.spec || p.spec || '-')}</td>
            <td style="font-size:13px;color:#004EA1">${+p.cost_price ? Number(p.cost_price).toLocaleString()+'원' : '-'}</td>
            <td style="font-size:13px">${p.price_b2c ? Number(p.price_b2c).toLocaleString()+'원' : '-'}</td>
            ${memberCells(p)}
            <td style="font-size:12px">${x(sp.load || '-')}</td>
            <td><span class="badge ${active?'badge-on':'badge-off'}">${active?'활성':'비활성'}</span></td>
            <td style="white-space:nowrap">
                <label class="syc-sel"><input type="checkbox" class="syc-chk" value="${+p.id}" aria-label="${x(p.name)} ${x(sp.spec || p.spec)} 선택" onchange="sycSelCount()"></label>
                ${own ? `<button class="btn-sm btn-sm-edit" onclick='edit(${JSON.stringify(p).replace(/'/g, '&#39;')})'>수정</button>`
                      : `<button class="btn-sm btn-sm-edit" onclick='sycEditOpen(${JSON.stringify(p.src_code)}, ${JSON.stringify(p.src_name).replace(/'/g, '&#39;')}, {external_id: ${JSON.stringify(p.external_id).replace(/'/g, '&#39;')}})'>수정</button>`}
                <button class="btn-sm ${active?'btn-sm-del':'btn-sm-edit'}" onclick="sycToggle(${+p.id}, ${active?0:1})" style="margin-left:4px"${ACTIVE_TOGGLE ? '' : ` disabled title="${x(ACTIVE_OFF_MSG)}"`}>${active?'비활성으로':'활성으로'}</button>
            </td>
        </tr>`;
    }).join('');
}

function renderPaging(total, limit, cur) {
    const pages = Math.ceil(total / limit);
    const el = document.getElementById('pagination');
    if (pages <= 1) { el.innerHTML = ''; return; }

    // 현재 페이지 주변 5개 + 처음/끝 + 이전/다음(… 생략). 이용자 목록과 동일한 윈도우 방식.
    const numBtn = (p) => `<button class="page-btn${p===cur?' active':''}" onclick="load(${p})">${p}</button>`;
    let start = Math.max(1, cur - 2);
    let end   = Math.min(pages, start + 4);
    start = Math.max(1, end - 4);

    let html = `<button class="page-btn page-nav" onclick="load(${cur-1})"${cur<=1?' disabled':''}>이전</button>`;
    if (start > 1) { html += numBtn(1); if (start > 2) html += '<span class="page-gap">…</span>'; }
    for (let p = start; p <= end; p++) html += numBtn(p);
    if (end < pages) { if (end < pages - 1) html += '<span class="page-gap">…</span>'; html += numBtn(pages); }
    html += `<button class="page-btn page-nav" onclick="load(${cur+1})"${cur>=pages?' disabled':''}>다음</button>`;
    el.innerHTML = html;
}

function x(s) { return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

function parseSpec(str) {
    const r = {spec:'',unit:'',weight:'',load:'',freight:'',install:''};
    (str||'').split('|').forEach(p => {
        const m = p.trim().match(/^(.+?):\s*(.+)$/);
        if (!m) return;
        if (m[1]==='규격')       r.spec    = m[2];
        else if(m[1]==='단위')   r.unit    = m[2];
        else if(m[1]==='중량')   r.weight  = m[2];
        else if(m[1]==='상차수량') r.load   = m[2];
        else if(m[1]==='운반비예상') r.freight = m[2];
        else if(m[1]==='설치비예상') r.install  = m[2];
    });
    return r;
}

function buildSpec() {
    const parts = [];
    const vals = [
        ['규격', 'f-sv'], ['단위', 'f-su'], ['중량', 'f-sw'],
        ['상차수량', 'f-sl'], ['운반비예상', 'f-sf'], ['설치비예상', 'f-si']
    ];
    vals.forEach(([k, id]) => {
        const v = document.getElementById(id).value.trim();
        if (v) parts.push(k + ':' + v);
    });
    return parts.join('|');
}

function openModal(data) {
    document.getElementById('modal-title').textContent = data ? '제품 수정' : `${srcName()} 제품 등록(비활성으로 저장)`;
    document.getElementById('f-id').value    = data?.id ?? '';
    document.getElementById('f-cat').value   = data?.category_id ?? '';
    document.getElementById('f-name').value  = data?.name ?? '';
    document.getElementById('f-brand').value = data?.brand ?? '';
    document.getElementById('f-pb2b').value  = data?.price_b2b ?? '';
    document.getElementById('f-pb2c').value  = data?.price_b2c ?? '';
    document.getElementById('f-cost').value  = data?.cost_price ?? '';   // 매입가: 비워 저장하면 0 이 되므로 기존 값을 채워 둠
    document.getElementById('f-img-thumb').value  = data?.image_thumb_url ?? '';
    document.getElementById('f-img-detail').value = data?.image_url ?? '';
    document.getElementById('f-img-spec').value   = data?.image_spec_url ?? '';
    ['f-img-thumb', 'f-img-detail', 'f-img-spec'].forEach(id => imgPrev(id, true));
    document.getElementById('f-active').value = data?.is_active ?? '1';
    document.getElementById('f-active-wrap').style.display = data ? 'block' : 'none';
    const sp = parseSpec(data?.spec ?? '');
    document.getElementById('f-sv').value = sp.spec;
    document.getElementById('f-su').value = sp.unit;
    document.getElementById('f-sw').value = sp.weight;
    document.getElementById('f-sl').value = sp.load;
    document.getElementById('f-sf').value = sp.freight;
    document.getElementById('f-si').value = sp.install;
    document.getElementById('prod-modal').classList.add('open');
}

function edit(p) { openModal(p); }
function closeModal() { document.getElementById('prod-modal').classList.remove('open'); }

async function save() {
    const id = document.getElementById('f-id').value;
    const payload = {
        action:      id ? 'update' : 'create',
        id:          id ? +id : undefined,
        category_id: +document.getElementById('f-cat').value,
        name:        document.getElementById('f-name').value.trim(),
        brand:       document.getElementById('f-brand').value.trim(),
        spec:        buildSpec(),
        price_b2b:   +document.getElementById('f-pb2b').value,
        price_b2c:   +document.getElementById('f-pb2c').value,
        cost_price:  +document.getElementById('f-cost').value,
        image_thumb_url: document.getElementById('f-img-thumb').value.trim(),
        image_url:       document.getElementById('f-img-detail').value.trim(),
        image_spec_url:  document.getElementById('f-img-spec').value.trim(),
        is_active:   +document.getElementById('f-active').value,
    };
    if (!payload.name) { alert('제품명을 입력해 주세요.'); return; }
    if (!payload.category_id) { alert('카테고리를 선택해 주세요.'); return; }
    const r = await fetch(API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload)});
    const d = await r.json().catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    if (!d.ok) { alert('저장 실패: ' + d.error); return; }
    closeModal();
    load(curPage);
}

async function del(id, name) {
    if (!confirm(`"${name}" 제품을 삭제(비활성화)하시겠습니까?`)) return;
    const r = await fetch(API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'delete', id})});
    const d = await r.json().catch(() => ({ok:false, error:'요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'}));
    if (!d.ok) { alert('삭제 실패: ' + d.error); return; }
    load(curPage);
}

document.getElementById('prod-modal').addEventListener('click', e => { if (e.target === e.currentTarget) closeModal(); });
document.getElementById('syc-modal').addEventListener('click', e => { if (e.target === e.currentTarget) sycCreateClose(); });
sourceChanged();
</script>
<?php render_admin_footer(); ?>
