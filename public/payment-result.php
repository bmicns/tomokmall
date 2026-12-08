<?php
declare(strict_types=1);
/**
 * 결제창에서 돌아오는 화면(모바일은 결제창이 페이지를 옮김) — GET ?paymentId=…&code=…&message=…
 * code 가 있으면 실패·취소, 없으면 포트원에 다시 물어 반영(payment_sync, 본인 주문만)한 뒤 견적 상세로 이동.
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/layout.php';
require __DIR__ . '/../app/payment.php';

$user = current_user();
if (!$user) {
    redirect('/login.php?redirect=' . urlencode('/my-estimates.php'));
}
$pid  = (string) ($_GET['paymentId'] ?? '');
$code = (string) ($_GET['code'] ?? '');
$estimateId = 0;
$msg = '';
if ($pid !== '') {
    $st = db()?->prepare('SELECT o.estimate_id FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.pg_order_id = :pid AND o.user_id = :uid');
    if ($st) {
        $st->execute(['pid' => $pid, 'uid' => (int) $user['id']]);
        $estimateId = (int) ($st->fetchColumn() ?: 0);
    }
}
if ($code === '' && $pid !== '') {
    $res = payment_sync($pid, 'redirect', (int) $user['id']);
    if ($res['ok'] && $estimateId > 0) {
        redirect('/my-estimate.php?id=' . $estimateId . '&paid=1');
    }
    $msg = $res['error'] ?? PAYMENT_ERR_GENERIC;
} else {
    $msg = '결제가 완료되지 않았습니다. 다시 시도해 주세요.';
}

render_header('결제 결과');
?>
<div style="max-width:560px;margin:0 auto;padding:64px 24px;text-align:center">
    <p style="font-size:16px;font-weight:600;margin-bottom:20px"><?= e($msg) ?></p>
    <a class="btn-to-quick" href="<?= $estimateId > 0 ? '/my-estimate.php?id=' . $estimateId : '/my-estimates.php' ?>">견적으로 돌아가기</a>
</div>
<?php render_footer(); ?>
