<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/layout.php';
require_once __DIR__ . '/../app/syc_catalog.php';

// 관리자 '상용콘크리트로 보기' 미리보기: 케이토목 상품 번호는 상용콘크리트와 무관 → 상용콘크리트 목록으로
if (syc_preview_on()) { redirect('/syc-products.php'); }

$id = (int)($_GET['id'] ?? 0);
if (!$id || !db()) { header('Location: /index.php'); exit; }

$st = db()->prepare(
    "SELECT p.*, " . vendor_names_subquery() . " AS vendor_names,
            c.id AS cat_id, c.name AS cat_name, c.parent_id AS mid_id, c.slug AS cat_slug,
            mid.name AS mid_name, mid.parent_id AS root_id,
            root.name AS root_name
     FROM products p
     JOIN categories c    ON c.id    = p.category_id
     LEFT JOIN categories mid  ON mid.id  = c.parent_id
     LEFT JOIN categories root ON root.id = mid.parent_id
     WHERE p.id = ? AND p.is_active = 1"
);
$st->execute([$id]);
$p = $st->fetch();
if (!$p) {
    // 지금은 팔지 않는 상품(비활성 — 업체 연결 삭제·업체 비활성 등): 견적·주문 기록에서 눌러도 상세를 보여 주지 않고 안내만(2026-11-17).
    // 없는 id 는 예전처럼 메인으로. 상태 코드는 200(닷홈이 4xx 본문을 오류 페이지로 바꿈)
    $gone = db()->prepare('SELECT name FROM products WHERE id = ? AND is_active = 0');
    $gone->execute([$id]);
    $goneName = $gone->fetchColumn();
    if ($goneName === false) { header('Location: /index.php'); exit; }
    header('X-Robots-Tag: noindex');
    render_header('지금은 없는 상품');
    echo '<section class="section narrow" style="text-align:center;padding:64px 16px">'
       . '<p style="font-size:15px;color:#9aa0a6;text-decoration:line-through;margin-bottom:8px">' . e((string) $goneName) . '</p>'
       . '<h1 style="font-size:20px;margin-bottom:12px">지금은 없는 상품입니다</h1>'
       . '<p style="font-size:13.5px;color:#666;margin-bottom:24px">이 상품은 현재 판매하지 않습니다. 비슷한 상품은 상품 목록에서 찾아 주세요.</p>'
       . '<a class="button" href="/products.php">상품 목록 보기</a></section>';
    render_footer();
    exit;
}

$sp       = parse_spec_field($p['spec'] ?? '');
$sp['unit'] = unit_display_label($sp['unit']);   // 표시용 단위(m 2 → ㎡)
$loggedIn = !empty($_SESSION['user']);

// 관심상품 등록 여부(상세 진입 시 버튼 초기 상태). 저장·중복 방지·50개 제한은 /api/estimate/favorites.php
$isFavorite = false;
$favUserId  = (int) ($_SESSION['user']['id'] ?? 0);
if ($favUserId > 0) {
    try {
        $fst = db()->prepare('SELECT 1 FROM favorite_products WHERE user_id = ? AND product_id = ? LIMIT 1');
        $fst->execute([$favUserId, $id]);
        $isFavorite = (bool) $fst->fetchColumn();
    } catch (\Throwable $e) {
        error_log('product.php favorite_products 조회 실패: ' . $e->getMessage());
    }
}

// 시공사례 (중분류 기준)
// category_gallery 는 database/ 스키마·마이그레이션에 없는 테이블이라 로컬 DB 등에는 없을 수 있다.
// 조회 실패(테이블 없음) 시 상세 전체가 500 이 되지 않도록 상품 목록(products.php)과 같이 '준비 중' 표시로 폴백.
$galleryImgs = [];
// 상품에 적어 둔 시공사례 이미지(products.image_case_url — 2026-12-04, S38)가 먼저, 그 뒤에 중분류 시공사례
foreach (product_case_images($p['image_case_url'] ?? null) as $caseUrl) {
    $galleryImgs[] = ['image_url' => $caseUrl, 'caption' => $p['name'] . ' 시공사례'];
}
$caseOwn = count($galleryImgs);
// 상품 시공사례가 있으면 중분류 시공사례는 붙이지 않는다(마스터님 2026-12-07 — 다른 제품 사진이 섞여 보이던 문제). 없을 때만 중분류 시공사례
if ($caseOwn === 0 && $p['mid_id'] && db()) {
    try {
        $gst = db()->prepare("SELECT image_url, caption FROM category_gallery WHERE category_id = ? ORDER BY sort_order LIMIT 6");
        $gst->execute([(int)$p['mid_id']]);
        $galleryImgs = $gst->fetchAll();
    } catch (\Throwable $e) {
        error_log('product.php category_gallery 조회 실패: ' . $e->getMessage());
    }
}

// 상용콘크리트 상품(반영본 — app/syc_publish.php): 상세에 치수를 더 보여 줌(사용자 결정 2026-11-12, 다른 화면은 기존 디자인 그대로)
//   주요 치수 = 카테고리 이름표(category_spec_axes) 칸 값, 세부 치수 = products.spec_detail(목록에 없는 도면·부속 치수)
$dimMain = $dimDetail = [];
// 공통 분류 반영(2026-11-16, app/syc_publish.php syc_publish_dims): 상용콘크리트·업체 상품은 spec_detail 에 업체 칸 이름 그대로 주요(main)·세부를 함께 담음
$pdDims = (array) json_decode((string) ($p['spec_detail'] ?? ''), true);
// 케이토목 상품(규격 통일 S26, 2026-11-24): 이름표 칸 값을 '주요 치수'로 — 목록에서 뺀 칸(측구 두께 = 바닥두께 등)도 여기서 보임.
// 칸 이름은 케이토목 이름표 그대로, 상세에서 바꿔 보여 주기로 한 칸만 바꿈(CATALOG_AXIS_DETAIL_LABEL). 고정값 칸은 행에 값이 있을 때만
$pdLabelDims = static function (array $p): array {
    $out = [];
    $relabel = CATALOG_AXIS_DETAIL_LABEL[(int) $p['cat_id']] ?? [];
    foreach (spec_axes_for_category((int) $p['cat_id']) as $a) {
        $k = (string) $a['axis_key'];
        if ($k === SPEC_AXIS_SKIP) { continue; }
        $v = spec_axes_row_value($p, $k);
        if ($v === null) { continue; }
        if (isset($relabel[$k])) { $a['label'] = $relabel[$k]; }
        $out[] = [spec_axis_title($a), spec_axis_value_display($a, $v) . (in_array($k, SPEC_AXIS_TEXT, true) || $a['unit'] === 'no' ? '' : ' ' . $a['unit'])];
    }
    return $out;
};
$pdStd  = !str_starts_with((string) ($p['cat_slug'] ?? ''), 'syc-') && $pdDims && array_key_exists('main', (array) ($pdDims[0] ?? []));
if ($pdStd) {
    foreach ($pdDims as $d) {
        if (!is_array($d) || !isset($d['label'], $d['value'])) { continue; }
        $row = [trim((string) $d['label'] . ' ' . (string) ($d['symbol'] ?? '')), (string) $d['value'] . (($d['unit'] ?? '') !== '' ? ' ' . $d['unit'] : '')];
        if (!empty($d['main'])) { $dimMain[] = $row; } else { $dimDetail[] = $row; }
    }
    // 업체 상품 규격 읽기(S33 ⑧, 2026-11-24): spec_detail 에 이름표에 못 넣은 값(세부)만 있으면 주요 치수는 이름표 칸 값
    if (!$dimMain && spec_axes_ready() && spec_axes_row_fresh($p)) { $dimMain = $pdLabelDims($p); }
} elseif (str_starts_with((string) ($p['cat_slug'] ?? ''), 'syc-')) {
    foreach (spec_axes_ready() ? spec_axes_for_category((int) $p['cat_id']) : [] as $a) {
        $v = spec_axes_row_value($p, (string) $a['axis_key']);
        if ($v === null) { continue; }
        $dimMain[] = [spec_axis_title($a), spec_axis_value_display($a, $v) . (in_array($a['axis_key'], SPEC_AXIS_TEXT, true) || $a['unit'] === 'no' ? '' : ' ' . $a['unit'])];
    }
    foreach ((array) json_decode((string) ($p['spec_detail'] ?? ''), true) as $d) {
        if (!is_array($d) || !isset($d['label'], $d['value'])) { continue; }
        $title = trim((string) $d['label'] . ' ' . (string) ($d['symbol'] ?? ''));
        $dimDetail[] = [$title, (string) $d['value'] . (($d['unit'] ?? '') !== '' ? ' ' . $d['unit'] : '')];
    }
} elseif (spec_axes_ready() && spec_axes_row_fresh($p)) {
    $dimMain = $pdLabelDims($p);
}

// 동일 소분류 다른 규격 (최대 8개)
$others = [];
if (db()) {
    $ost = db()->prepare("SELECT id, name, image_url, spec, price_b2c FROM products WHERE category_id = ? AND id != ? AND is_active = 1 ORDER BY id LIMIT 20");
    $ost->execute([$p['cat_id'], $id]);
    $others = $ost->fetchAll();
}

render_header($p['name']);
?>
<style>
/* ── 상세 래퍼 ─────────────────────────────────────── */
.pd-wrap{max-width:1200px;margin:0 auto;padding:28px 24px 60px}
/* 페이지 타이틀 + 브레드크럼 */
.pd-title-row{display:flex;align-items:baseline;justify-content:space-between;margin-bottom:20px;gap:16px;flex-wrap:wrap}
.pd-page-title{font-size:18px;font-weight:700;color:var(--color-text-primary)}
.pd-page-title span{font-weight:400}
.pd-breadcrumb{display:flex;align-items:center;gap:5px;font-size:11px;color:var(--color-text-secondary);flex-shrink:0}
.pd-breadcrumb a{color:#aaa;text-decoration:none}
.pd-breadcrumb a:hover{color:var(--color-primary)}
/* ── 본문 2열 ─────────────────────────────────────── */
.pd-body{display:grid;grid-template-columns:1fr 420px;gap:0;border:1px solid var(--color-border);border-radius:8px;overflow:hidden;overflow:clip}   /* clip: 오른쪽 정보 고정(sticky)이 동작하도록(hidden 은 막음) */
/* 이미지 영역 */
.pd-img-area{background:#fff;display:flex;align-items:flex-start;justify-content:center;align-self:start;padding:32px}   /* 흰 바탕·사진 윗정렬, 칸 높이 = 사진 + 여백(오른쪽 정보 높이만큼 늘어나지 않음 — 마스터님 12-15) */
.pd-img-area:has(.pd-img-empty-msg){min-height:420px;align-items:center}   /* 사진 없을 때만 예전 높이 */
/* 상세 이미지: 세로로 긴 이미지(제조사 소개 이미지 등)도 영역을 채우게 높이 한도 840px(예전 400px — 작게 보였음, 2026-11-17) */
.pd-img-area img{max-width:100%;width:auto;height:auto;max-height:840px;object-fit:contain;display:block}   /* 원본 비율 그대로(늘리거나 자르지 않음). 데스크톱은 스크립트가 오른쪽 정보보다 낮게 높이 한도를 맞춤 */
.pd-img-empty-msg{color:var(--color-text-secondary);font-size:14px}
/* 정보 영역 */
.pd-info-area{border-left:1px solid var(--color-border);padding:32px 28px;display:flex;flex-direction:column;gap:0}
/* 데스크톱: 오른쪽 정보는 스크롤해도 화면 위에 고정, 왼쪽 사진 칸과 밑단이 맞으면 함께 올라감(마스터님 12-15). top 은 스크립트가 헤더 높이에 맞춤 */
@media(min-width:801px){.pd-info-area{position:sticky;top:0;align-self:start;background:#fff}}
.pd-product-name{font-size:24px;font-weight:400;color:var(--color-text-primary);line-height:1.3;margin-bottom:6px;letter-spacing:-0.5px}
/* 상품명: 우측 정보 영역 전체 너비 사용(긴 이름만 줄바꿈) */
.pd-info-area > .pd-product-name{overflow-wrap:anywhere}
/* 상품명 아래 줄: 왼쪽 상태 배지, 오른쪽 관심상품 버튼(배지가 없어도 버튼은 오른쪽 정렬) */
.pd-badge-row{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px 12px;margin-top:12px}
.pd-badge-row .pd-fav-btn{margin-left:auto}
/* 관심상품 버튼 — 전역 button:hover(진한 파랑 배경·흰 글자)·button:disabled(회색)가 덮지 않도록 상태별 색을 명시.
   글자 길이가 달라도(추가/추가됨) 크기가 변하지 않게 min-width 고정. focus-visible 은 전역 규칙 유지 */
.pd-fav-btn{flex-shrink:0;display:inline-flex;align-items:center;justify-content:center;min-width:152px;min-height:44px;padding:0 16px;border-radius:4px;font-size:14px;font-weight:600;font-family:var(--font);line-height:1.2;white-space:nowrap;cursor:pointer;transition:none}
.pd-fav-btn, .pd-fav-btn:hover, .pd-fav-btn:disabled{background:#fff;color:var(--color-primary);border:1px solid var(--color-primary)}
.pd-fav-btn.is-added, .pd-fav-btn.is-added:hover, .pd-fav-btn.is-added:disabled{background:#EEF4FC;color:var(--color-primary);border-color:#A9C3E6}
.pd-fav-btn:disabled{cursor:wait}
/* 견적 수량 [ − | 1 | + ] — 전역 button:hover(진한 파랑·흰 글자)·button:disabled(회색 배경·테두리)를 덮도록 상태별로 명시. focus-visible 은 전역 규칙 유지 */
.pd-qty-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.pd-qty-label{font-size:13px;font-weight:700;color:var(--color-text-primary);width:72px;flex-shrink:0}
.pd-qty-stepper{display:inline-flex;align-items:stretch;height:44px;border:1px solid var(--color-border);border-radius:4px;background:#fff;overflow:hidden}
.pd-qty-btn, .pd-qty-btn:hover, .pd-qty-btn:disabled{width:44px;padding:0;border:none;border-radius:0;background:#fff;color:var(--color-text-primary);font-size:18px;font-weight:400;line-height:1;cursor:pointer;transition:none}
.pd-qty-btn:hover{background:var(--color-surface)}
.pd-qty-btn:disabled{color:var(--color-text-disabled);cursor:not-allowed}
.pd-qty-stepper .pd-qty-input, .pd-qty-stepper .pd-qty-input:focus{width:64px;padding:0 4px;border:none;border-left:1px solid var(--color-border);border-right:1px solid var(--color-border);border-radius:0;background:#fff;font-size:15px;font-weight:600;color:var(--color-text-primary);text-align:center;-moz-appearance:textfield;appearance:textfield}
.pd-qty-input::-webkit-outer-spin-button, .pd-qty-input::-webkit-inner-spin-button{-webkit-appearance:none;margin:0}
.pd-qty-unit{font-size:13px;color:var(--color-text-secondary)}
.pd-divider{border:none;border-top:1px solid var(--color-border);margin:14px 0}
/* 가격 */
.pd-price-row{display:flex;align-items:baseline;gap:8px;margin-bottom:4px}
.pd-price-label{font-size:15px;color:var(--color-text-secondary);font-weight:500;min-width:40px}
.pd-price-val{font-size:28px;font-weight:600;color:var(--color-text-primary);letter-spacing:-0.5px;line-height:1.2}
/* 어드민/내부(등급별 4줄)는 라벨·금액 모두 작게 + 볼드 제거 */
.pd-price-grade{display:flex;flex-direction:column;gap:2px}
.pd-price-grade .pd-price-label{font-size:13px;font-weight:400}
.pd-price-grade .pd-price-val{font-size:16px;font-weight:400;letter-spacing:0}
.pd-price-grade .pd-price-sale,.pd-price-grade .pd-price-cost{font-weight:400}
.pd-price-unit{font-size:15px;color:var(--color-text-secondary)}
/* 스펙 */
.pd-spec-rows{display:flex;flex-direction:column;gap:0}
.pd-spec-row{display:flex;gap:12px;padding:7px 0;border-bottom:1px solid var(--color-bg-secondary)}
.pd-spec-row:last-child{border-bottom:none}
.pd-spec-key{font-size:13px;font-weight:700;color:var(--color-text-primary);width:72px;flex-shrink:0}
.pd-spec-val{font-size:13px;color:var(--color-text-secondary)}
/* 제품 설명 */
.pd-desc{font-size:13px;color:#555;line-height:1.8;margin-top:4px}
/* 견적 버튼 */
.pd-btn-row{display:flex;flex-wrap:wrap;gap:10px;margin-top:auto;padding-top:20px}
.pd-login-notice{width:100%;font-size:12px;color:var(--color-text-secondary);text-align:center;padding-top:4px}
.btn-pd-action{flex:1;height:52px;background:#111;color:#fff;border:none;border-radius:4px;font-size:15px;font-weight:600;cursor:pointer;letter-spacing:-0.3px}
.btn-pd-action:hover{background:#333}
/* ── 하단 탭 ──────────────────────────────────────── */
.pd-tabs-wrap{margin-top:40px}
.pd-tabs{display:flex;gap:0;width:100%}
.pd-tab-btn{flex:1;height:50px;padding:0;font-size:15px;font-weight:700;border:none;cursor:pointer;border-radius:0;letter-spacing:-0.5px}
.pd-tab-btn.active{background:#111;color:#fff}
.pd-tab-btn:not(.active){background:#eee;color:#777}
.pd-tab-panel{display:none;border:none;padding:28px 0}
.pd-tab-panel.active{display:block}
/* 시공사례 갤러리 */
.gallery-layout{display:grid;grid-template-columns:196px minmax(0,1fr);gap:16px}
/* 썸네일: 정사각형으로 통일(가운데 기준 잘라 채움 — 마스터님 2026-12-15) */
.gallery-thumbs{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;align-content:start}
.gallery-thumb{width:auto;aspect-ratio:1/1;border:1px solid var(--color-border);border-radius:4px;overflow:hidden;cursor:pointer;background:#fff}
.gallery-thumb img{display:block;width:100%;height:100%;object-fit:cover;object-position:center}
.gallery-thumb.active,.gallery-thumb:hover{border-color:#004ea1}
/* 큰 사진 칸: 흰 바탕·원본 비율 그대로(contain), 칸 높이·폭 고정이라 사진을 바꿔도 화면이 움직이지 않음(마스터님 2026-12-15) */
.gallery-main{position:relative;border-radius:8px;overflow:hidden;background:#fff;height:500px;display:flex;align-items:center;justify-content:center}
.gallery-main img{width:100%;height:100%;object-fit:contain;cursor:zoom-in}
/* 이전·다음 화살표, 크게 보기 아이콘 — 누르거나 올려도 배경이 아주 옅게만 바뀜(frontend-ui.md 8장) */
.gallery-nav,.gallery-nav:hover{position:absolute;top:50%;transform:translateY(-50%);width:40px;height:40px;padding:0;border:1px solid #DDDDDD;border-radius:50%;background:#fff;color:#333333;box-shadow:0 2px 8px rgba(0,0,0,0.08)}
.gallery-nav:hover{background:#F7F7F7}
.gallery-nav.prev{left:16px}
.gallery-nav.next{right:16px}
.gallery-zoom,.gallery-zoom:hover{position:absolute;right:16px;bottom:16px;width:40px;height:40px;padding:0;border:none;border-radius:4px;background:rgba(0,0,0,0.55);color:#fff}
.gallery-zoom:hover{background:rgba(0,0,0,0.65)}
.gallery-nav svg,.gallery-zoom svg{display:block;width:20px;height:20px}
/* 크게 보기 창: 원본 사진을 화면 크기 안에서 비율 그대로 */
.gallery-viewer{position:fixed;inset:0;z-index:2000;display:none;align-items:center;justify-content:center;background:rgba(0,0,0,0.85)}
.gallery-viewer.open{display:flex}
.gallery-viewer img{max-width:calc(100vw - 160px);max-height:calc(100vh - 120px);object-fit:contain;background:#fff}
.gallery-viewer .gv-close,.gallery-viewer .gv-close:hover{position:absolute;top:16px;right:16px;width:40px;height:40px;padding:0;border:none;border-radius:50%;background:rgba(255,255,255,0.12);color:#fff}
.gallery-viewer .gv-close:hover{background:rgba(255,255,255,0.2)}
.gallery-viewer .gv-close svg{display:block;width:24px;height:24px}
.gallery-viewer .gallery-nav.prev{left:24px}
.gallery-viewer .gallery-nav.next{right:24px}
.gallery-viewer .gv-count{position:absolute;bottom:24px;left:50%;transform:translateX(-50%);color:#fff;font-size:14px;line-height:1.3}
/* 상용콘크리트 상품: 주요·세부 치수(기존 표 머리 굵은 선·회색 구분선과 같은 모양) */
.pd-dim{margin-top:28px}
.pd-dim h2{font-size:16px;font-weight:700;margin:0 0 10px;color:var(--color-text-primary)}
.pd-dim-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));border-top:2px solid var(--color-text-primary)}
.pd-dim-grid div{display:flex;justify-content:space-between;gap:8px;padding:10px 12px;border-bottom:1px solid var(--color-border);font-size:13px;min-width:0}
.pd-dim-grid b{font-weight:600;color:var(--color-text-primary);overflow-wrap:anywhere}
.pd-dim-grid span{color:var(--color-text-secondary);white-space:nowrap}
/* 규격 이미지(도면 등 — products.image_spec_url, 사용자 결정 2026-11-13): 있을 때만 */
.pd-spec-img{margin-top:28px}
.pd-spec-img h2{font-size:16px;font-weight:700;margin:0 0 10px;color:var(--color-text-primary)}
.pd-spec-img figure{margin:0;border-top:2px solid var(--color-text-primary);padding:16px 0;text-align:center}
.pd-spec-img img{max-width:100%;max-height:640px;height:auto;object-fit:contain}
/* 다른 규격 그리드 */
.pd-others-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:12px}
.pd-other-card{border:1px solid var(--color-border);border-radius:8px;overflow:hidden;cursor:pointer;text-decoration:none;display:block;transition:border-color 0.15s}
.pd-other-card:hover{border-color:#004ea1}
.pd-other-img{aspect-ratio:4/3;background:var(--color-bg-secondary);overflow:hidden}
.pd-other-img img{width:100%;height:100%;object-fit:cover}
.pd-other-img-empty{width:100%;height:100%;display:flex;align-items:center;justify-content:center;font-size:11px;color:var(--color-text-secondary)}
.pd-other-info{padding:10px 12px}
.pd-other-spec{font-size:14px;font-weight:700;color:var(--color-text-primary);line-height:1.4;margin-bottom:4px;word-break:break-all}
.pd-other-name{font-size:11px;color:var(--color-text-secondary);display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical;overflow:hidden}
/* 주문/배송 탭 그룹 */
.pd-tabs-wrap2{margin-top:32px}
.pd-tab-panel2{display:none;padding:28px 0}
.pd-tab-panel2.active{display:block}
/* 주문/배송 안내 */
.pd-info-text h4{font-size:15px;font-weight:700;color:var(--color-text-primary);margin:0 0 10px;padding-bottom:6px;border-bottom:2px solid var(--color-border)}
.pd-info-text h4+h4{margin-top:28px}
.pd-info-text ul{margin:0;padding-left:18px;display:flex;flex-direction:column;gap:8px}
.pd-info-text li{font-size:14px;color:var(--color-text-secondary);line-height:1.7}
.pd-info-text li strong{color:var(--color-text-primary);font-weight:600}
.pd-info-text ul+h4{margin-top:28px}
.pd-info-more{margin:20px 0 0;font-size:13px;color:var(--color-text-secondary)}
.pd-info-more a{color:var(--color-primary);text-decoration:underline}
@media(max-width:800px){
  .pd-body{grid-template-columns:1fr}
  .pd-img-area{padding:20px}
  .pd-img-area:has(.pd-img-empty-msg){min-height:280px}
  .pd-img-area img{max-height:560px}
  .pd-info-area{border-left:none;border-top:1px solid var(--color-border)}
  .pd-price-val{font-size:24px}
  .pd-price-grade .pd-price-val{font-size:15px}
  .gallery-layout{grid-template-columns:minmax(0,1fr)}
  .gallery-main{height:420px}
  .gallery-thumbs{grid-template-columns:repeat(6,minmax(0,1fr))}
}
@media(max-width:640px){
  /* 모바일: 1열 그리드가 내용(긴 규격·버튼) 폭만큼 넓어져 오른쪽이 잘리던 문제 → 열·정보 영역 최소 폭 0 */
  .pd-wrap{padding-top:20px;padding-bottom:48px}   /* 좌우 여백은 main(16px) 한 번만 — styles.css 모바일 공통 */
  .pd-title-row{margin-bottom:14px;gap:6px}
  /* 위치 표시: 긴 분류·상품명이면 한 줄로 이어져 화면 밖으로 넘치던 것 → 줄바꿈 허용 */
  .pd-breadcrumb{flex-wrap:wrap;flex-shrink:1;min-width:0;row-gap:2px;line-height:1.5}
  .pd-breadcrumb > *{min-width:0;overflow-wrap:anywhere}
  .pd-body{grid-template-columns:minmax(0,1fr)}
  .pd-img-area{padding:16px}
  .pd-img-area:has(.pd-img-empty-msg){min-height:220px}
  .pd-img-area img{max-height:440px}
  .pd-info-area{min-width:0;padding:20px 16px}
  .pd-product-name{font-size:21px}
  .pd-fav-btn{min-width:0}
  .pd-price-row{flex-wrap:wrap;row-gap:0}
  .pd-spec-val{min-width:0;overflow-wrap:anywhere}
  /* 견적에 넣기·견적 요청: 한 줄 2개(좁으면 글자 줄바꿈 없이 균등) */
  .btn-pd-action{min-width:0;flex:1 1 0;padding:0 8px}
  /* 모바일: 상세정보는 고정하지 않고 견적 버튼 줄만 화면 하단에 고정(마스터님 12-15, 쿠팡·11번가 모바일 방식) */
  .pd-btn-row{position:fixed;left:0;right:0;bottom:0;z-index:700;margin:0;padding:8px 16px calc(8px + env(safe-area-inset-bottom));gap:8px;background:#fff;border-top:1px solid var(--color-border);box-shadow:0 -4px 12px rgba(0,0,0,0.06)}
  .pd-btn-row .btn-pd-action{height:48px}
  .pd-login-notice{padding-top:0}
  body{padding-bottom:calc(96px + env(safe-area-inset-bottom))}   /* 고정 버튼 줄에 아래 내용(하단 정보 포함)이 가려지지 않게 */
  body .qc-fab{bottom:calc(104px + env(safe-area-inset-bottom))}   /* AI 빠른 상담 버튼이 버튼 줄과 겹치지 않게 */
  /* 하단 탭·다른 규격 */
  .pd-tabs-wrap{margin-top:28px}
  .pd-tab-btn{height:46px;font-size:14px}
  .pd-tab-panel,.pd-tab-panel2{padding:20px 0}
  .pd-others-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
  .gallery-main{height:260px}
  .gallery-thumbs{grid-template-columns:repeat(4,minmax(0,1fr))}
  .gallery-nav,.gallery-nav:hover{width:32px;height:32px}
  .gallery-nav.prev{left:8px}
  .gallery-nav.next{right:8px}
  .gallery-zoom,.gallery-zoom:hover{right:8px;bottom:8px;width:32px;height:32px}
  .gallery-viewer img{max-width:100vw;max-height:calc(100vh - 160px)}
  .gallery-viewer .gallery-nav.prev{left:8px}
  .gallery-viewer .gallery-nav.next{right:8px}
  /* 견적 수량: 라벨·스테퍼·단위가 한 줄에 들어가도록 폭만 줄임(높이 44px 유지) */
  .pd-qty-row{gap:8px}
  .pd-qty-label{width:auto}
  .pd-qty-btn, .pd-qty-btn:hover, .pd-qty-btn:disabled{width:40px}
  .pd-qty-stepper .pd-qty-input, .pd-qty-stepper .pd-qty-input:focus{width:52px}
}
</style>

<div class="pd-wrap">
    <!-- 타이틀 + 브레드크럼 -->
    <div class="pd-title-row">
        <div class="pd-page-title"><span>선택품목</span> 상세보기</div>
        <div class="pd-breadcrumb">
            <a href="/index.php">홈</a>
            <?php if ($p['root_name']): ?>
            <svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
            <a href="/products.php?category=<?= (int)$p['root_id'] ?>"><?= e($p['root_name']) ?></a>
            <?php endif; ?>
            <?php if ($p['mid_name']): ?>
            <svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
            <a href="/products.php?category=<?= (int)$p['mid_id'] ?>"><?= e($p['mid_name']) ?></a>
            <?php endif; ?>
            <svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
            <a href="/products.php?category=<?= (int)$p['cat_id'] ?>"><?= e($p['cat_name']) ?></a>
            <svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
            <span><?= e($p['name']) ?></span>
        </div>
    </div>

    <!-- 본문 -->
    <div class="pd-body">
        <!-- 좌: 대형 이미지 -->
        <div class="pd-img-area">
            <?php if ($p['image_url']): ?>
                <img src="<?= e($p['image_url']) ?>" alt="<?= e($p['name']) ?>" id="main-prod-img">
            <?php else: ?>
                <span class="pd-img-empty-msg">이미지 준비 중</span>
            <?php endif; ?>
        </div>

        <!-- 우: 제품 정보 -->
        <div class="pd-info-area">
            <div class="pd-product-name"><?= e($p['name']) ?></div>
            <?php if (!empty($p['description'])): ?>
            <div class="pd-desc"><?= nl2br(e($p['description'])) ?></div>
            <?php endif; ?>
            <div class="pd-badge-row">
                <button type="button" class="pd-fav-btn<?= $isFavorite ? ' is-added' : '' ?>" id="pd-fav-btn"
                        data-pid="<?= (int)$p['id'] ?>" data-logged-in="<?= $loggedIn ? '1' : '0' ?>"><?= $isFavorite ? '관심상품에 추가됨' : '관심상품에 추가' ?></button>
            </div>

            <hr class="pd-divider">

            <?php if ($p['price_b2c'] > 0):
                $pb = price_bundle($p);
                $tier = price_tier();
                $unit = $sp['unit'] ? ' / '.$sp['unit'] : '';
            ?>
            <?php if ($tier === 'internal'):
                $mk = static fn(int $pr): string => ($r = markup_rate($pr, (int) $pb['cost'])) === null ? '' : ' <span class="pd-price-margin">매입가 대비 ' . ($r >= 0 ? '+' : '') . $r . '%</span>';
            ?>
                <div class="pd-price-grade">
                <div class="pd-price-row"><span class="pd-price-label">판매가</span><span class="pd-price-val"><?= number_format($pb['list']) ?></span><span class="pd-price-unit">원<?= $unit ?> <small>(부가세별도)</small></span><?= $mk($pb['list']) ?></div>
                <div class="pd-price-row"><span class="pd-price-label">개인할인가<?= $pb['rate'] > 0 ? ' ('.$pb['rate'].'%)' : '' ?></span><span class="pd-price-val pd-price-sale"><?= number_format($pb['customer']) ?></span><span class="pd-price-unit">원<?= $unit ?></span><?= $mk($pb['customer']) ?></div>
                <div class="pd-price-row"><span class="pd-price-label">기업할인가</span><span class="pd-price-val pd-price-sale"><?= number_format($pb['corporate']) ?></span><span class="pd-price-unit">원<?= $unit ?></span><?= $mk($pb['corporate']) ?></div>
                <div class="pd-price-row pd-price-internal"><span class="pd-price-label">매입가</span><span class="pd-price-val pd-price-cost"><?= number_format($pb['cost']) ?></span><span class="pd-price-unit">원<?= $unit ?> <small>내부용</small></span></div>
                </div>
            <?php elseif ($tier === 'customer' && $pb['has_customer_discount']): ?>
                <div class="pd-price-row"><span class="pd-price-label">판매가</span><del class="pd-price-was"><?= number_format($pb['list']) ?>원</del></div>
                <div class="pd-price-row"><span class="pd-price-label">회원할인가</span><span class="pd-price-val pd-price-sale"><?= number_format($pb['customer']) ?></span><span class="pd-price-unit">원<?= $unit ?> <small>(부가세별도)</small></span></div>
            <?php elseif ($tier === 'corporate' && $pb['has_corporate_discount']): ?>
                <div class="pd-price-row"><span class="pd-price-label">판매가</span><del class="pd-price-was"><?= number_format($pb['list']) ?>원</del></div>
                <div class="pd-price-row"><span class="pd-price-label">기업회원가</span><span class="pd-price-val pd-price-sale"><?= number_format($pb['corporate']) ?></span><span class="pd-price-unit">원<?= $unit ?> <small>(부가세별도)</small></span></div>
            <?php else: ?>
                <div class="pd-price-row"><span class="pd-price-label">판매가</span><span class="pd-price-val"><?= number_format($pb['list']) ?></span><span class="pd-price-unit">원<?= $unit ?> <small>(부가세별도)</small></span></div>
            <?php endif; ?>
            <hr class="pd-divider">
            <?php else: ?>
            <div class="pd-price-row">
                <span class="pd-price-label">판매가</span>
                <span class="pd-price-val pd-price-ask">견적문의</span>
            </div>
            <hr class="pd-divider">
            <?php endif; ?>

            <?php $vnames = render_vendor_names($p['vendor_names'] ?? null, true); ?>
            <?php if ($vnames !== '' || $sp['spec'] || $sp['unit'] || $sp['weight'] || $sp['load'] || $sp['freight']): ?>
            <div class="pd-spec-rows">
                <?php if ($vnames !== ''): ?><div class="pd-spec-row"><span class="pd-spec-key">공급업체</span><span class="pd-spec-val pd-vendor-val"><?= $vnames ?></span></div><?php endif; ?>
                <?php if ($sp['spec']):   ?><div class="pd-spec-row"><span class="pd-spec-key">규격</span><span class="pd-spec-val"><?= e($sp['spec']) ?></span></div><?php endif; ?>
                <?php if ($sp['unit']):   ?><div class="pd-spec-row"><span class="pd-spec-key">단위</span><span class="pd-spec-val"><?= e($sp['unit']) ?></span></div><?php endif; ?>
                <?php if ($sp['weight']): ?><div class="pd-spec-row"><span class="pd-spec-key">중량</span><span class="pd-spec-val"><?= e($sp['weight']) ?></span></div><?php endif; ?>
                <?php if ($sp['load']):   ?><div class="pd-spec-row"><span class="pd-spec-key">상차수량</span><span class="pd-spec-val"><?= e($sp['load']) ?></span></div><?php endif; ?>
                <?php if ($sp['freight']): ?><div class="pd-spec-row"><span class="pd-spec-key">운반비예상</span><span class="pd-spec-val"><?= e($sp['freight']) ?></span></div><?php endif; ?>
            </div>
            <hr class="pd-divider">
            <?php endif; ?>

            <?php
            // ── 물량·운반 계산기: 단위중량(kg)이 있으면 수량→총중량·권장차량 산출 ──
            $unitKg = freight_unit_kg((string) ($sp['weight'] ?? '')); // '2,640kg' 천단위 쉼표 허용
            $frUnit = $sp['unit'] ?: '개';
            ?>
            <!-- 견적 수량: '견적에 넣기'로 담을 수량. 운반비 계산기 수량(frQty)과 양방향 동기화. 범위는 장바구니 API와 같은 1~99999 -->
            <div class="pd-qty-row">
                <span class="pd-qty-label" id="pdQtyLabel">견적 수량</span>
                <div class="pd-qty-stepper" role="group" aria-labelledby="pdQtyLabel">
                    <button type="button" class="pd-qty-btn" id="pdQtyMinus" aria-label="견적 수량 줄이기" disabled>&minus;</button>
                    <input type="number" class="pd-qty-input" id="pdQty" value="1" min="1" max="99999" step="1" inputmode="numeric" aria-label="견적 수량">
                    <button type="button" class="pd-qty-btn" id="pdQtyPlus" aria-label="견적 수량 늘리기">+</button>
                </div>
                <?php if ($sp['unit']): ?><span class="pd-qty-unit"><?= e($sp['unit']) ?></span><?php endif; ?>
            </div>
            <hr class="pd-divider">
            <?php if ($unitKg > 0): ?>
            <style>
            /* 운반비 계산기(시안 FreightDetailAfter 12-07, 지역 = 시·군 + 검색 + 경유지) */
            .pf-in{display:flex;align-items:center;gap:8px}
            .pf-in label{width:38px;font-size:13px;color:#777777}
            .pf-in input{width:90px;padding:8px 8px;border:1px solid #DDDDDD;border-radius:4px;font-size:14px;font-family:inherit;background:#F3F3F3}
            .pf-u{font-size:13px;color:#777777}
            .pf-dest{display:flex;align-items:center;gap:8px;margin-top:8px}
            .pf-lb{flex-shrink:0;width:40px;font-size:13px;color:#777777}
            .pf-dest select{flex:1 1 0;min-width:0;height:40px;padding:0 32px 0 12px;border:1px solid #DDDDDD;border-radius:4px;font-size:14px;font-family:inherit;color:#222222;-webkit-appearance:none;appearance:none;background:#fff url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='10' height='6' viewBox='0 0 10 6'><path d='M1 1l4 4 4-4' fill='none' stroke='%23777777' stroke-width='1.5'/></svg>") no-repeat right 12px center}
            .pf-dest select:focus,.pf-q:focus{outline:none;border-color:#004EA1}
            .pf-q{flex:1 1 0;min-width:0;height:40px;padding:0 12px;border:1px solid #DDDDDD;border-radius:4px;font-size:14px;font-family:inherit;color:#222222;background:#fff}
            .pf-ic{flex-shrink:0;width:40px;height:40px;display:flex;align-items:center;justify-content:center;border:1px solid #DDDDDD;border-radius:4px;background:#fff;color:#555555;cursor:pointer;font-size:12px;font-family:inherit;padding:0}
            .pf-qw{position:relative;flex:1 1 0;min-width:0;display:flex}
            .pf-qw .pf-q{flex:1 1 0}
            .pf-sg{position:absolute;left:0;right:0;top:100%;z-index:100;list-style:none;margin:2px 0 0;padding:0;max-height:282px;overflow-y:auto;border:1px solid #DDDDDD;border-radius:0;background:#fff;box-shadow:0 4px 10px rgba(0,0,0,0.08)}
            .pf-sg li{border-bottom:1px solid #EEEEEE}
            .pf-sg li:last-child{border-bottom:none}
            .pf-sg button{display:block;width:100%;height:34px;text-align:left;padding:0 12px;border-radius:0;border:none;background:none;font-size:13px;font-family:inherit;color:#222222;cursor:pointer}
            .pf-sg button:hover{background:#F5F5F5}
            .pf-sg .none{padding:8px 12px;font-size:13px;color:#777777}
            .pf-via{display:flex;align-items:center;gap:8px;margin:12px 0 0 48px;font-size:13px;color:#222222;cursor:pointer}
            .pf-via input{width:16px;height:16px;margin:0;accent-color:#004EA1}
            .rt{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 12px;margin:2px 0 8px;padding:12px 0;border-top:1px solid #e2e8f4;border-bottom:1px solid #e2e8f4}
            .rt-i{display:flex;align-items:center;gap:8px;min-width:0;font-size:14px;color:#222222}
            .rt-b{flex-shrink:0;width:40px;height:40px;border-radius:50%;background:#EEF4FB;border:1px solid #A9C4E4;color:#004EA1;font-size:12px;font-weight:600;display:flex;align-items:center;justify-content:center}
            .rt-v{min-width:0;overflow-wrap:anywhere}
            .pf-wait{font-size:13px;color:#777777}
            .pf-calc{display:block;width:100%;height:44px;margin-top:12px;background:#004EA1;color:#fff;border:none;border-radius:4px;font-size:14px;font-weight:600;font-family:inherit;cursor:pointer}
            .pf-calc:hover{background:#003A7A}
            .pf-out{margin-top:12px;font-size:14px;color:#222222;line-height:1.6}
            .pf-out strong{color:#004EA1;font-weight:700}
            .pf-sub{font-size:12.5px;color:#777777}
            .pd-freight{padding:16px}
            /* 예상 운임 = 이름 왼쪽, 금액 오른쪽 크게(시안 12-08) */
            .pf-t{display:flex;align-items:center;gap:8px;font-size:16px;font-weight:700;color:#222222;line-height:1.4;margin-bottom:12px}
            .pf-tic{flex-shrink:0;color:#004EA1}
            .pf-cost{display:flex;justify-content:space-between;align-items:baseline;gap:8px;margin-top:8px;font-size:15px;font-weight:700;color:#222222}
            .pf-cost small{margin-left:4px;font-size:12px;font-weight:400;color:#777777}
            .pf-cost strong{color:#e12020;font-size:20px;font-weight:800;white-space:nowrap}
            .pf-ask{color:#222222;font-size:18px;font-weight:700}
            .pf-dest .dd{flex:1 1 0}
            @media (max-width:600px){
              .pf-br{display:none}
              .pf-ic{width:44px;height:44px}
              .pf-q{height:44px}
              .rt{gap:8px}
            }
            .pf-sur{margin-top:4px;font-size:13px;color:#222222;line-height:1.6}
            .pf-sur b{font-weight:600}
            .pf-note{margin:12px 0 0;padding:8px 0 0;border-top:1px solid #e2e8f4;list-style:none}
            .pf-note li{position:relative;padding-left:0;font-size:12px;color:#777777;line-height:1.6}
            .pf-note a{color:#004EA1;text-decoration:underline}
            .pf-sg[hidden],.pf-dest[hidden]{display:none}
            /* 출발지 = 상품 업체의 지역(고를 수 없음, 시안 FreightDetailAfter 12-08) */
            .pf-from{display:flex;align-items:center;gap:8px;margin-top:8px;min-height:24px}
            .pf-from-v{font-size:14px;color:#222222}
            </style>
            <?php $frOrigin = freight_product_origin($p['external_source'] ?? null, freight_vendor_origins(db())); ?>
            <div class="pd-freight" data-pid="<?= (int) $p['id'] ?>" data-unitkg="<?= $unitKg ?>">
                <div class="pd-freight-title pf-t"><svg class="pf-tic" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"></path><path d="M15 18H9"></path><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"></path><circle cx="17" cy="18" r="2"></circle><circle cx="7" cy="18" r="2"></circle></svg>물량·운반비 계산기</div>
                <div class="pf-in"><label for="frQty">수량</label><input type="number" id="frQty" min="1" max="99999" value="1" oninput="updateFreightWeight()"><span class="pf-u"><?= e($frUnit) ?></span></div>
                <div class="pf-from"><span class="pf-lb">출발지</span><span class="pf-from-v" id="frFrom"><?= e($frOrigin['label']) ?></span></div>
                <div class="pf-dest"><span class="pf-lb">도착지</span><span id="frDestBox" style="display:contents"></span></div>
                <label class="pf-via"><input type="checkbox" id="frViaOn">경유지 추가</label>
                <div class="pf-dest" id="frViaRow" hidden><span class="pf-lb">경유지</span><span id="frViaBox" style="display:contents"></span></div>
                <button type="button" class="pf-calc" onclick="calcFreight()">운임비 계산</button>
                <div class="pf-out" id="frOut" aria-live="polite"></div>
                <!-- 안내 = 견적 요청 화면·AI 빠른 상담 견적 목록과 같은 문장(마스터님 12-10) + 이 화면에만 있던 문장(단위중량·차량 수급) -->
                <ul class="pf-note">
                    <li>※ 예상 운반비는 부가세 별도, 지게차 상하차·편도 기준입니다. (단위중량 <?= number_format($unitKg) ?>kg)</li>
                    <li>※ 크레인·수작업 하차 또는 대형차 진입이 어려운 현장은 추가 운반비가 <br class="pf-br">발생할 수 있습니다.</li>
                    <li>※ 중량 미확인 품목은 운반비 산정에서 제외되며, 최종 운반비는 담당자 확인 후 안내·확정됩니다.</li>
                    <li>※ 저상(로베드) 차량이 필요한 화물은 운반비를 별도 안내드립니다.</li>
                    <li>※ 예상 운반비는 차량 수급 상황에 따라 달라질 수 있으며, 실제 운반비는 <br class="pf-br"><a href="/estimate.php">견적요청</a> 시 확정됩니다.</li>
                </ul>
            </div>
            <link rel="stylesheet" href="/assets/freight-region.css?v=20261209b">
            <script src="/assets/freight-region.js?v=20261209"></script>
            <script>
            (function(){
              var box=document.querySelector('.pd-freight'); if(!box) return;
              var pid=box.dataset.pid, uk=parseFloat(box.dataset.unitkg||'0');
              var out=document.getElementById('frOut'), ctrl=null;
              var DATA=<?= json_encode(freight_region_js_data(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
              var CLS={sel:'',ic:'pf-ic',qw:'pf-qw',q:'pf-q',sg:'pf-sg'};
              function changed(){ window.updateFreightWeight(); }
              var dest=FreightRegion(document.getElementById('frDestBox'),{data:DATA,cls:CLS,name:'도착지',autoOpen:true,onChange:changed});
              var via=FreightRegion(document.getElementById('frViaBox'),{data:DATA,cls:CLS,name:'경유지',autoOpen:true,onChange:changed});
              var viaOn=document.getElementById('frViaOn'), viaRow=document.getElementById('frViaRow');
              viaOn.onchange=function(){ viaRow.hidden=!viaOn.checked; changed(); };
              function esc(t){ var d=document.createElement('div'); d.textContent=t; return d.innerHTML; }
              function frInput(){
                var q=Math.max(1, parseInt((document.getElementById('frQty').value||'1'),10));
                var tot=uk*q;
                var totStr = tot>=1000 ? (Math.round(tot/100)/10).toLocaleString()+'톤('+Math.round(tot).toLocaleString()+'kg)' : Math.round(tot).toLocaleString()+'kg';
                return {q:q, dest:dest.get(), via:viaOn.checked?via.get():'', totStr:totStr};
              }
              // 수량·지역 변경: 총중량만 다시 표시(운임 조회 없음). 표시 중인 운임·진행 중인 조회는 지워 다른 조건의 운임이 남지 않게 함
              window.updateFreightWeight=function(){
                var v=frInput();
                if(ctrl){ ctrl.abort(); ctrl=null; }
                out.innerHTML='총중량 <strong>'+v.totStr+'</strong>';
              };
              // '운임비 계산' 버튼을 눌렀을 때만 예상 운임 조회
              window.calcFreight=function(){
                var v=frInput();
                if(!v.dest){ out.innerHTML='총중량 <strong>'+v.totStr+'</strong><div class="pf-wait">도착지를 선택해 주세요.</div>'; return; }
                if(viaOn.checked && !v.via){ out.innerHTML='총중량 <strong>'+v.totStr+'</strong><div class="pf-wait">경유지를 선택해 주세요.</div>'; return; }
                out.innerHTML='총중량 <strong>'+v.totStr+'</strong><div class="pf-wait">운임 계산 중…</div>';
                if(ctrl) ctrl.abort(); ctrl=new AbortController();
                fetch('/api/freight.php?product_id='+encodeURIComponent(pid)+'&dest='+encodeURIComponent(v.dest)+(v.via?'&via='+encodeURIComponent(v.via):'')+'&qty='+v.q,{signal:ctrl.signal})
                  .then(function(r){return r.json();})
                  .then(function(d){
                    if(!d.ok){ out.innerHTML='총중량 <strong>'+v.totStr+'</strong><div class="pf-sur">'+esc(d.error||'운반비를 계산하지 못했습니다.')+'</div>'; return; }
                    if(d.status==='negotiate'){ out.innerHTML='총중량 <strong>'+v.totStr+'</strong><div class="pf-cost"><span>예상 운임</span><span class="pf-ask">별도 문의</span></div><div class="pf-sur">'+esc(d.msg)+'</div>'; return; }
                    var rt='<div class="rt"><div class="rt-i"><span class="rt-b">출발</span><span class="rt-v">'+esc(d.origin||'')+'</span></div>';
                    if(d.via) rt+='<div class="rt-i"><span class="rt-b">경유</span><span class="rt-v">'+esc(d.via)+'</span></div>';
                    rt+='<div class="rt-i"><span class="rt-b">도착</span><span class="rt-v">'+esc(d.dest)+'</span></div>';
                    rt+='<div class="rt-i"><span class="rt-b">거리</span><span class="rt-v">약 '+Math.round(d.km).toLocaleString()+'km</span></div>';
                    rt+='<div class="rt-i"><span class="rt-b">중량</span><span class="rt-v">'+v.totStr+'</span></div>';
                    rt+='<div class="rt-i"><span class="rt-b">차량</span><span class="rt-v">'+esc(d.trucks)+'</span></div></div>';
                    rt+='<div class="pf-cost"><span>예상 운임<small>(VAT 별도)</small></span><strong>'+d.freight.toLocaleString()+'원</strong></div>';
                    (d.lines||[]).concat(d.why||[]).forEach(function(t){ rt+='<div class="pf-sur">'+esc(t)+'</div>'; });
                    out.innerHTML=rt;
                  })
                  .catch(function(e){ if(e.name!=='AbortError') out.innerHTML='총중량 <strong>'+v.totStr+'</strong><div class="pf-sur">운반비를 계산하지 못했습니다. 잠시 후 다시 시도해 주세요.</div>'; });
              };
              updateFreightWeight();
            })();
            </script>
            <hr class="pd-divider">
            <?php endif; ?>

            <div class="pd-btn-row">
                <?php if (!$loggedIn): ?>
                <button class="btn-pd-action" onclick="openAuthModal('login')">견적에 넣기</button>
                <button class="btn-pd-action" onclick="openAuthModal('login')">견적 요청</button>
                <div class="pd-login-notice">견적·주문은 로그인 후 이용 가능합니다</div>
                <?php else: ?>
                <button class="btn-pd-action" onclick="addCart(<?= (int)$p['id'] ?>)">견적에 넣기</button>
                <button class="btn-pd-action" onclick="location.href='/estimate.php'">견적 요청</button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php foreach ([['주요 치수', $dimMain], ['세부 치수', $dimDetail]] as [$dimTitle, $dimList]): if (!$dimList) { continue; } ?>
    <section class="pd-dim" aria-label="<?= e($dimTitle) ?>">
        <h2><?= e($dimTitle) ?></h2>
        <div class="pd-dim-grid"><?php foreach ($dimList as [$k, $v]): ?><div><b><?= e($k) ?></b><span><?= e($v) ?></span></div><?php endforeach; ?></div>
    </section>
    <?php endforeach; ?>

    <?php if (!empty($p['image_spec_url'])): ?>
    <section class="pd-spec-img" aria-label="규격 이미지">
        <h2>규격 이미지</h2>
        <figure><img src="<?= e($p['image_spec_url']) ?>" alt="<?= e($p['name']) ?> 규격 이미지" loading="lazy"></figure>
    </section>
    <?php endif; ?>

    <!-- 하단 탭 -->
    <div class="pd-tabs-wrap">
        <div class="pd-tabs">
            <button class="pd-tab-btn active" onclick="showTab('gallery')" id="tab-btn-gallery">시공사례</button>
            <?php if ($others): ?>
            <button class="pd-tab-btn" onclick="showTab('others')" id="tab-btn-others">다른 규격</button>
            <?php endif; ?>
        </div>

        <!-- 시공사례 탭 -->
        <div class="pd-tab-panel active" id="tab-gallery">
            <?php if ($galleryImgs): ?>
            <div class="gallery-layout">
                <div class="gallery-thumbs">
                    <?php foreach ($galleryImgs as $i => $gi): ?>
                    <div class="gallery-thumb<?= $i===0?' active':'' ?>" data-idx="<?= (int)$i ?>" onclick="galleryGo(<?= (int)$i ?>)">
                        <img src="<?= e($gi['image_url']) ?>" alt="<?= e($gi['caption']) ?>">
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="gallery-main">
                    <img src="<?= e($galleryImgs[0]['image_url']) ?>" alt="<?= e($galleryImgs[0]['caption']) ?>" id="gallery-main-img" onclick="galleryOpen()">
                    <?php if (count($galleryImgs) > 1): ?>
                    <button type="button" class="gallery-nav prev" onclick="galleryStep(-1)" aria-label="이전 사진"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></button>
                    <button type="button" class="gallery-nav next" onclick="galleryStep(1)" aria-label="다음 사진"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></button>
                    <?php endif; ?>
                    <button type="button" class="gallery-zoom" onclick="galleryOpen()" aria-label="사진 크게 보기"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
                </div>
            </div>
            <div class="gallery-viewer" id="gallery-viewer" role="dialog" aria-modal="true" aria-label="시공사례 크게 보기" onclick="if(event.target===this)galleryClose()">
                <img src="" alt="" id="gallery-viewer-img">
                <?php if (count($galleryImgs) > 1): ?>
                <button type="button" class="gallery-nav prev" onclick="galleryStep(-1)" aria-label="이전 사진"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></button>
                <button type="button" class="gallery-nav next" onclick="galleryStep(1)" aria-label="다음 사진"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></button>
                <span class="gv-count" id="gallery-viewer-count"></span>
                <?php endif; ?>
                <button type="button" class="gv-close" onclick="galleryClose()" aria-label="닫기"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>
            <script>const GALLERY_IMGS = <?= json_encode(array_map(fn($g) => ['src' => (string)$g['image_url'], 'alt' => (string)$g['caption']], array_values($galleryImgs)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
            <?php else: ?>
            <p style="color:var(--color-text-secondary);font-size:14px;padding:24px 0">시공사례 이미지를 준비 중입니다.</p>
            <?php endif; ?>
        </div>

        <!-- 다른 규격 탭 -->
        <?php if ($others): ?>
        <div class="pd-tab-panel" id="tab-others">
            <div class="pd-others-grid">
                <?php foreach ($others as $o):
                    $osp = parse_spec_field($o['spec'] ?? '');
                ?>
                <a href="/product.php?id=<?= (int)$o['id'] ?>" class="pd-other-card">
                    <div class="pd-other-img">
                        <?php if ($o['image_url']): ?>
                            <img src="<?= e($o['image_url']) ?>" alt="<?= e($o['name']) ?>">
                        <?php else: ?>
                            <div class="pd-other-img-empty">이미지 없음</div>
                        <?php endif; ?>
                    </div>
                    <div class="pd-other-info">
                        <?php if ($osp['spec']): ?><div class="pd-other-spec"><?= str_replace('(', '<br>(', e($osp['spec'])) ?></div><?php endif; ?>
                        <div class="pd-other-name"><?= e($o['name']) ?></div>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- 주문/배송 탭 그룹 -->
        <div class="pd-tabs-wrap2">
            <div class="pd-tabs">
                <button class="pd-tab-btn active" onclick="showTab2('notice')" id="tab-btn-notice">주문시 유의사항</button>
                <button class="pd-tab-btn" onclick="showTab2('delivery')" id="tab-btn-delivery">배송/교환안내</button>
            </div>

        <!-- 주문시 유의사항 탭 -->
        <div class="pd-tab-panel2 active" id="tab2-notice">
            <div class="pd-info-text">
                <h4>주문시 유의사항</h4>
                <ul>
                    <li>본 제품은 건설자재 특성상 <strong>최소 주문수량</strong>이 있을 수 있습니다. 주문 전 담당자에게 확인해 주세요.</li>
                    <li>견적 요청 후 담당자가 확인하여 <strong>개별 연락</strong>드립니다. (영업일 기준 1~2일 소요)</li>
                    <li>현장 상황 및 수급 여건에 따라 납기일이 변경될 수 있습니다.</li>
                    <li>규격·수량·납기는 반드시 <strong>사전 협의</strong> 후 발주해 주시기 바랍니다.</li>
                    <li>주문 후 취소 시 기발생 물류비용이 청구될 수 있습니다.</li>
                    <li>수량을 잘못 계산해 반품하시는 경우 왕복 운송비와 상하차비는 고객 부담입니다. 수량 확인 후 주문해 주세요.</li>
                </ul>
            </div>
        </div>

        <!-- 배송/교환안내 탭 -->
        <div class="pd-tab-panel2" id="tab2-delivery">
            <div class="pd-info-text">
                <h4>배송 안내</h4>
                <ul>
                    <li>건설자재 특성상 <strong>화물 차량</strong>으로 배송되며, 배송비는 지역·수량·제품에 따라 별도 산정됩니다.</li>
                    <li>도서·산간 지역은 추가 운반비가 발생할 수 있습니다.</li>
                    <li>현장 진입이 어려운 경우 별도 협의가 필요합니다.</li>
                    <li>배송기간: 주문일로부터 <strong>7일 이내</strong> 배송됩니다. 주문 제작 상품이거나 생산 일정·재고·날씨로 늦어지는 경우 주문 확인 때 배송 예정일을 안내드립니다.</li>
                    <li>상품은 공급업체(제조 공장)에서 현장으로 바로 출고될 수 있습니다.</li>
                </ul>
                <h4>교환/반품 안내</h4>
                <ul>
                    <li>상품을 받은 날로부터 <strong>7일 이내</strong>에 교환·반품(청약철회)을 신청하실 수 있습니다.</li>
                    <li>받은 상품이 표시·광고 또는 계약 내용과 다른 경우 받은 날로부터 3개월 이내, 그 사실을 안 날(알 수 있었던 날)로부터 30일 이내에 신청하실 수 있습니다.</li>
                    <li>단순 변심에 의한 교환·반품 시 왕복 운송비와 상하차비는 고객 부담이며, 상품 하자·오배송의 경우 회사가 부담합니다.</li>
                    <li>반품 상품이 회수된 날로부터 3영업일 이내에 환불해 드립니다. 카드 결제는 카드 결제 취소로 환불됩니다.</li>
                </ul>
                <h4>교환/반품이 불가능한 경우</h4>
                <ul>
                    <li>고객의 책임으로 상품이 파손·훼손된 경우</li>
                    <li>현장에 설치·시공하는 등 사용하여 상품 가치가 크게 떨어진 경우</li>
                    <li>고객 요청에 따라 따로 제작·절단·가공한 상품으로, 주문 전에 교환·반품 제한을 안내받고 동의하신 경우</li>
                </ul>
                <p class="pd-info-more">기업회원의 사업용 구매는 개별 거래 조건을 따릅니다. 자세한 내용은 <a href="/terms.php#t4">이용약관 제4장</a>을 확인해 주세요.</p>
            </div>
        </div>
        </div><!-- /.pd-tabs-wrap2 -->
    </div><!-- /.pd-tabs-wrap -->
</div>

<script>
// 오른쪽 상품 정보 고정(데스크톱, 12-15): 헤더 바로 아래에 붙음. 화면보다 길면 내릴 땐 아래(견적 버튼)까지, 올릴 땐 위까지 보이게 top 을 조절
// 왼쪽 사진 높이 한도 = 오른쪽 정보 높이 − 위아래 여백(사진 칸이 항상 오른쪽보다 짧게, 원본 비율 유지)
(function () {
    var box = document.querySelector('.pd-info-area');
    if (!box) { return; }
    var img = document.getElementById('main-prod-img');
    var mq = window.matchMedia('(min-width: 801px)');
    var gap = 12, top = null, lastY = window.scrollY;
    function headerH() {
        var h = document.querySelector('.site-header');
        return h ? h.getBoundingClientRect().height : 0;
    }
    function fitImg() {
        if (!img) { return; }
        img.style.maxHeight = mq.matches ? Math.max(200, Math.min(840, box.offsetHeight - 65)) + 'px' : '';
    }
    function update() {
        var y = window.scrollY;
        if (!mq.matches) { box.style.top = ''; top = null; lastY = y; return; }
        var maxTop = headerH() + gap;
        var minTop = Math.min(maxTop, window.innerHeight - box.offsetHeight - gap);
        top = top === null ? maxTop : top - (y - lastY);
        top = Math.max(minTop, Math.min(maxTop, top));
        box.style.top = top + 'px';
        lastY = y;
    }
    window.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', function () { fitImg(); update(); });
    if (window.ResizeObserver) { new ResizeObserver(function () { fitImg(); update(); }).observe(box); }
    fitImg();
    update();
})();
function showTab(name) {
    document.querySelectorAll('#tab-btn-gallery, #tab-btn-others').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.pd-tab-panel').forEach(p => p.classList.remove('active'));
    const btn = document.getElementById('tab-btn-' + name);
    const panel = document.getElementById('tab-' + name);
    if (btn) btn.classList.add('active');
    if (panel) panel.classList.add('active');
}
function showTab2(name) {
    document.querySelectorAll('#tab-btn-notice, #tab-btn-delivery').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.pd-tab-panel2').forEach(p => p.classList.remove('active'));
    const btn = document.getElementById('tab-btn-' + name);
    const panel = document.getElementById('tab2-' + name);
    if (btn) btn.classList.add('active');
    if (panel) panel.classList.add('active');
}
// 시공사례: 썸네일·이전/다음 화살표로 사진 바꾸기, 큰 사진·확대 아이콘을 누르면 크게 보기 창(마스터님 2026-12-15)
let galleryIdx = 0;
function galleryGo(i) {
    if (typeof GALLERY_IMGS === 'undefined' || !GALLERY_IMGS.length) return;
    const n = GALLERY_IMGS.length;
    galleryIdx = ((i % n) + n) % n;
    const g = GALLERY_IMGS[galleryIdx];
    const main = document.getElementById('gallery-main-img');
    main.src = g.src; main.alt = g.alt;
    document.querySelectorAll('.gallery-thumb').forEach(t => t.classList.toggle('active', Number(t.dataset.idx) === galleryIdx));
    const viewer = document.getElementById('gallery-viewer');
    if (viewer && viewer.classList.contains('open')) galleryViewerShow();
}
function galleryStep(d) { galleryGo(galleryIdx + d); }
function galleryViewerShow() {
    const g = GALLERY_IMGS[galleryIdx];
    const img = document.getElementById('gallery-viewer-img');
    img.src = g.src; img.alt = g.alt;
    const c = document.getElementById('gallery-viewer-count');
    if (c) c.textContent = (galleryIdx + 1) + ' / ' + GALLERY_IMGS.length;
}
function galleryOpen() {
    const viewer = document.getElementById('gallery-viewer');
    if (!viewer) return;
    galleryViewerShow();
    viewer.classList.add('open');
    document.body.style.overflow = 'hidden';
    viewer.querySelector('.gv-close').focus();
}
function galleryClose() {
    const viewer = document.getElementById('gallery-viewer');
    if (!viewer || !viewer.classList.contains('open')) return;
    viewer.classList.remove('open');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', e => {
    const viewer = document.getElementById('gallery-viewer');
    if (!viewer || !viewer.classList.contains('open')) return;
    if (e.key === 'Escape') galleryClose();
    else if (e.key === 'ArrowLeft') galleryStep(-1);
    else if (e.key === 'ArrowRight') galleryStep(1);
});
// 견적 수량(pdQty) ↔ 운반비 계산기 수량(frQty) 양방향 동기화. 범위 1~99999(장바구니 API 범위)
// - 루프 방지: 값은 .value 대입으로만 바꾸고(프로그램 대입은 input/change 이벤트를 발생시키지 않음) dispatchEvent 하지 않음
// - 커서 튐 방지: 입력 중(input)에는 상대 칸만 갱신하고, 입력 중인 칸은 확정(change·blur) 때 보정. 99999 초과만 즉시 99999로
// - 보정: 빈 값·0·음수·숫자 아님 → 1 (기존 견적 수량 정책)
const PD_QTY_MIN = 1, PD_QTY_MAX = 99999;
function pdQtyClamp(raw) {
    const n = parseInt(raw, 10);
    return isNaN(n) ? PD_QTY_MIN : Math.min(PD_QTY_MAX, Math.max(PD_QTY_MIN, n));
}
function pdQtyValue() {
    const el = document.getElementById('pdQty');
    return el ? pdQtyClamp(el.value) : PD_QTY_MIN;
}
(function () {
    const input = document.getElementById('pdQty');
    const minus = document.getElementById('pdQtyMinus');
    const plus  = document.getElementById('pdQtyPlus');
    const fr    = document.getElementById('frQty');   // 계산기는 단위중량이 있는 상품에만 있음
    if (!input || !minus || !plus) return;
    function recalc() {
        // 수량이 바뀌면 계산기 총중량만 갱신(운임은 '계산' 버튼을 눌렀을 때만 조회)
        if (fr && typeof window.updateFreightWeight === 'function') window.updateFreightWeight();
    }
    function buttons(v) {
        minus.disabled = v <= PD_QTY_MIN;
        plus.disabled  = v >= PD_QTY_MAX;
    }
    // 확정 값 v 를 두 칸에 같이 표시. 계산기가 쓰던 수량(직전 칸 값을 보정한 값)이 바뀐 경우에만 계산기 갱신
    // (값이 같은데 다시 계산하면 결과 영역 높이가 잠깐 바뀌어 바로 누른 '견적에 넣기' 클릭이 빗나갈 수 있음)
    function setAll(v) {
        const prevFr = fr ? pdQtyClamp(fr.value) : v;
        input.value = String(v);
        if (fr) fr.value = String(v);
        buttons(v);
        if (prevFr !== v) recalc();
    }
    // 입력 중인 칸(src) → 상대 칸(other) 즉시 반영. 아직 유효하지 않은 값(빈 값·0 등)은 확정 때 보정하므로 상대 칸 유지
    function live(src, other) {
        const n = parseInt(src.value, 10);
        if (isNaN(n) || n < PD_QTY_MIN) return false;
        const v = Math.min(PD_QTY_MAX, n);
        if (n > PD_QTY_MAX) src.value = String(PD_QTY_MAX);
        if (other) other.value = String(v);
        buttons(v);
        return true;
    }
    minus.addEventListener('click', function () { setAll(pdQtyClamp(pdQtyValue() - 1)); });
    plus.addEventListener('click', function () { setAll(pdQtyClamp(pdQtyValue() + 1)); });
    input.addEventListener('input', function () { if (live(input, fr)) recalc(); });
    input.addEventListener('change', function () { setAll(pdQtyClamp(input.value)); });
    if (fr) {
        // 계산기 칸의 총중량 갱신은 oninput="updateFreightWeight()"가 먼저 처리. 99999 초과로 값이 바뀐 경우만 다시 갱신
        fr.addEventListener('input', function () {
            const before = fr.value;
            if (live(fr, input) && fr.value !== before) recalc();
        });
        fr.addEventListener('change', function () { setAll(pdQtyClamp(fr.value)); });
    }
    // 진입 시 두 칸을 같은 값(기본 1)으로 — 뒤로가기 등으로 브라우저가 이전 입력값을 복원한 경우도 견적 수량 기준으로 맞춤
    setAll(pdQtyValue());
})();
function addCart(pid) {
    fetch('/api/cart.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action:'add', product_id: pid, quantity: pdQtyValue()})
    // 오류는 200 + ok:false + error 로 온다. JSON 이 아니거나 요청 실패면 일반 문구
    }).then(r => r.json().catch(() => null)).then(d => {
        // 담았다는 알림은 띄우지 않음(사용자 요청 2026-11-30) — 실패했을 때만 안내
        if (!(d && d.ok)) showToast((d && d.error) || '오류가 발생했습니다.', false);
    }).catch(() => showToast('오류가 발생했습니다.', false));
}
// 관심상품 추가 — 기존 API 다중 형식({product_ids:[id]})으로 저장: 이미 등록된 상품은 기존 내역(수량) 유지·중복 저장 없음
(function () {
    const btn = document.getElementById('pd-fav-btn');
    if (!btn) return;
    let busy = false;   // 요청 중 추가 클릭 무시(중복 요청 방지)
    // 버튼 상태 = 서버 저장 상태. 최초 상태는 PHP가 favorite_products 조회 결과로 렌더링, 이후 API 성공 시에만 변경
    function setFav(on) {
        btn.classList.toggle('is-added', on);
        btn.textContent = on ? '관심상품에 추가됨' : '관심상품에 추가';
    }
    // 확인창 없이 바로 로그인 모달(견적에 넣기·견적 요청 버튼과 같은 openAuthModal). msg가 있으면(세션 만료) 토스트로 안내.
    function askLogin(msg) {
        if (msg) showToast(msg, false);
        // 상품 목록 관심상품과 같은 로그인 모달(로그인 성공 시 새로고침 → 등록 여부 다시 표시). 없으면 로그인 페이지로.
        if (typeof window.openAuthModal === 'function') { window.openAuthModal('login'); return; }
        location.href = '/login.php?redirect=' + encodeURIComponent(location.pathname + location.search);
    }
    btn.addEventListener('click', async function () {
        if (btn.getAttribute('data-logged-in') !== '1') { askLogin(); return; }
        if (busy) return;
        busy = true;
        btn.disabled = true;
        const pid = parseInt(btn.dataset.pid, 10);
        try {
            // 등록된 상태 → 해제: 마이페이지 자주찾는 품목 삭제와 같은 API(DELETE {product_id}, 본인 행만 삭제)
            if (btn.classList.contains('is-added')) {
                const r = await fetch('/api/estimate/favorites.php', {
                    method: 'DELETE',
                    headers: {'Content-Type': 'application/json'},
                    credentials: 'same-origin',
                    body: JSON.stringify({product_id: pid})
                });
                if (r.status === 401) { askLogin('로그인이 만료되었습니다. 관심상품은 해제되지 않았습니다.'); return; }
                let d = null;
                try { d = await r.json(); } catch (e) { d = null; }
                if (!r.ok || !d || !d.ok) {
                    showToast((d && d.error) || '관심상품 해제에 실패했습니다. 잠시 후 다시 시도해 주세요.', false);
                    return;
                }
                setFav(false);
                showToast('관심상품에서 해제했습니다.');
                return;
            }
            const r = await fetch('/api/estimate/favorites.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                credentials: 'same-origin',
                body: JSON.stringify({product_ids: [pid]})
            });
            if (r.status === 401) { askLogin('로그인이 만료되었습니다. 관심상품은 저장되지 않았습니다.'); return; }
            let d = null;
            try { d = await r.json(); } catch (e) { d = null; }
            if (!r.ok || !d || !d.ok) {
                showToast((d && d.error) || '관심상품 저장에 실패했습니다. 잠시 후 다시 시도해 주세요.', false);
                return;
            }
            if ((d.added || []).length || (d.already || []).length) {
                // already: 다른 창에서 먼저 등록된 경우 — 서버 상태(등록됨)에 맞춤
                setFav(true);
                showToast('관심상품에 추가했습니다.');
            } else {
                const f = (d.failed || [])[0];
                showToast(f && f.reason === 'limit'
                    ? '관심상품은 최대 ' + (d.max || 50) + '개까지 등록할 수 있습니다.'
                    : '판매 중인 상품이 아니어서 추가할 수 없습니다.', false);
            }
        } catch (e) {
            showToast('네트워크 오류로 관심상품을 변경하지 못했습니다. 다시 시도해 주세요.', false);
        } finally {
            busy = false;
            btn.disabled = false;
        }
    });
})();
function showToast(msg, ok = true) {
    const t = document.createElement('div');
    t.textContent = msg;
    t.style.cssText = `position:fixed;top:50%;left:50%;z-index:9999;
        padding:16px 32px;background:${ok?'#111':'#e53935'};color:#fff;
        font-size:15px;font-weight:600;font-family:var(--font);
        box-shadow:0 6px 24px rgba(0,0,0,.22);
        transform:translate(-50%,-50%) scale(.85);opacity:0;
        transition:transform .2s ease,opacity .2s ease`;
    document.body.appendChild(t);
    requestAnimationFrame(() => {
        t.style.transform = 'translate(-50%,-50%) scale(1)';
        t.style.opacity = '1';
    });
    setTimeout(() => {
        t.style.opacity = '0';
        t.style.transform = 'translate(-50%,-50%) scale(.85)';
        t.addEventListener('transitionend', () => t.remove());
    }, 2200);
}
</script>
<?php render_footer(); ?>
