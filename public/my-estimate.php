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

render_header('견적 상세');
?>
<style>
.me-wrap{max-width:960px;margin:0 auto;padding:32px 24px 80px}
.me-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:20px}
.me-title{font-size:22px;font-weight:700}
.me-badge{font-size:14px;color:var(--color-text-secondary)}
.me-back{margin-left:auto;font-size:13px;color:var(--color-text-secondary)}
.me-table{width:100%;border-collapse:collapse;font-size:13px;background:#fff}
.me-table th,.me-table td{border-bottom:1px solid var(--color-border);padding:10px 8px;text-align:left;vertical-align:top}
.me-table th{background:#f7f8fa;font-weight:600;font-size:12px}
.me-table td.num,.me-table th.num{text-align:right;white-space:nowrap}
.me-off{display:block;font-size:11px;color:#6b7280}
.me-sum{margin-top:16px;margin-left:auto;max-width:360px;font-size:14px}
.me-sum div{display:flex;justify-content:space-between;padding:4px 0}
.me-sum .grand{border-top:1px solid var(--color-border);margin-top:6px;padding-top:10px;font-weight:700;font-size:16px;color:var(--color-primary)}
.me-note{font-size:12px;color:var(--color-text-secondary);margin-top:10px}
.me-pay{margin-top:28px;border:1px solid var(--color-border);background:#fff;padding:20px}
.me-pay h2{font-size:16px;font-weight:700;margin:0 0 14px}
.me-methods{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:16px}
.me-methods label{display:flex;align-items:center;justify-content:center;gap:6px;min-height:46px;box-sizing:border-box;border:1px solid var(--color-border);padding:0 14px;font-size:14px;cursor:pointer}
.me-methods label:has(input:checked){border-color:var(--color-primary);color:var(--color-primary);font-weight:600}
.me-paybtn{display:block;width:100%;height:52px;border:0;background:var(--color-primary);color:#fff;font-size:15px;font-weight:700;cursor:pointer}
.me-paybtn:disabled{background:#9aa0a6;cursor:default}
.me-msg{margin:10px 0 0;font-size:13px;color:#c62828}
.me-msg:empty{display:none}
.me-test{font-size:13px;font-weight:400;color:var(--color-text-secondary);margin-left:6px}
.me-info div{display:flex;gap:12px;padding:4px 0;font-size:14px}
.me-info dt,.me-info .k{width:96px;flex-shrink:0;color:var(--color-text-secondary)}
@media (max-width:640px){
  .me-wrap{padding:20px 16px 60px}
  .me-table .spec{display:none}
  .me-table th,.me-table td{padding:8px 4px;font-size:12px}
  .me-table td:first-child{word-break:break-all}
  .me-sum{max-width:none}
  .me-methods{grid-template-columns:1fr}
}
</style>

<div class="me-wrap">
    <div class="me-top">
        <div class="me-title">견적 #<?= str_pad((string) $id, 5, '0', STR_PAD_LEFT) ?></div>
        <span class="me-badge"><?= e($sLabels[$status] ?? $status) ?></span>
        <a class="me-back" href="/my-estimates.php">← 견적 목록</a>
    </div>

    <table class="me-table">
        <thead><tr><th>상품명</th><th class="spec">규격</th><th class="num">수량</th><th class="num">단가</th><th class="num">금액</th></tr></thead>
        <tbody>
        <?php foreach ($data['items'] as $it): ?>
            <tr>
                <td><?= e((string) ($it['name'] ?? '')) ?><?php if ((int) ($it['is_active'] ?? 1) !== 1): ?><span class="me-off">지금은 없는 상품입니다</span><?php endif; ?></td>
                <td class="spec"><?= e((string) ($it['spec'] ?? '')) ?></td>
                <td class="num"><?= number_format((int) $it['quantity']) ?></td>
                <td class="num"><?= (int) $it['pay_unit'] > 0 ? $won((int) $it['pay_unit']) : '가격 문의' ?></td>
                <td class="num"><?= (int) $it['pay_subtotal'] > 0 ? $won((int) $it['pay_subtotal']) : '-' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <div class="me-sum">
        <div><span>상품 금액</span><span><?= $won($amount['goods']) ?></span></div>
        <?php if ($confirmed): ?>
        <?php if (!(payment_review_user($user) && (int) $amount['shipping'] === 0)): // 심사용 계정은 운반비 0원 줄 숨김(12-03) ?>
        <div><span>운반비</span><span><?= $won($amount['shipping']) ?></span></div>
        <?php endif; ?>
        <?php if ($amount['discount'] > 0): ?><div><span>할인</span><span>-<?= $won($amount['discount']) ?></span></div><?php endif; ?>
        <div><span>부가세</span><span><?= $won($amount['vat']) ?></span></div>
        <div class="grand"><span>최종 결제 금액</span><span><?= $won($amount['final']) ?></span></div>
        <?php else: ?>
        <p class="me-note">운반비와 최종 금액은 담당자 확인 후 안내해 드립니다.</p>
        <?php endif; ?>
    </div>

    <?php if ($payOn && ($status === 'SENT' || $direct || $latest)): ?>
    <section class="me-pay" aria-labelledby="me-pay-h">
        <h2 id="me-pay-h">결제<?php if ($isTest): ?><span class="me-test">(테스트 결제)</span><?php endif; ?></h2>
        <?php if ($paid): ?>
            <dl class="me-info">
                <div><dt>결제 상태</dt><dd>결제 완료</dd></div>
                <div><dt>결제 수단</dt><dd><?= e(payment_method_label($raw)) ?></dd></div>
                <div><dt>결제 금액</dt><dd><?= $won((int) $latest['amount']) ?></dd></div>
                <?php if (!empty($latest['paid_at'])): ?><div><dt>결제 일시</dt><dd><?= e(substr((string) $latest['paid_at'], 0, 16)) ?></dd></div><?php endif; ?>
            </dl>
        <?php elseif ($vbankWait): $va = $raw['virtualAccount'] ?? []; ?>
            <dl class="me-info">
                <div><dt>결제 상태</dt><dd>입금 대기</dd></div>
                <div><dt>입금 은행</dt><dd><?= e(payment_bank_label((string) ($va['bank'] ?? ''))) ?></dd></div>
                <div><dt>계좌번호</dt><dd><?= e((string) ($va['accountNumber'] ?? '')) ?></dd></div>
                <?php if (!empty($va['remitteeName'])): ?><div><dt>예금주</dt><dd><?= e((string) $va['remitteeName']) ?></dd></div><?php endif; ?>
                <div><dt>입금 금액</dt><dd><?= $won((int) $latest['amount']) ?></dd></div>
                <?php if (!empty($va['expiredAt'])): ?><div><dt>입금 기한</dt><dd><?= e(date('Y-m-d H:i', strtotime((string) $va['expiredAt']) ?: time())) ?> 까지</dd></div><?php endif; ?>
            </dl>
            <p class="me-note">입금이 확인되면 결제 완료로 바뀝니다. 입금 기한이 지나면 다시 결제할 수 있습니다.</p>
        <?php elseif ($canPay): ?>
            <div class="me-methods" role="radiogroup" aria-label="결제 수단">
                <?php $first = true; foreach (PAYMENT_METHODS as $k => $label): ?>
                <label><input type="radio" name="pay-method" value="<?= e($k) ?>"<?= $first ? ' checked' : '' ?>> <?= e($label) ?></label>
                <?php $first = false; endforeach; ?>
            </div>
            <button type="button" class="me-paybtn" id="me-paybtn"><?= $won($amount['final']) ?> 결제하기</button>
            <p class="me-msg" id="me-msg" role="alert"></p>
        <?php elseif (($status === 'SENT' || $direct) && !$amount['ok']): ?>
            <p class="me-note">가격 문의 품목이 있어 온라인 결제를 할 수 없습니다. 담당자에게 문의해 주세요.</p>
        <?php elseif ($latest && $latest['order_status'] === 'CANCELED'): ?>
            <p class="me-note">결제가 취소되었습니다.</p>
        <?php endif; ?>
    </section>
    <?php endif; ?>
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
    btn.disabled = true; btn.textContent = '결제창을 여는 중…'; msg.textContent = '';
    post('/api/payment/prepare.php', { estimate_id: estimateId, method: sel.value })
      .then(function (prep) {
        if (!prep || !prep.ok) { throw new Error((prep && prep.error) || ''); }
        return PortOne.requestPayment(prep.request).then(function (res) {
          if (!res || res.code !== undefined) {   // 고객이 창을 닫거나 실패
            throw new Error((res && res.message) ? '결제가 완료되지 않았습니다. (' + res.message + ')' : '결제가 완료되지 않았습니다.');
          }
          btn.textContent = '결제 확인 중…';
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
