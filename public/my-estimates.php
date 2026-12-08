<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/layout.php';
require_once __DIR__ . '/../app/cart.php';   // estimate_display_totals — 회원 화면 금액(회원 할인가)
require_once __DIR__ . '/../app/estimate_expire.php';  // 발송 7일 지난 견적 → 기간 만료
estimate_expire_sent();

if (!is_logged_in()) {
    redirect('/login.php?redirect=' . urlencode('/my-estimates.php'));
}

$user = current_user();
$uid  = (int) $user['id'];
$pdo  = db();

$sLabels = ['REQUESTED'=>'접수됨','WORKING'=>'작성중','SENT'=>'견적 도착','APPROVED'=>'완료','EXPIRED'=>'기간 만료','CANCELED'=>'취소'];
$sBadges = ['REQUESTED'=>'badge-req','WORKING'=>'badge-wip','SENT'=>'badge-sent','APPROVED'=>'badge-done','EXPIRED'=>'badge-off','CANCELED'=>'badge-off'];

// 내 견적 목록 (품목 수 포함)
$estimates = [];
try {
    $st = $pdo->prepare(
        "SELECT e.id, e.status, e.created_at,
                COUNT(ei.id) AS item_cnt,
                COALESCE(SUM(ei.quantity * ei.unit_price), 0) AS total_amount
         FROM estimates e
         LEFT JOIN estimate_items ei ON ei.estimate_id = e.id
         WHERE e.user_id = :uid
         GROUP BY e.id, e.status, e.created_at
         ORDER BY e.id DESC
         LIMIT 50"
    );
    $st->execute(['uid' => $uid]);
    $estimates = $st->fetchAll();
    // 회원 화면 금액: 회원 등급별 할인가 합계(표시 전용 — 저장 단가·관리자 화면은 원래대로)
    $dispTotals = estimate_display_totals(array_column($estimates, 'id'));
    foreach ($estimates as $i => $row) {
        if (isset($dispTotals[(int) $row['id']])) { $estimates[$i]['total_amount'] = $dispTotals[(int) $row['id']]; }
    }
} catch (\Throwable $e) {
    // DB 오류 시 빈 목록으로 graceful fallback
    $estimates = [];
}

render_header('요청된 견적');
?>
<style>
.my-wrap{max-width:960px;margin:0 auto;padding:32px 24px 80px}
.my-title{font-size:22px;font-weight:700;margin-bottom:4px}
.my-sub{font-size:13px;color:var(--color-text-secondary);margin-bottom:28px}
.est-list{display:flex;flex-direction:column;gap:10px;}
.est-card{border:1px solid var(--color-border);background:#fff;padding:16px 20px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;color:inherit;text-decoration:none;}
.est-card-id{font-size:11px;color:#aaa;font-family:monospace;flex-shrink:0;width:70px;}
.est-card-info{flex:1;min-width:0;}
.est-card-date{font-size:13px;font-weight:600;color:var(--color-text-primary);}
.est-card-meta{font-size:12px;color:var(--color-text-secondary);margin-top:2px;}
.est-card-amount{font-size:14px;font-weight:700;color:var(--color-primary);flex-shrink:0;text-align:right;}
.est-card-status{flex-shrink:0;}
@media (max-width:640px){
  /* 좁은 폭에서 '날짜 접수'가 두 줄로 나뉘던 것 — 날짜 줄은 줄바꿈 없이, 칸이 모자라면 금액·상태가 다음 줄로(마이페이지 이전주문 카드와 같은 규칙) */
  .est-card{gap:6px 12px;padding:12px 14px;}
  .est-card-id{width:auto;}
  .est-card-info{flex:1 0 auto;}
  .est-card-date{white-space:nowrap;}
}
.badge-req{background:#fff3cd;color:#856404;padding:3px 9px;font-size:11px;font-weight:600;}
.badge-wip{background:#e8eaed;color:#555;padding:3px 9px;font-size:11px;font-weight:600;}
.badge-sent{background:#d1e7dd;color:#0a6640;padding:3px 9px;font-size:11px;font-weight:600;}
.badge-done{background:#cce5ff;color:#004085;padding:3px 9px;font-size:11px;font-weight:600;}
.badge-off{background:#f8d7da;color:#842029;padding:3px 9px;font-size:11px;font-weight:600;}
.empty-box{padding:48px 0;text-align:center;color:var(--color-text-secondary);font-size:14px;border:1px solid var(--color-border);}
.btn-new{display:inline-flex;align-items:center;gap:6px;margin-top:14px;padding:10px 20px;background:var(--color-primary);color:#fff;font-size:13px;font-weight:600;text-decoration:none;}
</style>

<div class="my-wrap">
    <div class="my-title">요청된 견적</div>
    <p class="my-sub">접수된 견적 요청 내역입니다. 담당자 검토 후 연락드립니다.</p>

    <?php if ($estimates): ?>
    <div class="est-list">
    <?php foreach ($estimates as $e):
        $badge = $sBadges[$e['status']] ?? 'badge-off';
        $label = $sLabels[$e['status']] ?? $e['status'];
        $date  = substr($e['created_at'], 0, 10);
        $total = (int)$e['total_amount'];
        $cnt   = (int)$e['item_cnt'];
    ?>
    <a class="est-card" href="/my-estimate.php?id=<?= (int) $e['id'] ?>">
        <div class="est-card-id">#<?= (int)$e['id'] ?></div>
        <div class="est-card-info">
            <div class="est-card-date"><?= e($date) ?> 접수</div>
            <div class="est-card-meta">품목 <?= $cnt ?>종</div>
        </div>
        <div class="est-card-amount"><?= $total > 0 ? number_format($total).'원' : '담당자 문의' ?></div>
        <div class="est-card-status"><span class="<?= $badge ?>"><?= $label ?></span></div>
    </a>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty-box">
        아직 접수된 견적이 없습니다.<br>
        <a href="/" class="btn-new">상품 보러 가기</a>
    </div>
    <?php endif; ?>
</div>

<?php render_footer(); ?>
