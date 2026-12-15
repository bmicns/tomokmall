<?php
declare(strict_types=1);
/**
 * 회원 견적 상세 — GET /my-estimate.php?id=N (본인 견적만)
 * 품목·단가(회원 등급 단가, 담당자 조정 단가 우선)·운임·할인·부가세·최종 금액, 담당자가 발송한 견적(SENT)이면 [결제하기].
 * 결제(포트원 V2·KG이니시스)는 app/payment.php — 기능 스위치 FEATURE_PAYMENT·키·DB 칸이 없으면 결제 칸이 안 보이고 견적 내용만.
 * 금액 계산은 payment_calc_amount 하나(화면·결제 같은 값). 가격 계산식·저장 단가는 바꾸지 않는다.
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/layout.php';
require __DIR__ . '/../app/payment.php';
require_once __DIR__ . '/../app/estimate_expire.php';  // 발송 7일 지난 견적 → 기간 만료
estimate_expire_sent();

$id = (int) ($_GET['id'] ?? 0);
if (!is_logged_in()) {
    redirect('/login.php?redirect=' . urlencode('/my-estimate.php?id=' . $id));
}
$user = current_user();
$data = null;
try {
    $data = payment_load_estimate($id);
} catch (\Throwable $e) {
    $data = null;
}
if (!$data || (int) ($data['estimate']['user_id'] ?? 0) !== (int) $user['id']) {
    http_response_code(404);
    render_header('견적 상세');
    echo '<div style="max-width:560px;margin:0 auto;padding:64px 24px;text-align:center"><p>견적을 찾을 수 없습니다.</p>'
       . '<a class="btn-to-quick" href="/my-estimates.php">견적 목록</a></div>';
    render_footer();
    exit;
}

$est    = $data['estimate'];
$amount = $data['amount'];
$status = (string) $est['status'];
$direct    = payment_review_user($user) && $status === 'REQUESTED';   // 결제사 심사용 계정 — 발송 전 견적도 바로 결제(12-03)
$confirmed = in_array($status, ['SENT', 'APPROVED'], true) || $direct;   // 담당자가 운임·할인을 확정한 견적
$sLabels = ['REQUESTED' => '접수됨', 'WORKING' => '작성중', 'SENT' => '견적 도착', 'APPROVED' => '완료', 'EXPIRED' => '기간 만료', 'CANCELED' => '취소'];

$payOn   = payment_visible($user);
$latest  = null;
try {
    $latest = payment_latest_for_estimate($id);
} catch (\Throwable $e) {
    $latest = null;
}
$raw      = $latest['raw'] ?? [];
$paid     = $latest && $latest['order_status'] !== 'CANCELED' && $latest['payment_status'] === 'DONE';
$vbankWait = $latest && $latest['order_status'] === 'PENDING' && ($raw['status'] ?? '') === 'VIRTUAL_ACCOUNT_ISSUED';
$canPay  = $payOn && ($status === 'SENT' || $direct) && !$paid && !$vbankWait && $amount['ok'];
$isTest  = payment_config()['mode'] === 'test';
$won     = static fn(int $v): string => number_format($v) . '원';

// 견적 정보 표 값 — 견적일 = 발송일(sent_at, 없으면 요청일), 유효기간 = 견적일부터 7일(견적서 안내와 같음)
$sentTs  = !empty($est['sent_at']) ? strtotime((string) $est['sent_at']) : false;
$baseTs  = $sentTs ?: strtotime((string) ($est['created_at'] ?? ''));
$reqAt   = (string) ($est['requested_delivery_at'] ?? '');
if ($reqAt !== '') {
    $reqTs   = strtotime($reqAt);
    $reqShow = $reqTs ? date(date('H:i', $reqTs) === '00:00' ? 'Y-m-d' : 'Y-m-d H:i', $reqTs) : $reqAt;
} else {
    $reqShow = (string) ($est['requested_date'] ?? '') ?: '미정';
}
$showStatus = !$paid && !in_array($status, ['SENT', 'APPROVED'], true);   // 접수됨·기간 만료·취소는 표에 진행 상태로

render_header($paid ? '주문상세' : '견적서');
?>
<style>
/* 견적 상세·결제 / 결제 완료 — 디자인 시안 '견적 상세·결제(After)'·'견적 상세·결제 완료(After)'(12-03 마스터님 확정) */
.me-wrap{max-width:960px;margin:0 auto;padding:24px 24px 64px}
.me-back{display:inline-block;margin-bottom:12px;font-size:12.5px;color:var(--color-text-secondary);text-decoration:none}
.me-back:hover{color:var(--color-text-primary)}
.me-title{font-size:20px;font-weight:700;margin-bottom:18px}
/* [견적서 출력] = 인쇄·PDF 저장 화면(새 창, 12-15 마스터님) — 테두리 버튼 중 40, 마우스 올림 = 배경만 옅게 */
.me-head{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:16px}
.me-head .me-title{margin-bottom:0}
.me-docbtn{display:inline-flex;align-items:center;height:40px;padding:0 16px;border:1px solid var(--color-border);border-radius:4px;background:#fff;color:var(--color-text-primary);font-size:13px;font-weight:600;text-decoration:none;white-space:nowrap}
.me-docbtn:hover{background:#F5F5F5}
.me-h3{font-size:15px;font-weight:700;margin:0 0 8px}
.me-cnt,.me-test{font-size:12.5px;font-weight:400;color:var(--color-text-secondary)}
.me-test{margin-left:6px}
.me-info{width:100%;border-collapse:collapse;border-top:1px solid var(--color-text-primary);margin-bottom:24px}
.me-info th{width:110px;background:#F5F5F5;padding:8px 14px;text-align:left;font-size:12.5px;font-weight:600;border-bottom:1px solid var(--color-border)}
.me-info td{padding:8px 14px;font-size:13.5px;border-bottom:1px solid var(--color-border);overflow-wrap:anywhere}
.me-table{width:100%;border-collapse:collapse;border-top:1px solid var(--color-text-primary);margin-bottom:24px}
.me-table th{background:#F5F5F5;font-weight:600;font-size:12.5px;padding:8px 12px;border-bottom:1px solid var(--color-border);text-align:left}
.me-table td{padding:10px 12px;font-size:13.5px;border-bottom:1px solid var(--color-border);vertical-align:top}
.me-table .num{text-align:right;white-space:nowrap}
.me-table .ctr{text-align:center;white-space:nowrap}
.me-off{display:block;font-size:12px;color:#6b7280}
.me-info tr:hover td,.me-table tr:hover td{background:transparent}   /* 전역 표 줄 강조(styles.css) 없음 — 시안 */
.me-spec-m{display:none}
.me-methods{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.me-methods label{display:flex;align-items:center;justify-content:center;gap:8px;height:44px;box-sizing:border-box;border:1px solid var(--color-border);font-size:13.5px;cursor:pointer;background:#fff}
.me-methods label:has(input:checked){border-color:var(--color-primary);color:var(--color-primary);font-weight:600}
.me-methods input{margin:0;accent-color:var(--color-primary)}
.me-note{font-size:13px;color:var(--color-text-secondary);margin:10px 0 0;line-height:1.6}
.me-box{border-top:1px solid var(--color-text-primary);padding-top:14px;margin-top:24px}
.me-box .me-h3{margin-bottom:8px}
.me-row{display:flex;justify-content:space-between;font-size:13.5px;padding:4px 0;color:#555}
.me-row b{font-weight:500;color:var(--color-text-primary)}
.me-fin{display:flex;justify-content:space-between;align-items:baseline;border-top:1px solid var(--color-border);margin-top:10px;padding-top:14px;font-size:14px;font-weight:700}
.me-fin span:last-child{font-size:20px;color:var(--color-primary)}
.me-paybtn{display:block;width:100%;height:48px;margin-top:14px;border:0;background:var(--color-primary);color:#fff;font-size:15px;font-weight:700;font-family:var(--font);cursor:pointer}
.me-paybtn:disabled{cursor:default}   /* 누른 뒤에도 모양·글자 그대로(중복 클릭만 막음, 12-03) */
.me-msg{margin:10px 0 0;font-size:13px;color:#c62828;line-height:1.5;text-align:center}
.me-msg:empty{display:none}
@media (max-width:640px){
  .me-wrap{padding:20px 16px 60px}
  .me-info th{width:96px;padding:10px 12px}
  .me-info td{padding:10px 12px}
  .me-table .spec,.me-table .unit{display:none}
  .me-spec-m{display:block;font-size:12px;color:var(--color-text-secondary);margin-top:2px}
  .me-table th,.me-table td{padding:10px 6px;font-size:13px}
  .me-table td:first-child{word-break:break-all}
  .me-methods{grid-template-columns:1fr}
  .me-fin span:last-child{font-size:20px}
}
</style>

<div class="me-wrap">
    <a class="me-back" href="/my-estimates.php">← 견적 목록</a>
    <div class="me-head">
        <div class="me-title"><?= $paid ? '주문상세' : '견적서' ?></div>
        <?php if ($status !== 'CANCELED'): ?><a class="me-docbtn" href="/my-estimate-doc.php?id=<?= (int) $id ?>" target="_blank" rel="noopener">견적서 출력</a><?php endif; ?>
    </div>

    <div class="me-h3">견적 정보</div>
    <table class="me-info">
        <tbody>
            <tr><th scope="row">주문 번호</th><td>#<?= (int) $id ?></td></tr>
            <?php if ($showStatus): ?><tr><th scope="row">진행 상태</th><td><?= e($sLabels[$status] ?? $status) ?></td></tr><?php endif; ?>
            <?php if ($baseTs): ?><tr><th scope="row"><?= $sentTs ? '견적일' : '요청일' ?></th><td><?= e(date('Y-m-d', $baseTs)) ?></td></tr><?php endif; ?>
            <?php if ($sentTs && !$paid && $status === 'SENT'): ?><tr><th scope="row">유효기간</th><td><?= e(date('Y-m-d', strtotime('+7 days', $sentTs))) ?>까지 (발행일부터 7일)</td></tr><?php endif; ?>
            <tr><th scope="row">납품지</th><td><?= e(trim((string) ($est['site_address'] ?? '')) ?: '-') ?></td></tr>
            <tr><th scope="row">희망 납품일</th><td><?= e($reqShow) ?></td></tr>
        </tbody>
    </table>

    <div class="me-h3">견적 품목 <span class="me-cnt"><?= count($data['items']) ?>건</span></div>
    <table class="me-table">
        <thead><tr><th>상품명</th><th class="spec">규격</th><th class="ctr unit">단위</th><th class="num">수량</th><th class="num">단가</th><th class="num">금액</th></tr></thead>
        <tbody>
        <?php foreach ($data['items'] as $it): $rawSpec = trim((string) ($it['spec'] ?? '')); $sp = parse_spec_field($rawSpec); $unit = unit_display_label($sp['unit']);
            if ($sp['spec'] === '' && $rawSpec !== '' && !str_contains($rawSpec, ':')) { $sp['spec'] = $rawSpec; }   // '규격:' 머리 없는 옛 표기는 원문 그대로 ?>
            <tr>
                <td><?= e((string) ($it['name'] ?? '')) ?><?php if ($sp['spec'] !== ''): ?><span class="me-spec-m"><?= e($sp['spec']) ?></span><?php endif; ?><?php if ((int) ($it['is_active'] ?? 1) !== 1): ?><span class="me-off">지금은 없는 상품입니다</span><?php endif; ?></td>
                <td class="spec"><?= e($sp['spec'] !== '' ? $sp['spec'] : '-') ?></td>
                <td class="ctr unit"><?= e($unit !== '' ? $unit : '-') ?></td>
                <td class="num"><?= number_format((int) $it['quantity']) ?></td>
                <td class="num"><?= (int) $it['pay_unit'] > 0 ? $won((int) $it['pay_unit']) : '가격 문의' ?></td>
                <td class="num"><?= (int) $it['pay_subtotal'] > 0 ? $won((int) $it['pay_subtotal']) : '-' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($payOn && $paid): ?>
    <div class="me-h3">결제 정보</div>
    <table class="me-info" style="margin-bottom:0">
        <tbody>
            <tr><th scope="row">결제 상태</th><td>결제 완료</td></tr>
            <tr><th scope="row">결제 수단</th><td><?= e(payment_method_label($raw)) ?></td></tr>
            <?php if (!empty($latest['paid_at'])): ?><tr><th scope="row">결제 일시</th><td><?= e(substr((string) $latest['paid_at'], 0, 16)) ?></td></tr><?php endif; ?>
        </tbody>
    </table>
    <?php elseif ($payOn && $vbankWait): $va = $raw['virtualAccount'] ?? []; ?>
    <div class="me-h3">결제 정보</div>
    <table class="me-info" style="margin-bottom:0">
        <tbody>
            <tr><th scope="row">결제 상태</th><td>입금 대기</td></tr>
            <tr><th scope="row">입금 은행</th><td><?= e(payment_bank_label((string) ($va['bank'] ?? ''))) ?></td></tr>
            <tr><th scope="row">계좌번호</th><td><?= e((string) ($va['accountNumber'] ?? '')) ?></td></tr>
            <?php if (!empty($va['remitteeName'])): ?><tr><th scope="row">예금주</th><td><?= e((string) $va['remitteeName']) ?></td></tr><?php endif; ?>
            <tr><th scope="row">입금 금액</th><td><?= $won((int) $latest['amount']) ?></td></tr>
            <?php if (!empty($va['expiredAt'])): ?><tr><th scope="row">입금 기한</th><td><?= e(date('Y-m-d H:i', strtotime((string) $va['expiredAt']) ?: time())) ?> 까지</td></tr><?php endif; ?>
        </tbody>
    </table>
    <p class="me-note">입금이 확인되면 결제 완료로 바뀝니다. 입금 기한이 지나면 다시 결제할 수 있습니다.</p>
    <?php elseif ($canPay): ?>
    <div class="me-h3">결제 수단<?php if ($isTest): ?><span class="me-test">(테스트 결제)</span><?php endif; ?></div>
    <div class="me-methods" role="radiogroup" aria-label="결제 수단">
        <?php $first = true; foreach (PAYMENT_METHODS as $k => $label): ?>
        <label><input type="radio" name="pay-method" value="<?= e($k) ?>"<?= $first ? ' checked' : '' ?>> <?= e($label) ?></label>
        <?php $first = false; endforeach; ?>
    </div>
    <?php elseif ($payOn && ($status === 'SENT' || $direct) && !$amount['ok']): ?>
    <p class="me-note">가격 문의 품목이 있어 온라인 결제를 할 수 없습니다. 담당자에게 문의해 주세요.</p>
    <?php elseif ($payOn && $latest && $latest['order_status'] === 'CANCELED'): ?>
    <p class="me-note">결제가 취소되었습니다.</p>
    <?php endif; ?>

    <section class="me-box" aria-labelledby="me-sum-h">
        <div class="me-h3" id="me-sum-h"><?= $confirmed ? '결제 금액' : '예상 금액' ?></div>
        <div class="me-row"><span>상품 금액</span><b><?= $won($amount['goods']) ?></b></div>
        <?php if ($confirmed): ?>
        <?php if (!(payment_review_user($user) && (int) $amount['shipping'] === 0)): // 심사용 계정은 운반비 0원 줄 숨김(12-03) ?>
        <div class="me-row"><span>운반비</span><b><?= $won($amount['shipping']) ?></b></div>
        <?php endif; ?>
        <?php if ($amount['discount'] > 0): ?><div class="me-row"><span>할인</span><b>-<?= $won($amount['discount']) ?></b></div><?php endif; ?>
        <div class="me-row"><span>부가세 (10%)</span><b><?= $won($amount['vat']) ?></b></div>
        <div class="me-fin"><span><?= $paid ? '결제 금액' : '최종 결제 금액' ?></span><span><?= $won($paid ? (int) $latest['amount'] : $amount['final']) ?></span></div>
        <?php else: ?>
        <p class="me-note">운반비와 최종 금액은 담당자 확인 후 안내해 드립니다.</p>
        <?php endif; ?>
        <?php if ($canPay): ?>
        <button type="button" class="me-paybtn" id="me-paybtn">결제하기</button>
        <p class="me-msg" id="me-msg" role="alert"></p>
        <?php endif; ?>
    </section>
</div>

<?php if ($canPay): ?>
<script src="https://cdn.portone.io/v2/browser-sdk.js"></script>
<script>
(function () {
  var btn = document.getElementById('me-paybtn');
  var msg = document.getElementById('me-msg');
  var estimateId = <?= (int) $id ?>;
  var label = btn.textContent;
  function done(text) { msg.textContent = text || ''; btn.disabled = false; btn.textContent = label; }
  function post(url, body) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  btn.addEventListener('click', function () {
    var sel = document.querySelector('input[name="pay-method"]:checked');
    if (!sel) { done('결제 수단을 선택해 주세요.'); return; }
    if (!window.PortOne) { done('결제창을 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.'); return; }
    btn.disabled = true; msg.textContent = '';
    post('/api/payment/prepare.php', { estimate_id: estimateId, method: sel.value })
      .then(function (prep) {
        if (!prep || !prep.ok) { throw new Error((prep && prep.error) || ''); }
        return PortOne.requestPayment(prep.request).then(function (res) {
          if (!res || res.code !== undefined) {   // 고객이 창을 닫거나 실패
            throw new Error((res && res.message) ? '결제가 완료되지 않았습니다. (' + res.message + ')' : '결제가 완료되지 않았습니다.');
          }
          return post('/api/payment/complete.php', { paymentId: res.paymentId || prep.request.paymentId });
        });
      })
      .then(function (fin) {
        if (!fin || !fin.ok) { throw new Error((fin && fin.error) || ''); }
        location.href = '/my-estimate.php?id=' + estimateId + '&paid=1';
      })
      .catch(function (err) { done((err && err.message) || '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.'); });
  });
})();
</script>
<?php endif; ?>
<?php render_footer(); ?>
