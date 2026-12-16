<?php
declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/estimate.php';

require_once __DIR__ . '/../app/cart.php';
require_once __DIR__ . '/../app/quote_draft.php';   // AI 상담에서 들은 배송 지역(시·도) 미리 선택 — 2026-11-23 A8
require __DIR__ . '/../app/layout.php';
require_once __DIR__ . '/../app/payment.php';

// 비회원은 견적 요청 불가(2026-12-02 사용자 결정) — 주소로 바로 들어와도 로그인 화면으로(예전 즉시견적 화면과 같은 방식)
if (!current_user()) {
    redirect('/login.php?redirect=' . urlencode('/estimate.php'));
}

// 결제사 심사용 계정은 '담당자에게 신청하기' 대신 이 화면에서 바로 결제(접수 → 결제창, 2026-12-03 마스터님 요청)
$directPay = payment_review_user(current_user()) && payment_visible(current_user());

$cart      = cart_session_read();
$cartItems = cart_fetch_items($cart);
// 담겨 있지만 지금은 팔지 않는 상품(비활성·없어짐) — 회색 줄 + X 로 빼게 함(금액·접수에는 원래대로 안 들어감, 2026-11-17)
$goneItems = cart_fetch_gone_items($cart);
$isQuick   = false;
if (empty($cartItems)) {
    $qi = $_SESSION['quick_items'] ?? [];
    if (!empty($qi)) {
        $cartItems = quick_items_fetch($qi);
        $isQuick   = true;
    }
}
// 화면 단가: 상품 상세와 같은 회원 할인가만(비회원=판매가, 개인=개인회원가, 기업=기업회원가 — app/cart.php).
// 표시 전용 — 접수 시 저장 단가·관리자 화면 가격은 원래대로(app/estimate.php)
$cartItems = items_with_display_prices($cartItems);
[$cartCount, $cartTotal] = cart_summary_from_items($cartItems);
// '문의'(단가 0) 품목 포함 여부 — 금액에서 제외되므로 최종 금액이 확정 금액처럼 보이지 않게 표시
$hasInquiry = false;
foreach ($cartItems as $ci) {
    if ((int) $ci['unit_price'] <= 0) { $hasInquiry = true; break; }
}
$totalText = $cartTotal > 0 ? number_format($cartTotal).'원'.($hasInquiry ? ' + 문의' : '') : '담당자 문의';
$sum0      = estimate_amount_summary($cartTotal, null); // 초기 상태: 배송 지역 미선택 → 운임 미포함
// 수량 상한 = 저장 API 상한(장바구니 api/cart.php·즉시견적 quick-items.php 모두 99999)
$qtyMax    = 99999;
$shipRegion = ai_quote_card_enabled() ? quote_region_get() : null;   // 상담에서 말한 배송 지역(시·도 또는 빠른 상담 견적 목록에서 고른 시·군·구, 없으면 null)
$shipVia    = $shipRegion !== null ? quote_via_get() : null;          // 빠른 상담 견적 목록에서 고른 경유지(12-10)
$user  = current_user();
// 회원 기본 연락처·배송지(마이페이지 정보수정)로 연락처·현장 주소를 미리 채움 — 고쳐서 신청할 수 있음
$prefillPhone = '';
$prefillAddr  = '';
if ($user && in_array($user['role'], ['customer', 'corporate'], true) && ($pdoP = db())) {
    try {
        $stP = $pdoP->prepare('SELECT phone, address, address_detail FROM users WHERE id = :id');
        $stP->execute(['id' => (int) $user['id']]);
        if ($rowP = $stP->fetch()) {
            $prefillPhone = trim((string) ($rowP['phone'] ?? ''));
            $prefillAddr  = trim(trim((string) ($rowP['address'] ?? '')) . ' ' . trim((string) ($rowP['address_detail'] ?? '')));
        }
    } catch (\Throwable $e) { /* 미리 채우기는 선택 — 실패해도 빈 칸으로 */ }
}
$nowMin = date('Y-m-d\TH:i');

render_header('견적 요청');
?>
<style>
.est-wrap{max-width:960px;margin:0 auto;padding:32px 24px 80px}
.est-title{font-size:22px;font-weight:700;margin-bottom:4px}
.est-sub{font-size:13px;color:var(--color-text-secondary);margin-bottom:28px}

/* 품목 테이블 */
.est-items{width:100%;border-collapse:collapse;font-size:14px;margin-bottom:0}
.est-items th{background:var(--color-bg-secondary);padding:8px 16px;text-align:left;font-weight:600;border-bottom:2px solid var(--color-border)}
.est-items td{padding:8px 16px;border-bottom:1px solid var(--color-border);vertical-align:middle}
.est-items .num{text-align:right;white-space:nowrap}   /* '14,300,000원'의 '원'이 다음 줄로 넘어가지 않게(사용자 피드백 11-25) */
.est-items .qty-cell{display:flex;align-items:center;gap:6px;justify-content:center}
.est-items input.qty-input{width:72px;height:32px;padding:0 4px;background:#fff;border:1px solid var(--color-border);text-align:center;font-size:13px;font-family:var(--font)}   /* 세 자리 수량(500)이 잘리지 않게 — 전역 입력창 여백·회색 배경 덮기(11-25) */
.est-items input.qty-input{-moz-appearance:textfield;appearance:textfield}
.est-items input.qty-input::-webkit-inner-spin-button,.est-items input.qty-input::-webkit-outer-spin-button{-webkit-appearance:none;margin:0}   /* 숫자 위아래 버튼 자리를 없애 수량이 칸 가운데에 오게(마스터님 12-10) */
.est-items .remove-btn{background:none;border:none;cursor:pointer;color:var(--color-text-secondary);padding:2px 4px;font-size:16px;line-height:1}
.est-items .remove-btn:hover{color:#e53935}
.est-total-row{display:flex;justify-content:flex-end;align-items:center;gap:16px;padding:14px 14px;border-top:2px solid var(--color-border);background:var(--color-bg-secondary);font-size:15px;font-weight:700}
.est-total-row span:last-child{font-size:20px;color:var(--color-primary)}
.est-vat-row{display:flex;justify-content:flex-end;align-items:center;gap:16px;padding:8px 14px;background:var(--color-bg-secondary);font-size:13px;color:var(--color-text-secondary);border-top:1px solid var(--color-border)}
.est-final-row{display:flex;justify-content:flex-end;align-items:center;gap:16px;padding:14px 14px;background:var(--color-bg-secondary);font-size:15px;font-weight:700;border-top:2px solid var(--color-border);margin-bottom:32px}
.est-final-row span:last-child{font-size:20px;color:var(--color-primary)}
/* 배송 지역·예상 운임 */
.est-freight-row{display:flex;flex-direction:column;align-items:flex-end;gap:8px;padding:16px 16px 12px;background:var(--color-bg-secondary);border-top:1px solid var(--color-border)}
.est-freight-grid{width:420px;display:grid;grid-template-columns:1fr 130px 150px 40px;align-items:center;column-gap:8px;row-gap:8px;font-size:14px;font-weight:700}
/* 배송 지역 = 시·도 + 시·군·구 + 돋보기 검색 + 경유지(시안 FreightEstAfter 12-07, public/assets/freight-region.js) */
.est-freight-grid .est-fr-val{grid-column:2 / 5}
.est-fic{width:40px;height:40px;display:flex;align-items:center;justify-content:center;border:1px solid var(--color-border);background:#fff;color:#555;cursor:pointer;font-size:12px;font-weight:400;font-family:var(--font);padding:0}
.est-fqw{grid-column:2 / 4;position:relative;display:flex}
.est-fq{flex:1 1 0;min-width:0;height:40px;padding:0 12px;border:1px solid var(--color-border);font-size:14px;font-weight:400;font-family:var(--font);color:var(--color-text-primary);background:#fff}
.est-fq:focus{outline:none;border-color:var(--color-primary)}
.est-fsg{position:absolute;left:0;right:0;top:100%;z-index:100;list-style:none;margin:2px 0 0;padding:0;max-height:282px;overflow-y:auto;border:1px solid var(--color-border);background:#fff;box-shadow:0 4px 10px rgba(0,0,0,0.08);font-weight:400;text-align:left}
.est-fsg[hidden]{display:none}
.est-fsg li{border-bottom:1px solid #EEEEEE}
.est-fsg li:last-child{border-bottom:none}
.est-fsg button{display:block;width:100%;height:34px;text-align:left;padding:0 12px;border:none;border-radius:0;background:none;font-size:13px;font-family:var(--font);color:var(--color-text-primary);cursor:pointer}
.est-fsg button:hover{background:#F5F5F5}
.est-fvia{grid-column:2 / 5;display:flex;align-items:center;gap:8px;font-size:13px;font-weight:400;color:var(--color-text-primary);cursor:pointer}
.est-fvia input{width:16px;height:16px;margin:0;accent-color:var(--color-primary)}
.est-slot{display:contents}
.est-freight-grid [hidden],.est-freight-grid .est-slot[hidden]{display:none}
.est-freight-grid label{font-weight:700;color:var(--color-text-primary)}
/* 출발지 = 상품 업체의 지역(고를 수 없음), 업체가 여러 곳이면 쉼표로 한 줄에 나열·이름표와 위쪽 정렬(마스터님 12-10) */
.est-from-l{align-self:start;font-weight:400;line-height:1.4;color:var(--color-text-secondary)}
.est-from-v{grid-column:2 / 5;align-self:start;font-weight:400;line-height:1.4;word-break:keep-all;color:var(--color-text-primary)}
.est-freight-grid select{height:40px;padding:0 12px;border:1px solid var(--color-border);border-radius:4px;background:#fff;font-size:13px;font-family:var(--font);color:var(--color-text-primary);cursor:pointer}
.est-freight-grid select:focus{outline:none;border-color:var(--color-primary)}
.est-freight-val{text-align:right;font-size:15px}
.est-freight-val.is-pending{font-size:13px;font-weight:600;color:var(--color-text-secondary)}
.est-freight-note{width:420px;margin:0;font-size:12px;color:var(--color-text-secondary);text-align:right;line-height:1.5;white-space:pre-line}
.est-freight-note[hidden],.est-fd[hidden]{display:none}
/* 품목 줄 단위중량(시안 12-08) */
.est-wk{display:block;font-size:12px;font-weight:400;color:var(--color-text-secondary);margin-top:4px;line-height:1.4}
/* 운임 계산 내용 = 이름표 + 값 줄, 업체가 여러 곳이면 업체마다 + 업체별 운임 합계(시안 12-09) */
.est-fd{width:420px;margin:2px 0 0;padding:12px 0 0;border-top:1px solid var(--color-border);display:grid;grid-template-columns:72px 1fr;column-gap:12px;row-gap:4px;font-size:13px;line-height:1.5}
.est-fd dt{color:var(--color-text-secondary)}
.est-fd dd{margin:0;text-align:right;color:var(--color-text-primary);overflow-wrap:anywhere}
.est-fd dd b{font-weight:600}
.est-fleg{display:flex;justify-content:flex-end;gap:12px}
.est-fph{grid-column:1 / 3;margin-top:8px;font-weight:600;color:var(--color-text-primary)}
.est-fph:first-child{margin-top:0}
.est-fsum{grid-column:1 / 3;display:flex;justify-content:space-between;margin-top:8px;padding-top:8px;border-top:1px solid #E5E5E5;font-weight:600;color:var(--color-text-primary)}
/* 금액 모음: 상품 합계 > 예상 운임비 > 부가세 > 최종 예상 결제금액(시안 12-08) */
.est-sum{display:flex;flex-direction:column;align-items:flex-end;padding:12px 16px 16px;background:var(--color-bg-secondary);border-top:2px solid var(--color-border);border-bottom:1px solid var(--color-border)}
.est-sr{width:420px;display:flex;justify-content:space-between;align-items:baseline;gap:16px;padding:4px 0;font-size:14px;color:var(--color-text-primary)}
.est-sr small{font-size:12px;font-weight:400;color:var(--color-text-secondary)}
.est-sv,.est-fv{font-size:16px;font-weight:700;color:var(--color-text-primary);white-space:nowrap}
.est-fv.is-pending{font-size:14px;font-weight:600;color:var(--color-text-secondary)}
.est-sr-vat{font-size:13px;color:var(--color-text-secondary)}
.est-sr-fin{margin-top:8px;padding-top:12px;border-top:1px solid var(--color-border);font-size:15px;font-weight:700}
.est-sr-fin .a{font-size:20px;color:var(--color-primary);white-space:nowrap}
.est-sr-fin small{margin-left:4px;font-size:13px;font-weight:600}
.est-note{list-style:none;margin:0 0 32px;padding:8px 0 0;text-align:left;font-size:12px;color:var(--color-text-secondary);line-height:1.6}
.est-vat-row small{font-size:12px;font-weight:400}
.est-final-row .est-amt-suffix{font-size:13px;font-weight:600;color:var(--color-text-secondary)}
.est-final-note{text-align:right;font-size:12px;color:var(--color-text-secondary);padding:6px 14px 0;line-height:1.6}
@media (max-width:600px){
  .est-freight-row{align-items:stretch}
  .est-freight-grid{width:100%;grid-template-columns:auto minmax(0,1fr) minmax(0,1fr) 44px}
  .est-fic,.est-fq{height:44px}
  .est-fic{width:44px}
  .est-fd,.est-freight-note{width:100%}
  .est-sum{align-items:stretch}
  .est-sr{width:100%}
  .est-sr-fin{flex-wrap:wrap;gap:4px 16px}
  .est-note{padding-bottom:0;margin-bottom:24px}
  .est-freight-grid select{height:44px;font-size:14px}
  .est-freight-note,.est-final-note{text-align:left}
  .est-final-note{padding-bottom:24px}   /* 안내문 바로 아래 '신청 정보' 제목이 붙어 보이던 간격 */
  .est-final-row{flex-wrap:wrap;gap:4px 16px}
  .est-total-row span:last-child,.est-vat-row span:last-child,.est-final-row span:last-child,.est-freight-val{white-space:nowrap}
  .est-vat-row small{display:block}
}
.est-gone{border:1px solid #e0e3e8;background:#f6f7f9;margin-bottom:16px}
.est-gone-head{font-size:13px;color:#555;padding:10px 14px;border-bottom:1px solid #e0e3e8}
.est-gone-items{width:100%;border-collapse:collapse;font-size:14px}
.est-gone-items td{color:#9aa0a6;padding:10px 14px;border-top:1px solid #e0e3e8;vertical-align:middle}
.est-gone-items tr:first-child td{border-top:none}
.est-gone-items .num{text-align:right;white-space:nowrap}
.est-gone-items .remove-btn{background:none;border:none;cursor:pointer;color:var(--color-text-secondary);min-width:44px;min-height:44px;font-size:18px;line-height:1}
.est-gone-items .remove-btn:hover{color:#e53935}
.est-gone-items td:nth-child(2):empty{display:none}
.est-gone-name{text-decoration:line-through;margin-right:8px}
.est-gone-tag{display:inline-block;font-size:11.5px;color:#6b7280;background:#e5e7eb;padding:2px 8px;border-radius:4px;text-decoration:none}
.est-empty{padding:40px 0;text-align:center;color:var(--color-text-secondary);font-size:14px;border:1px solid var(--color-border);margin-bottom:32px}

/* 폼 */
.est-form-title{font-size:16px;font-weight:700;margin-bottom:16px;padding-bottom:8px;border-bottom:2px solid var(--color-border)}
.form-card{display:flex;flex-direction:column;gap:14px}
.form-card label{display:flex;flex-direction:column;gap:5px;font-size:13px;font-weight:600;color:var(--color-text-secondary)}
.form-card input,.form-card textarea{padding:10px 12px;border:1px solid var(--color-border);font-family:var(--font);font-size:13px;color:var(--color-text-primary);outline:none;background:#fff}
.form-card input:focus,.form-card textarea:focus{border-color:var(--color-primary)}
.form-2col{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.form-2col>label{min-width:0}
.form-card input:not([type=checkbox]):not([type=radio]),.form-card textarea{width:100%;box-sizing:border-box}
@media (max-width:600px){
  .form-2col{grid-template-columns:minmax(0,1fr)}
  .delivery-row>div{flex-wrap:wrap;flex-shrink:1;width:100%}
  .delivery-row input[type=date],.delivery-row input[type=time]{flex:1 1 140px;width:auto;min-width:0;height:44px}
  .est-items td:nth-child(4),.est-items td:nth-child(5){white-space:nowrap}
  /* 품목 표 → 품목마다 카드 — 360px 에서 가로 스크롤 없이, 머리글(thead)이 없으므로 칸마다 이름표
     [제품명 ................ ×]
     [규격 250*1000*32         ]
     [수량 [ 3 ]   단가 10,400원]
     [             소계 31,200원] */
  .est-items,.est-items tbody{display:block}
  .est-items thead{display:none}
  .est-items tr{display:grid;grid-template-columns:auto minmax(0,1fr) 44px;grid-template-areas:"name name rm" "spec spec spec" "qty price price" "qty sub sub";align-items:center;gap:2px 12px;padding:12px 0 14px;border-bottom:1px solid var(--color-border)}
  .est-items td{display:block;border:0;padding:0;min-width:0}
  .est-items td:nth-child(1){grid-area:name;font-size:15px;font-weight:600;line-height:1.4;overflow-wrap:anywhere}
  .est-items td:nth-child(2){grid-area:spec;overflow-wrap:anywhere}
  .est-items td:nth-child(2):empty{display:none}
  .est-items td:nth-child(2)::before{content:'규격 ';color:var(--color-text-secondary)}
  .est-items td:nth-child(3){grid-area:qty;margin-top:8px}
  .est-items td:nth-child(4){grid-area:price;align-self:end;margin-top:8px;font-size:13px;color:var(--color-text-secondary)}
  .est-items td:nth-child(5){grid-area:sub;align-self:start;font-size:16px;font-weight:700}
  .est-items td:nth-child(6){grid-area:rm;justify-self:end;margin-right:-10px}   /* × 글자를 오른쪽 금액 끝선에 맞춤(버튼 터치 영역 44px 유지) */
  .est-items td:nth-child(4)::before{content:'단가 ';font-size:12px}
  .est-items td:nth-child(5)::before{content:'소계 ';font-size:12px;color:var(--color-text-secondary);font-weight:400}
  .est-items .qty-cell{justify-content:flex-start;gap:8px}
  .est-items .qty-cell::before{content:'수량';font-size:13px;color:var(--color-text-secondary)}
  .est-items input.qty-input{width:72px;height:44px;background:#fff;font-size:16px}   /* 전역 입력창 회색 배경 → 이 화면 신청 정보 입력창과 같은 흰 바탕 */
  .est-items .remove-btn{min-width:44px;min-height:44px;font-size:20px}
}
.delivery-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.delivery-row input[type=date],.delivery-row input[type=time]{color-scheme:light;border:1px solid var(--color-border);border-radius:4px;padding:8px 10px;font-size:13px;font-family:var(--font)}
.form-card .undecided-label{flex-direction:row;min-height:44px}   /* 'label' 공통 세로 배치가 체크박스 줄까지 세로로 만들던 문제 */
.undecided-label{display:flex;align-items:center;gap:6px;font-size:12px;color:var(--color-text-secondary);cursor:pointer;white-space:nowrap;font-weight:400}

/* 인쇄 버튼 */
.btn-print{display:inline-flex;align-items:center;gap:6px;height:36px;padding:0 16px;background:#fff;border:1px solid var(--color-border);font-size:13px;font-family:var(--font);cursor:pointer;color:var(--color-text-secondary)}
.btn-print:hover{background:#fff;border-color:var(--color-text-primary);color:var(--color-text-primary)}
/* 인쇄 전용 견적서 */
#print-view{display:none}
@media print{
  @page{margin:1.2cm}
  header,nav,footer,.no-print,.est-wrap,.qc-fab,.qc-panel{display:none!important}
  #print-view{display:block!important;font-family:var(--font);color:#000}
}
/* 견적서 인쇄본 = 시안 '견적서 A4(After)'(12-15 마스터님 확정): 인쇄·팩스 문서 가이드 — 굵은 선 2px #000, 표·상자 1px #000, 표 줄 1px #666666, 상자는 가로선만, 서명란 없음 */
#print-view{font-size:12px;line-height:1.4}
#print-view th,#print-view td{font-size:12px;line-height:1.4}   /* 전역 표 글자 크기 덮기 */
.pv-top{display:flex;justify-content:space-between;align-items:flex-end;padding-bottom:12px;border-bottom:2px solid #000}
.pv-title{font-size:32px;font-weight:700;letter-spacing:8px;line-height:1.3;white-space:nowrap}
.pv-meta{width:auto;border-collapse:collapse}
.pv-meta th{text-align:left;font-weight:700;padding:2px 12px 2px 0;white-space:nowrap;background:none;color:#000;border:none}
.pv-meta td{text-align:right;color:#333;padding:2px 0;white-space:nowrap;border:none}
.pv-parties{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:16px}
.pv-pbox{border-top:1px solid #000;border-bottom:1px solid #000}
.pv-pbox-h{font-weight:700;padding:8px;border-bottom:1px solid #000}
.pv-pbox table{width:100%;border-collapse:collapse}
.pv-pbox th{width:72px;text-align:left;font-weight:700;padding:4px 8px;white-space:nowrap;vertical-align:top;background:none;color:#000;border:none}
.pv-pbox td{padding:4px 8px 4px 0;color:#333;border:none;word-break:keep-all;overflow-wrap:anywhere}
.pv-pbox tr:first-child th,.pv-pbox tr:first-child td{padding-top:8px}
.pv-pbox tr:last-child th,.pv-pbox tr:last-child td{padding-bottom:8px}
.pv-sec{font-size:13px;font-weight:700;margin:16px 0 8px;line-height:1.3}
.pv-table{width:100%;border-collapse:collapse;table-layout:fixed;font-size:12px;line-height:1.4}
.pv-table th{background:none;color:#000;font-size:12px;font-weight:700;padding:8px;border-top:1px solid #000;border-bottom:1px solid #000;text-align:left;white-space:nowrap}
.pv-table td{background:none;color:#000;font-size:12px;padding:8px;border-bottom:1px solid #666666;vertical-align:top;text-align:left;overflow-wrap:anywhere}
.pv-table .r{text-align:right;white-space:nowrap}
.pv-table .c{text-align:center}
.pv-table tbody.pv-sum td{border-bottom:none;padding:4px 8px;color:#333}
.pv-table tbody.pv-sum tr:first-child td{padding-top:8px}
.pv-table tbody.pv-sum tr.v td{padding-bottom:8px}
#print-view .pv-table tbody.pv-sum tr.g td.k,#print-view .pv-table tbody.pv-sum tr.g td.r{border-top:2px solid #000;padding-top:8px;font-size:14px;font-weight:700;color:#000}
.pv-table tbody.pv-sum td.k small{display:block;font-size:12px;font-weight:400;color:#333;margin:2px 0 0}
.pv-notes{margin-top:8px;color:#333;line-height:1.5}
.pv-notes div{padding-left:16px;text-indent:-16px}
.pv-kv{width:100%;border-collapse:collapse;border-top:1px solid #000}
.pv-kv th{width:104px;text-align:left;font-weight:700;padding:8px;border-bottom:1px solid #666666;white-space:nowrap;vertical-align:top;background:none;color:#000}
.pv-kv td{padding:8px;border-bottom:1px solid #666666;color:#222}
.pv-foot{margin-top:24px;text-align:center;font-size:13px;line-height:1.4}
.pv-foot-d{margin-top:8px}
.pv-seal{margin-top:16px}

/* 신청 버튼 */
.btn-submit-wrap{margin-top:28px}
.me-pay{margin-top:28px;border:1px solid var(--color-border);background:#fff;padding:20px}
.me-pay h2{font-size:16px;font-weight:700;margin:0 0 14px}
.me-methods{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:16px}
.me-methods label{display:flex;align-items:center;justify-content:center;gap:6px;min-height:46px;box-sizing:border-box;border:1px solid var(--color-border);padding:0 14px;font-size:14px;cursor:pointer}
.me-methods label:has(input:checked){border-color:var(--color-primary);color:var(--color-primary);font-weight:600}
.me-paybtn{display:block;width:100%;height:52px;border:0;background:var(--color-primary);color:#fff;font-size:15px;font-weight:700;cursor:pointer}
.me-paybtn:disabled{cursor:default}   /* 누른 뒤에도 모양·글자 그대로(중복 클릭만 막음, 12-03) */
.me-test{font-size:13px;font-weight:400;color:var(--color-text-secondary);margin-left:6px}
@media (max-width:640px){.me-methods{grid-template-columns:1fr}}
.btn-submit{width:100%;height:56px;background:#111;color:#fff;border:none;font-size:16px;font-family:var(--font);font-weight:700;cursor:pointer;letter-spacing:-0.3px}
.btn-submit:hover{background:#333}
.btn-submit:disabled{opacity:.4;cursor:not-allowed}

/* 결과 — 접수 완료 화면(디자인 시안 '견적 요청 접수 완료(After)', 12-03 마스터님 확정): 가운데 완료 안내 + 접수 내용 표 + 버튼 두 개 */
.est-done{border-top:2px solid var(--color-text-primary);padding:48px 0 40px;text-align:center}
.est-done h2{margin:16px 0 8px;font-size:24px;font-weight:700}
.est-done p{margin:0;font-size:15px;color:#555;line-height:1.7}
.est-done-h{font-size:16px;font-weight:700;margin:0 0 12px}
.est-done-sum{width:100%;border-collapse:collapse;font-size:14px;border-top:1px solid var(--color-text-primary)}
.est-done-sum th{width:160px;background:#F5F5F5;padding:14px 18px;text-align:left;font-weight:600;border-bottom:1px solid var(--color-border);vertical-align:top}
.est-done-sum td{padding:14px 18px;border-bottom:1px solid var(--color-border);overflow-wrap:anywhere}
.est-done-sum td.it{padding:6px 18px}
.est-done-sum tr:hover td{background:transparent}   /* 전역 표 줄 강조(styles.css) 없음 — 시안 */
.est-done-items{width:100%;border-collapse:collapse;font-size:14px}
.est-done-items td{padding:8px 0;border-bottom:1px solid #EEEEEE}
.est-done-items tr:last-child td{border-bottom:none}
.est-done-items .nm{width:280px;padding-right:12px}
.est-done-items .spec{color:#555}
.est-done-items .qty{text-align:right;width:80px;white-space:nowrap}
.est-done-amt{font-weight:700;color:var(--color-primary);font-size:15px}
.est-done-vat{color:#555;font-size:13px;margin-left:6px}
.est-done-note{margin-left:12px;color:#999;font-size:12px}
.est-done-btns{display:flex;justify-content:center;gap:10px;margin-top:36px}
.est-done-btns a{display:inline-flex;align-items:center;justify-content:center;min-width:200px;height:52px;font-size:15px;font-weight:600;text-decoration:none;box-sizing:border-box}
.est-done-btns .b1{background:var(--color-primary);color:#fff;border:1px solid var(--color-primary)}
.est-done-btns .b1:hover{opacity:.9;color:#fff}
.est-done-btns .b2{background:#fff;color:var(--color-text-primary);border:1px solid #CCCCCC}
.est-done-btns .b2:hover{border-color:var(--color-text-primary)}
@media (max-width:600px){
  .est-done{padding:36px 0 32px}
  .est-done h2{font-size:20px}
  .est-done-sum th{width:96px;padding:12px}
  .est-done-sum td{padding:12px}
  .est-done-sum td.it{padding:4px 12px}
  .est-done-items tr{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:"nm qty" "spec qty";padding:8px 0;border-bottom:1px solid #EEEEEE}
  .est-done-items tr:last-child{border-bottom:none}
  .est-done-items td{border:0;padding:0;width:auto}
  .est-done-items .nm{grid-area:nm;width:auto;padding-right:0}
  .est-done-items .spec{grid-area:spec;font-size:13px}
  .est-done-items .qty{grid-area:qty;align-self:center;width:auto;padding-left:12px}
  .est-done-note{display:block;margin:6px 0 0}
  .est-done-btns a{flex:1;min-width:0}
}
.error-box{padding:12px 16px;border:1px solid #ef9a9a;background:#fff5f5;font-size:13px;color:#c62828;margin-top:12px}
</style>

<div class="est-wrap">
    <div id="est-head" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px">
        <div class="est-title">견적 요청</div>
        <button class="btn-print no-print" onclick="doPrint()">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
            인쇄하기
        </button>
    </div>
    <p class="est-sub" id="est-sub">담당자가 확인 후 연락드립니다.</p>

    <div id="result-box" style="display:none">
        <div class="est-done" role="status">
            <svg xmlns="http://www.w3.org/2000/svg" width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="color:var(--color-primary)"><circle cx="12" cy="12" r="10"/><polyline points="7.5 12.5 10.5 15.5 16.5 9"/></svg>
            <h2>견적 요청이 완료되었습니다.</h2>
            <p>담당자가 확인 후 영업일 기준 1~2일 내에 연락드립니다.</p>
        </div>
        <div class="est-done-h">접수 내용</div>
        <table class="est-done-sum">
            <tbody>
                <tr id="rd-no-row"><th scope="row">주문 번호</th><td id="rd-no"></td></tr>
                <tr><th scope="row">접수일시</th><td id="rd-at"></td></tr>
                <tr><th scope="row" id="rd-items-h">요청 품목</th><td class="it"><table class="est-done-items"><tbody id="rd-items"></tbody></table></td></tr>
                <tr><th scope="row">예상 금액</th><td id="rd-amt"></td></tr>
                <tr><th scope="row">희망 납품일</th><td id="rd-date"></td></tr>
                <tr><th scope="row">납품지</th><td id="rd-addr"></td></tr>
            </tbody>
        </table>
        <div class="est-done-btns">
            <a class="b1" href="/my-estimates.php">견적 내역 보기</a>
            <a class="b2" href="/">쇼핑 계속하기</a>
        </div>
    </div>

    <form id="est-form" onsubmit="submitEst(event)">
        <!-- ① 품목 목록 -->
        <?php if ($goneItems && !$isQuick): ?>
        <div class="est-gone" id="gone-box" role="status">
            <div class="est-gone-head">지금은 없는 상품이 담겨 있습니다. 견적에 들어가지 않으니 × 로 빼 주세요.</div>
            <table class="est-gone-items">
                <tbody id="gone-body">
                <?php foreach ($goneItems as $g): ?>
                <?php $gsp = parse_spec_field($g['spec']); ?>
                <tr data-pid="<?= (int)$g['product_id'] ?>">
                    <td><span class="est-gone-name"><?= e($g['name']) ?></span><span class="est-gone-tag">지금은 없는 상품입니다</span></td>
                    <td style="font-size:12px"><?= e($gsp['spec']) ?></td>
                    <td class="num" style="width:90px"><?= (int)$g['quantity'] ?>개</td>
                    <td style="width:36px"><button type="button" class="remove-btn" onclick="removeGone(this)" title="빼기" aria-label="<?= e($g['name']) ?> 빼기">×</button></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if ($cartItems): ?>
        <table class="est-items" id="items-table">
            <thead>
                <tr>
                    <th>제품명</th>
                    <th>규격</th>
                    <th style="text-align:center;width:100px">수량</th>
                    <th style="text-align:right;width:110px">단가</th>
                    <th style="text-align:right;width:140px">소계</th>
                    <th style="width:36px"></th>
                </tr>
            </thead>
            <tbody id="items-body">
            <?php $frInfos = freight_item_infos(db(), array_column($cartItems, 'product_id')); ?>
            <?php foreach ($cartItems as $item): ?>
            <?php $sp = parse_spec_field($item['spec'] ?? ''); ?>
            <tr data-pid="<?= (int)$item['product_id'] ?>" data-price="<?= (int)$item['unit_price'] ?>" data-spec="<?= e($sp['spec']) ?>" data-unit="<?= e(unit_display_label($sp['unit'])) ?>" data-spec-show="<?= e($sp['spec'] !== '' ? $sp['spec'] : (str_contains((string) ($item['spec'] ?? ''), ':') ? '' : trim((string) ($item['spec'] ?? '')))) ?>" data-synced="<?= (int)$item['quantity'] ?>">
                <td><?= e($item['name']) ?><span class="est-wk"><?= e(freight_item_info_text($frInfos[(int) $item['product_id']] ?? [])) ?></span></td>
                <td style="font-size:12px;color:#555"><?= e($sp['spec']) ?></td>
                <td>
                    <div class="qty-cell">
                        <input class="qty-input" type="number" value="<?= (int)$item['quantity'] ?>" min="1" max="<?= $qtyMax ?>"
                               aria-label="<?= e($item['name']) ?> 수량" onchange="updateSubtotal(this)">
                    </div>
                </td>
                <td class="num"><?= $item['unit_price'] > 0 ? number_format((int)$item['unit_price']).'원' : '문의' ?></td>
                <td class="num subtotal-cell"><?= $item['unit_price'] > 0 ? number_format((int)$item['subtotal']).'원' : '문의' ?></td>
                <td><button type="button" class="remove-btn" onclick="removeRow(this)" title="삭제">×</button></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <!-- 시안 FreightEstAfter(12-08·09): 출발지·배송 지역·경유지 → 업체별 계산 내용 → 금액 모음 → 안내 3줄 -->
        <div class="est-freight-row">
            <div class="est-freight-grid">
                <span class="est-from-l">출발지</span>
                <span id="ship-origin" class="est-from-v"><?= htmlspecialchars(implode(', ', array_unique(array_map(fn($ov) => $ov['label'] . ($ov['vendor'] !== '' ? '(' . $ov['vendor'] . ')' : ''), freight_origin_views_for_ids(db(), array_column($cartItems, 'product_id'))))), ENT_QUOTES) ?></span>
                <label>배송 지역</label>
                <span id="ship-region-box" class="est-slot"></span>
                <label class="est-fvia"><input type="checkbox" id="ship-via-on"<?= $shipVia !== null ? ' checked' : '' ?>>경유지 추가</label>
                <span id="ship-via-label"<?= $shipVia !== null ? '' : ' hidden' ?>>경유지</span>
                <span id="ship-via-box" class="est-slot"<?= $shipVia !== null ? '' : ' hidden' ?>></span>
            </div>
            <dl id="freight-detail" class="est-fd" hidden></dl>
            <p id="freight-note" class="est-freight-note" hidden></p>
        </div>
        <div class="est-sum">
            <div class="est-sr"><span>상품 합계 <small>(부가세 별도)</small></span><span id="total-display" class="est-sv"><?= $totalText ?></span></div>
            <div class="est-sr"><span>예상 운임비</span><span id="freight-display" class="est-fv is-pending" aria-live="polite">지역 선택 시 산출</span></div>
            <div class="est-sr est-sr-vat"><span>부가세 (10%) <small id="vat-basis">(상품 합계 기준, 운임 제외)</small></span><span id="vat-display"><?= $cartTotal > 0 ? number_format($sum0['vat']).'원' : '-' ?></span></div>
            <div class="est-sr est-sr-fin"><span>최종 예상 결제금액</span><span><span id="final-display" class="a"><?= $cartTotal > 0 ? number_format($sum0['final']).'원' : '담당자 문의' ?></span><small id="final-suffix"><?= $cartTotal > 0 ? ' + 운임 별도'.($hasInquiry ? ' + 문의 품목' : '') : '' ?></small></span></div>
        </div>
        <ul id="final-note" class="est-note">
            <li>※ 예상 운반비는 부가세 별도, 지게차 상하차·편도 기준입니다.</li>
            <li>※ 크레인·수작업 하차 또는 대형차 진입이 어려운 현장은 추가 운반비가 발생할 수 있습니다.</li>
            <li>※ 중량 미확인 품목은 운반비 산정에서 제외되며, 최종 운반비는 담당자 확인 후 안내·확정됩니다.</li>
            <li>※ 저상(로베드) 차량이 필요한 화물은 운반비를 별도 안내드립니다.</li>
        </ul>
        <?php else: ?>
        <div class="est-empty">
            견적에 담긴 품목이 없습니다.<br>
            <a href="/index.php" style="color:var(--color-primary);margin-top:8px;display:inline-block">제품 보러가기 →</a>
        </div>
        <?php endif; ?>

        <!-- ② 신청 정보 -->
        <div class="est-form-title">신청 정보</div>
        <div id="error-box" class="error-box" style="display:none"></div>

        <div class="form-card">
            <div class="form-2col">
                <label>담당자명 *
                    <input name="customer_name" required value="<?= e($user['name'] ?? '') ?>" placeholder="홍길동">
                </label>
                <label>연락처 *
                    <input name="phone" type="tel" autocomplete="tel" required placeholder="010-0000-0000" value="<?= e($prefillPhone) ?>">
                </label>
            </div>
            <div class="form-2col">
                <label>회사명
                    <input name="company_name" value="<?= e($user['company_name'] ?? '') ?>" placeholder="(선택)">
                </label>
                <label>이메일
                    <input type="email" name="email" value="<?= e($user['email'] ?? '') ?>" placeholder="(선택)">
                </label>
            </div>
            <label>현장 주소
                <input name="site_address" placeholder="납품지 주소" value="<?= e($prefillAddr) ?>">
            </label>
            <label>납품 희망 일시
                <div class="delivery-row">
                    <div style="display:flex;gap:6px;flex-shrink:0">
                        <input type="date" id="delivery-date" min="<?= date('Y-m-d') ?>">
                        <input type="time" id="delivery-time" value="09:00">
                    </div>
                    <label class="undecided-label">
                        <input type="checkbox" id="delivery-undecided" onchange="toggleDelivery(this)"> 일시 미정
                    </label>
                </div>
            </label>
            <label>요청사항
                <textarea name="memo" rows="4" placeholder="현장 특이사항, 수량·규격 등 추가 요청사항을 입력해 주세요."></textarea>
            </label>
        </div>

        <?php if ($directPay): ?>
        <section class="me-pay" aria-labelledby="me-pay-h">
            <h2 id="me-pay-h">결제<?php if (payment_config()['mode'] === 'test'): ?><span class="me-test">(테스트 결제)</span><?php endif; ?></h2>
            <div class="me-methods" role="radiogroup" aria-label="결제 수단">
                <?php $first = true; foreach (PAYMENT_METHODS as $k => $label): ?>
                <label><input type="radio" name="pay-method" value="<?= e($k) ?>"<?= $first ? ' checked' : '' ?>> <?= e($label) ?></label>
                <?php $first = false; endforeach; ?>
            </div>
            <button type="submit" class="me-paybtn" id="btn-submit">결제하기</button>
        </section>
        <?php else: ?>
        <div class="btn-submit-wrap">
            <button type="submit" class="btn-submit" id="btn-submit">담당자에게 신청하기</button>
        </div>
        <?php endif; ?>
    </form>
</div>

<link rel="stylesheet" href="/assets/freight-region.css?v=20261209b">
<script src="/assets/freight-region.js?v=20261209"></script>
<?php if ($directPay): ?><script src="https://cdn.portone.io/v2/browser-sdk.js"></script><?php endif; ?>
<script>
var DIRECT_PAY = <?= $directPay ? 'true' : 'false' ?>;
var SUBMIT_LABEL = DIRECT_PAY ? '결제하기' : '담당자에게 신청하기';
var IS_QUICK = <?= $isQuick ? 'true' : 'false' ?>;
// 수량 저장 API — 화면 수량을 세션에 반영해야 실제 신청 수량과 일치한다(quote.php 는 세션 품목 기준 저장)
var QTY_API = IS_QUICK ? '/api/estimate/quick-items.php' : '/api/cart.php';
var QTY_MAX = <?= $qtyMax ?>;

function toggleDelivery(cb) {
    document.getElementById('delivery-date').disabled = cb.checked;
    document.getElementById('delivery-time').disabled = cb.checked;
}

function esc(s) {
    return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function itemRows() { return Array.from(document.querySelectorAll('#items-body tr')); }
function rowQty(row) { return Math.max(1, parseInt(row.querySelector('.qty-input')?.value) || 1); }

// ── 수량·삭제 저장 (요청 순서 보장: 하나의 체인으로 직렬화) ─────────────────
var syncChain = Promise.resolve();
var syncError = '';

function postItem(body) {
    return fetch(QTY_API, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
    }).then(r => r.json().catch(() => ({})).then(d => {
        if (!r.ok || !d.ok) throw new Error(d.error || '변경한 내용을 저장하지 못했습니다.');
        return d;
    }));
}

function showSyncError(msg) {
    const errBox = document.getElementById('error-box');
    errBox.textContent = msg + ' 화면을 새로고침한 뒤 다시 시도해 주세요.';
    errBox.style.display = 'block';
}

function queueQty(row, qty) {
    syncChain = syncChain
        .then(() => postItem({ action: 'update', product_id: parseInt(row.dataset.pid), quantity: qty }))
        .then(() => { row.dataset.synced = String(qty); })
        .catch(e => { syncError = e.message; showSyncError(e.message); });
    return syncChain;
}

function queueRemove(pid) {
    syncChain = syncChain
        .then(() => postItem({ action: 'remove', product_id: pid }))
        .catch(e => { syncError = e.message; showSyncError(e.message); });
    return syncChain;
}

// 신청 직전: 진행 중인 저장을 기다리고, 저장 안 된 수량이 있으면 다시 저장 후 일치 여부 확인
async function ensureQtySynced() {
    syncError = '';
    await syncChain;
    for (const row of itemRows()) {
        const q = rowQty(row);
        if (String(q) !== row.dataset.synced) await queueQty(row, q);
    }
    const unsynced = itemRows().some(row => String(rowQty(row)) !== row.dataset.synced);
    if (unsynced || syncError) {
        return { ok: false, error: (syncError || '변경한 수량을 저장하지 못했습니다.') + ' 화면을 새로고침한 뒤 다시 시도해 주세요.' };
    }
    return { ok: true };
}

function updateSubtotal(input) {
    const row   = input.closest('tr');
    const price = parseInt(row.dataset.price) || 0;
    const qty   = Math.min(QTY_MAX, Math.max(1, parseInt(input.value) || 1));
    input.value = qty;
    const cell  = row.querySelector('.subtotal-cell');
    if (price > 0) cell.textContent = (price * qty).toLocaleString() + '원';
    recalcTotal();
    refreshFreight(300);
    if (String(qty) !== row.dataset.synced) queueQty(row, qty);
}

// ── 예상 운임 (/api/freight-cart.php — 품목 총중량으로 1회 배차) ─────────────
// FR.state: empty(품목 없음) | none(지역 미선택) | loading | ok | missing(중량 없는 품목) | negotiate(제주·장거리) | error
var FR = { state: 'none' };
// 출발지 = 계산 결과의 업체(출발지)를 쉼표로 이어 한 줄로(품목을 빼면 업체가 줄 수 있음)
function frShowOrigins(list) {   // 출발지 옆 업체명(마스터님 12-10)
    const box = document.getElementById('ship-origin');
    if (!box || !Array.isArray(list) || !list.length) return;
    box.textContent = [...new Set(list.map(o => o.vendor ? o.label + '(' + o.vendor + ')' : o.label))].join(', ');   // 쉼표로 한 줄(빠른 상담과 같음, 12-10)
}
var frSeq = 0, frCtrl = null, frTimer = null, frPromise = Promise.resolve();

// 배송 지역·경유지 선택(public/assets/freight-region.js) — 지역을 고르면 바로 계산(시안 After2)
const FR_DATA = <?= json_encode(freight_region_js_data(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const FR_CLS  = { sel: '', ic: 'est-fic', qw: 'est-fqw', q: 'est-fq', sg: 'est-fsg' };
const frDest = document.getElementById('ship-region-box')
    ? FreightRegion(document.getElementById('ship-region-box'), { data: FR_DATA, cls: FR_CLS, name: '배송 지역', autoOpen: true, value: <?= json_encode((string) ($shipRegion !== null ? (freight_region_key($shipRegion) ?? '') : ''), JSON_UNESCAPED_UNICODE) ?>, onChange: () => refreshFreight(0) })
    : null;
const frVia = document.getElementById('ship-via-box')
    ? FreightRegion(document.getElementById('ship-via-box'), { data: FR_DATA, cls: FR_CLS, name: '경유지', autoOpen: true, value: <?= json_encode((string) ($shipVia ?? ''), JSON_UNESCAPED_UNICODE) ?>, onChange: () => refreshFreight(0) })
    : null;
const frViaOn = document.getElementById('ship-via-on');
if (frViaOn) frViaOn.onchange = () => {
    document.getElementById('ship-via-box').hidden = document.getElementById('ship-via-label').hidden = !frViaOn.checked;
    refreshFreight(0);
};

function refreshFreight(delay) {
    const dest = frDest ? frDest.get() : '';
    const via  = frViaOn && frViaOn.checked && frVia ? frVia.get() : '';
    const rows = itemRows();
    const seq  = ++frSeq;
    if (frCtrl) frCtrl.abort();
    clearTimeout(frTimer);
    if (!rows.length) { FR = { state: 'empty' }; recalcTotal(); return frPromise = Promise.resolve(); }
    if (!dest)        { FR = { state: 'none' };  recalcTotal(); return frPromise = Promise.resolve(); }
    const destLabel = frDest.label(dest);
    FR = { state: 'loading', dest: destLabel, needVia: !!(frViaOn && frViaOn.checked && !via) };
    recalcTotal();
    const q = rows.map(row => parseInt(row.dataset.pid) + ':' + rowQty(row)).join(',');
    frPromise = new Promise(resolve => {
        frTimer = setTimeout(() => {
            frCtrl = new AbortController();
            fetch('/api/freight-cart.php?dest=' + encodeURIComponent(dest) + (via ? '&via=' + encodeURIComponent(via) : '') + '&items=' + encodeURIComponent(q), { signal: frCtrl.signal })
                .then(r => r.json())
                .then(d => {
                    if (seq !== frSeq) return;
                    const nv = FR.needVia, dest = destLabel;
                    if (!d.ok)                            FR = { state: 'error', dest, msg: d.error || '' };
                    else if (d.status === 'ok')           { FR = { state: 'ok', dest, amount: parseInt(d.freight) || 0, data: d, needVia: nv }; frShowOrigins(d.origins); }
                    else if (d.status === 'missing_weight') FR = { state: 'missing', dest, names: d.missing_names || [], count: d.missing || 0 };
                    else                                  FR = { state: 'negotiate', dest, msg: d.msg || '' };
                })
                .catch(e => { if (e.name !== 'AbortError' && seq === frSeq) FR = { state: 'error', dest, msg: '' }; })
                .finally(() => { if (seq === frSeq) { recalcTotal(); resolve(); } });
        }, delay || 0);
    });
    return frPromise;
}

function fmtWon(n, unit) { return n.toLocaleString() + unit; }

function fmtKg(kg) {
    return kg >= 1000 ? (Math.round(kg / 100) / 10).toLocaleString() + '톤' : Math.round(kg).toLocaleString() + 'kg';
}

// 금액 요약 — app/estimate.php estimate_amount_summary() 와 같은 공식(정수 연산)
// 과세 대상 = 상품 합계 + 예상 운임, 부가세 = round(과세 대상 × 10%), 최종 = 과세 대상 + 부가세
function estSummary(goods, freight) {
    const taxable = Math.max(0, goods) + Math.max(0, freight === null ? 0 : freight);
    const vat     = Math.floor((taxable + 5) / 10);
    return { taxable, vat, final: taxable + vat, freightIncluded: freight !== null };
}

// 화면·인쇄 공용 금액 문구 — 같은 상태(FR + 현재 수량)에서 같은 값을 만든다
function amountTexts(unit) {
    let goods = 0, hasInquiry = false;
    itemRows().forEach(row => {
        const price = parseInt(row.dataset.price) || 0;
        if (price > 0) goods += price * rowQty(row); else hasInquiry = true;
    });
    const fOk = FR.state === 'ok';
    const s   = estSummary(goods, fOk ? FR.amount : null);
    const t   = { region: FR.dest || '미선택', freightPending: !fOk, notes: [] };

    t.total = goods > 0 ? fmtWon(goods, unit) + (hasInquiry ? ' + 문의' : '') : '담당자 문의';
    t.freight = {
        empty:     '-',
        none:      '지역 선택 시 산출',
        loading:   '계산 중…',
        ok:        fOk ? fmtWon(FR.amount, unit) : '',
        missing:   '별도 문의',
        negotiate: '별도 문의',
        error:     '운임 별도 확인 필요'
    }[FR.state];
    // 계산 내용(업체별 경로·거리·총중량·차량·운임 내역)은 frDetail(), 여기 글은 계산 못 한 이유 한 줄
    t.freightNote = '';
    if (FR.state === 'ok' || FR.state === 'loading') {
        if (FR.needVia) t.freightNote = '경유지를 선택해 주세요.';
    } else if (FR.state === 'negotiate') {
        t.freightNote = FR.msg || '운반비를 따로 안내해 드립니다.';
    } else if (FR.state === 'error') {
        t.freightNote = (FR.msg || '운임을 계산하지 못했습니다.') + ' 담당자 확인 후 안내드립니다.';
    }

    t.vatBasis = fOk ? '(상품 합계 + 예상 운임비)' : '(상품 합계 기준, 운임 제외)';
    t.vat      = goods > 0 ? fmtWon(s.vat, unit) : '-';
    t.final    = goods > 0 ? fmtWon(s.final, unit) : '담당자 문의';
    t.finalSuffix = goods > 0 ? (fOk ? '' : ' + 운임 별도') + (hasInquiry ? ' + 문의 품목' : '') : '';

    t.notes.push('※ 예상 운임비는 화물 시세 기준 참고 금액(부가세 별도·지게차 상하차·편도)이며, 실제 운임은 담당자 확인 후 확정됩니다.');
    if (goods > 0 && !fOk) t.notes.push('※ 최종 예상 결제금액에 운임이 포함되지 않았습니다.');
    if (hasInquiry)        t.notes.push("※ '문의' 품목은 금액에 포함되지 않았으며, 담당자가 별도로 안내드립니다.");
    t.screenNotes = [
        '※ 예상 운반비는 부가세 별도, 지게차 상하차·편도 기준입니다.',
        '※ 크레인·수작업 하차 또는 대형차 진입이 어려운 현장은 추가 운반비가 발생할 수 있습니다.',
        '※ 중량 미확인 품목은 운반비 산정에서 제외되며, 최종 운반비는 담당자 확인 후 안내·확정됩니다.',
        '※ 저상(로베드) 차량이 필요한 화물은 운반비를 별도 안내드립니다.'
    ];
    if (hasInquiry) t.screenNotes.push("※ '문의' 품목은 금액에 포함되지 않았으며, 담당자가 별도로 안내드립니다.");
    return t;
}

function setNotes(el, notes) {
    el.textContent = '';
    notes.forEach(n => { const d = document.createElement('div'); d.textContent = n; el.appendChild(d); });
}

function recalcTotal() {
    if (!document.getElementById('total-display')) return;
    const t = amountTexts('원');
    document.getElementById('total-display').textContent = t.total;
    const fd = document.getElementById('freight-display');
    fd.textContent = t.freight;
    fd.classList.toggle('is-pending', t.freightPending);
    const fn = document.getElementById('freight-note');
    fn.textContent = t.freightNote;
    fn.hidden = !t.freightNote;
    frDetail();
    document.getElementById('vat-basis').textContent    = t.vatBasis;
    document.getElementById('vat-display').textContent  = t.vat;
    document.getElementById('final-display').textContent = t.final;
    document.getElementById('final-suffix').textContent  = t.finalSuffix;
    const ul = document.getElementById('final-note');
    ul.textContent = '';
    t.screenNotes.forEach(n => { const li = document.createElement('li'); li.textContent = n; ul.appendChild(li); });
}

// 운임 계산 내용(시안 FreightEstAfter 12-09): 업체(출발지)마다 경로·거리·총중량·차량·운임 내역, 여러 업체면 업체 이름 줄 + 업체별 운임 합계
function frDetail() {
    const dl = document.getElementById('freight-detail');
    if (!dl) return;
    dl.textContent = '';
    const og = FR.state === 'ok' ? (FR.data.origins || []) : [];
    dl.hidden = !og.length;
    if (!og.length) return;
    const d = FR.data, multi = og.length > 1;
    const add = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; dl.appendChild(e); return e; };
    const pair = (name, val, bold) => { add('dt', '', name); const dd = add('dd', ''); if (bold) { const b = document.createElement('b'); b.textContent = val; dd.appendChild(b); } else dd.textContent = val; return dd; };
    og.forEach(o => {
        if (multi) add('dt', 'est-fph', o.vendor || o.label);
        pair('경로', (o.from || o.label) + ' → ' + (d.via ? d.via + ' → ' : '') + d.dest);
        pair('거리', '약 ' + Math.round(o.km).toLocaleString() + 'km');
        pair('총중량', fmtKg(o.kg || 0));
        pair('차량', o.trucks, true);
        const rows = o.rows || [];
        if (rows.length) {
            const dd = pair('운임 내역', '');
            rows.forEach(r => {
                const line = document.createElement('div'); line.className = 'est-fleg';
                const n = document.createElement('span'); n.textContent = r.name;
                const v = document.createElement('span'); v.textContent = fmtWon(r.amount, '원');
                line.appendChild(n); line.appendChild(v); dd.appendChild(line);
            });
        }
    });
    if (multi) {
        const sum = add('div', 'est-fsum');
        const n = document.createElement('span'); n.textContent = '업체별 운임 합계';
        const v = document.createElement('span'); v.textContent = fmtWon(FR.amount, '원');
        sum.appendChild(n); sum.appendChild(v);
    }
}

// 지금은 없는 상품 빼기: 세션에서만 지움(금액·운임 계산에는 처음부터 없음)
function removeGone(btn) {
    const row = btn.closest('tr');
    const pid = parseInt(row.dataset.pid);
    row.remove();
    const body = document.getElementById('gone-body');
    if (body && !body.children.length) document.getElementById('gone-box').remove();
    if (pid) queueRemove(pid);
}

function removeRow(btn) {
    const row = btn.closest('tr');
    const pid = parseInt(row.dataset.pid);
    row.remove();
    recalcTotal();
    refreshFreight(0);
    if (pid) queueRemove(pid);
}

async function submitEst(e) {
    e.preventDefault();
    const errBox = document.getElementById('error-box');
    const btn    = document.getElementById('btn-submit');
    errBox.style.display = 'none';

    const failSubmit = (msg) => {
        errBox.textContent = msg;
        errBox.style.display = 'block';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
        btn.disabled = false;
        btn.textContent = SUBMIT_LABEL;
    };

    btn.disabled = true;
    if (!DIRECT_PAY) btn.textContent = '수량 확인 중...';

    // 화면 수량 = 저장 수량 보장 (서버도 items 와 세션 품목을 다시 대조한다)
    const synced = await ensureQtySynced();
    if (!synced.ok) { failSubmit(synced.error); return; }

    // 품목 수집
    const items = [];
    itemRows().forEach(row => {
        const pid = parseInt(row.dataset.pid);
        if (pid) items.push({ product_id: pid, quantity: rowQty(row) });
    });

    const fd = new FormData(document.getElementById('est-form'));
    const undecided = document.getElementById('delivery-undecided').checked;
    const body = {
        customer_name: fd.get('customer_name'),
        company_name:  fd.get('company_name') || '',
        phone:         fd.get('phone'),
        email:         fd.get('email') || '',
        site_address:  fd.get('site_address') || '',
        memo:          fd.get('memo') || '',
        requested_delivery_at: undecided ? null : (() => { const d = document.getElementById('delivery-date').value; const t = document.getElementById('delivery-time').value; return d ? `${d}T${t||'00:00'}:00` : null; })(),
        delivery_undecided: undecided,
        items,
        mode: <?= $isQuick ? "'quick'" : "'chat'" ?>,
        sid: ''
    };

    if (!DIRECT_PAY) btn.textContent = '접수 중...';

    try {
        const r = await fetch('/quote.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        });
        const d = await r.json();
        if (d.ok && DIRECT_PAY && d.estimate_id) {
            payNow(parseInt(d.estimate_id, 10), btn);
        } else if (d.ok) {
            showDone(d.estimate_id ? parseInt(d.estimate_id, 10) : 0, body);
            document.getElementById('est-form').style.display = 'none';
            document.getElementById('est-sub').style.display = 'none';
            document.getElementById('est-head').style.marginBottom = '16px';
            document.getElementById('result-box').style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } else {
            failSubmit(d.error || '오류가 발생했습니다.');
        }
    } catch {
        failSubmit('네트워크 오류가 발생했습니다.');
    }
}

// 접수 완료 화면 채우기 — 신청한 품목·금액·납품 정보(화면 값 그대로, 표시 전용)
function showDone(estimateId, body) {
    const pad = n => String(n).padStart(2, '0');
    const now = new Date();
    document.getElementById('rd-no-row').style.display = estimateId > 0 ? '' : 'none';
    document.getElementById('rd-no').textContent = '#' + estimateId;
    document.getElementById('rd-at').textContent = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}`;
    const rows = itemRows();
    document.getElementById('rd-items-h').textContent = `요청 품목 (${rows.length}건)`;
    document.getElementById('rd-items').innerHTML = rows.map(row => {
        const name = row.querySelector('td:first-child')?.textContent.trim() || '';
        return `<tr><td class="nm">${esc(name)}</td><td class="spec">${esc(row.dataset.specShow || '')}</td><td class="qty">${rowQty(row).toLocaleString('ko-KR')}${esc(row.dataset.unit || '개')}</td></tr>`;
    }).join('');
    const finalText = (document.getElementById('final-display')?.textContent || '').trim();
    const note = '<span class="est-done-note">운반비와 최종 금액은 담당자 확인 후 견적서로 안내드립니다.</span>';
    document.getElementById('rd-amt').innerHTML = /\d/.test(finalText)
        ? `<span class="est-done-amt">${esc(finalText)}</span><span class="est-done-vat">(VAT 포함)</span>${note}`
        : `${esc(finalText || '담당자 문의')}${note}`;
    const when = body.requested_delivery_at;   // 'YYYY-MM-DDTHH:MM:00' 또는 null
    document.getElementById('rd-date').textContent = when ? when.slice(0, 16).replace('T', ' ') : '미정';
    document.getElementById('rd-addr').textContent = body.site_address || '-';
}

// 심사용 계정 바로 결제 — 견적 접수 뒤 결제창(견적 상세와 같은 API). 창을 닫거나 실패하면 견적 상세로 가서 다시 결제
async function payNow(estimateId, btn) {
    const post = (url, body) => fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(r => r.json());
    const sel = document.querySelector('input[name="pay-method"]:checked');
    const detail = '/my-estimate.php?id=' + estimateId;
    try {
        if (!window.PortOne) throw new Error('');
        const prep = await post('/api/payment/prepare.php', { estimate_id: estimateId, method: sel ? sel.value : 'CARD' });
        if (!prep || !prep.ok) throw new Error('');
        const res = await PortOne.requestPayment(prep.request);
        if (!res || res.code !== undefined) throw new Error('');
        const fin = await post('/api/payment/complete.php', { paymentId: res.paymentId || prep.request.paymentId });
        location.href = detail + (fin && fin.ok ? '&paid=1' : '');
    } catch {
        location.href = detail;   // 견적은 접수됨 — 견적 상세의 결제 칸에서 다시 결제
    }
}

async function doPrint() {
    // 운임 계산 중이면 결과를 기다린 뒤 인쇄 (화면·인쇄 금액 일치)
    await frPromise;
    const fd = new FormData(document.getElementById('est-form'));
    const put = (id, v) => { document.getElementById(id).textContent = v; };
    put('pv-buyer',   fd.get('customer_name') || '-');
    put('pv-phone',   fd.get('phone') || '-');
    put('pv-email',   fd.get('email') || '-');
    put('pv-address', fd.get('site_address') || '-');
    const d = document.getElementById('delivery-date').value;
    const t = document.getElementById('delivery-time').value;
    put('pv-delivery', d ? `${d.replace(/-/g, '.')} ${t || ''}`.trim() : '미정');
    // 품목: 규격 곱하기 표시는 '×'(시안 12-14), 단위 칸 분리
    let html = '';
    itemRows().forEach((row, i) => {
        const name  = row.querySelector('td:first-child')?.childNodes[0]?.textContent.trim() || row.querySelector('td:first-child')?.textContent.trim() || '';
        const spec  = (row.dataset.specShow || row.dataset.spec || '-').replace(/(\d)\s*[*xX]\s*(?=\d)/g, '$1×');
        const qty   = rowQty(row);
        const price = parseInt(row.dataset.price) || 0;
        const sub   = price * qty;
        html += `<tr><td class="c">${i + 1}</td><td>${esc(name)}</td><td>${esc(spec)}</td><td class="c">${esc(row.dataset.unit || '-')}</td>`
              + `<td class="r">${qty.toLocaleString()}</td><td class="r">${price > 0 ? price.toLocaleString() + '원' : '문의'}</td>`
              + `<td class="r">${sub > 0 ? sub.toLocaleString() + '원' : '-'}</td></tr>`;
    });
    document.getElementById('pv-tbody').innerHTML = html;
    const a   = amountTexts('원');
    const fOk = FR.state === 'ok';
    put('pv-total',   a.total);
    put('pv-freight', fOk ? a.freight : '미산정');
    put('pv-vat-label', fOk ? '부가세 (10%)' : '부가세 (10%, 운반비 제외)');
    put('pv-vat',     a.vat);
    put('pv-final',   a.final);
    put('pv-final-sub', fOk ? '부가세 및 예상 운반비 포함' : '부가세 포함, 운반비 제외');
    put('pv-region',  a.region);
    const notes = [];
    if (!fOk && a.vat !== '-') notes.push('※ 현재 견적금액에는 운반비가 포함되어 있지 않습니다.');
    notes.push('※ 예상 운반비는 화물 시세 기준 참고 금액(부가세 별도, 지게차 상하차, 편도)이며, 담당자 확인 후 확정됩니다.');
    if (a.finalSuffix.includes('문의')) notes.push("※ '문의' 품목은 금액에 포함되지 않았으며, 담당자가 별도로 안내드립니다.");
    setNotes(document.getElementById('pv-note'), notes);
    window.print();
}

recalcTotal();
// 상담에서 배송 지역을 미리 골라 두었으면 바로 예상 운임 계산
if (frDest && frDest.get()) refreshFreight(0);
</script>

<!-- 인쇄 전용 견적서(시안 '견적서 A4(After)' 12-15 확정 — 확정 전이라 금액 이름은 '예상 견적금액') -->
<?php
$pvToday = date('Y.m.d');
$pvUntil = date('Y.m.d', strtotime('+7 days'));
$pvCorp  = ($user['role'] ?? '') === 'corporate';
?>
<div id="print-view">
    <div class="pv-top">
        <div class="pv-title">견적서</div>
        <table class="pv-meta">
            <tr><th>견적번호</th><td>EST-<?= date('Ymd') ?>-<?= rand(1, 999) ?></td></tr>
            <tr><th>견적일</th><td><?= $pvToday ?></td></tr>
            <tr><th>유효기간</th><td><?= $pvUntil ?>까지</td></tr>
        </table>
    </div>

    <div class="pv-parties">
        <div class="pv-pbox">
            <div class="pv-pbox-h">고객</div>
            <table>
                <tr><th><?= $pvCorp ? '담당자' : '고객명' ?></th><td id="pv-buyer">-</td></tr>
                <tr><th>전화</th><td id="pv-phone">-</td></tr>
                <tr><th>이메일</th><td id="pv-email">-</td></tr>
                <tr><th>현장 주소</th><td id="pv-address">-</td></tr>
            </table>
        </div>
        <div class="pv-pbox">
            <div class="pv-pbox-h">공급자</div>
            <table>
                <tr><th>상호</th><td><?= e(SITE_COMPANY_NAME) ?></td></tr>
                <tr><th>대표이사</th><td>김동의</td></tr>
                <tr><th>전화</th><td><?= e(SITE_CONTACT_PHONE) ?></td></tr>
                <tr><th>이메일</th><td><?= e(SITE_CONTACT_EMAIL) ?></td></tr>
            </table>
        </div>
    </div>

    <div class="pv-sec">견적 품목</div>
    <table class="pv-table">
        <thead>
            <tr>
                <th style="width:40px" class="c">No</th>
                <th>품목명</th>
                <th style="width:150px">규격</th>
                <th style="width:48px" class="c">단위</th>
                <th style="width:56px" class="r">수량</th>
                <th style="width:88px" class="r">단가</th>
                <th style="width:96px" class="r">금액</th>
            </tr>
        </thead>
        <tbody id="pv-tbody"></tbody>
        <tbody class="pv-sum">
            <tr><td colspan="3"></td><td class="k" colspan="3">상품 합계 (부가세 별도)</td><td class="r" id="pv-total">-</td></tr>
            <tr><td colspan="3"></td><td class="k" colspan="3">예상 운반비 (부가세 별도)</td><td class="r" id="pv-freight">미산정</td></tr>
            <tr class="v"><td colspan="3"></td><td class="k" colspan="3" id="pv-vat-label">부가세 (10%, 운반비 제외)</td><td class="r" id="pv-vat">-</td></tr>
            <tr class="g"><td colspan="3"></td><td class="k" colspan="3">예상 견적금액<small id="pv-final-sub">부가세 포함, 운반비 제외</small></td><td class="r" id="pv-final">-</td></tr>
        </tbody>
    </table>
    <div class="pv-notes" id="pv-note"></div>

    <div class="pv-sec">견적 조건</div>
    <table class="pv-kv">
        <tr><th>납품 희망일</th><td id="pv-delivery">미정</td></tr>
        <tr><th>배송 지역</th><td id="pv-region">미선택</td></tr>
        <tr><th>유의사항</th><td>상품 재고 및 납품 일정은 주문 전 확인해 주시기 바랍니다.<br>주문은 결제 완료 후 진행됩니다.</td></tr>
    </table>

    <div class="pv-sec">입금 계좌</div>
    <table class="pv-kv">
        <tr><th>은행명</th><td>하나은행</td></tr>
        <tr><th>계좌번호</th><td>238-910024-56104</td></tr>
        <tr><th>예금주</th><td>(주)비엠아이씨앤에스</td></tr>
    </table>

    <div class="pv-foot">
        <div>위와 같이 견적합니다.</div>
        <div class="pv-foot-d"><?= $pvToday ?></div>
        <div class="pv-seal"><?= e(SITE_COMPANY_NAME) ?></div>
    </div>
</div>

<?php render_footer(); ?>
