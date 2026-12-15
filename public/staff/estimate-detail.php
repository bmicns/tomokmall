<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/auth.php';
require __DIR__ . '/../../app/staff_layout.php';
require __DIR__ . '/../../app/payment.php';
require __DIR__ . '/../../app/po_shipment_ui.php';

$staffUser = require_staff();
require_once __DIR__ . '/../../app/estimate_expire.php';  // 발송 7일 지난 견적 → 기간 만료
estimate_expire_sent();

$id = (int)($_GET['id'] ?? 0);
if (!$id) { header('Location: /staff/index.php'); exit; }

// ── 견적 상세 조회 ─────────────────────────────────────────────
$est = db()->prepare(
    'SELECT e.*, u.name AS staff_name
     FROM estimates e
     LEFT JOIN users u ON u.id = e.staff_id
     WHERE e.id = :id'
);
$est->execute(['id' => $id]);
$estimate = $est->fetch();
if (!$estimate) { header('Location: /staff/index.php'); exit; }

$itemSt = db()->prepare(
    'SELECT ei.*, p.name AS product_name, p.spec, p.brand, p.price_b2b, p.price_b2c, p.is_active AS product_active
     FROM estimate_items ei
     JOIN products p ON p.id = ei.product_id
     WHERE ei.estimate_id = :id ORDER BY ei.id'
);
$itemSt->execute(['id' => $id]);
$items = $itemSt->fetchAll();

// 소계 계산
$subtotal = 0;
foreach ($items as $it) {
    $price     = $it['adjusted_price'] ?? $it['unit_price'];
    $subtotal += $price * $it['quantity'];
}
$total = $subtotal + ($estimate['shipping_fee'] ?? 0) - ($estimate['discount_amt'] ?? 0);

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES);
$statusLabels = [
    'REQUESTED' => '접수됨', 'WORKING' => '작성중',
    'SENT' => '발송됨', 'APPROVED' => '완료', 'EXPIRED' => '기간 만료', 'CANCELED' => '취소',
];
$isEditable = in_array($estimate['status'], ['REQUESTED', 'WORKING'], true);

// 고객 결제 금액(회원 등급 단가·조정 단가 + 운임 − 할인 + 부가세 — 고객 견적 상세·결제와 같은 계산, app/payment.php)·결제 상태.
// 결제 기능이 준비되지 않았으면(키·DB 칸) 이 칸은 안 보인다. 실패해도 견적 화면은 그대로
$payInfo = null; $payLatest = null;
if (payment_configured() && payment_schema_ready()) {
    try {
        $payInfo   = payment_load_estimate($id);
        $payLatest = payment_latest_for_estimate($id);
    } catch (\Throwable $e) {
        $payInfo = null;
    }
}
$isAdmin = ($staffUser['role'] ?? '') === 'admin';

render_staff_header("견적 #{$id} 상세", 'estimates');
?>
<style>
.est-layout{display:grid;grid-template-columns:1fr 290px;gap:20px;align-items:start}
.est-layout>div{min-width:0}
.est-section{margin-bottom:20px}
.est-section-title{font-size:13px;font-weight:700;color:#1a2035;margin-bottom:10px;padding-bottom:6px;border-bottom:1px solid #e8eaed}
.item-table{width:100%;border-collapse:collapse;font-size:13px}
.item-table th{background:#f8f9fb;padding:8px 10px;text-align:left;font-size:12px;font-weight:600;color:#555;border-bottom:1px solid #e8eaed;white-space:nowrap}
.item-table td{padding:8px 10px;border-bottom:1px solid #f0f0f0;vertical-align:middle}
.item-table tr:last-child td{border-bottom:none}
.price-input{width:90px;border:1px solid #e0e0e0;border-radius:4px;padding:4px 6px;font-size:12px;text-align:right}
.price-input:focus{border-color:#003580;outline:none}
.num-input{width:60px;border:1px solid #e0e0e0;border-radius:4px;padding:4px 6px;font-size:12px;text-align:right}
.side-panel{display:flex;flex-direction:column;gap:16px;margin-top:37px}
@media(max-width:900px){.side-panel{margin-top:0}}
.info-box{background:#fff;border:1px solid #e8eaed;border-radius:8px;padding:16px}
.info-box-title{font-size:12px;font-weight:700;color:#003580;margin-bottom:10px;padding-bottom:6px;border-bottom:1px solid #f0f0f0}
.info-row{display:flex;justify-content:space-between;align-items:flex-start;gap:8px;margin-bottom:6px;font-size:12px}
.info-row:last-child{margin-bottom:0}
.info-label{color:#888;flex-shrink:0;white-space:nowrap}
.info-value{color:#1a2035;font-weight:600;text-align:right;word-break:break-all}
.total-row{display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px;padding:3px 0}
.total-row.grand{font-weight:800;font-size:14px;color:#003580;border-top:1px solid #e8eaed;padding-top:8px;margin-top:4px}
.action-bar{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}
.smemo{display:block;width:100%;height:80px;border:1px solid #DDDDDD;border-radius:4px;padding:8px 12px;font-size:13px;line-height:1.5;font-family:inherit;color:#1a2035;background:#fff;resize:none;outline:none}
.smemo::placeholder{color:#aaa}
.smemo:focus{border-color:#003580}
.smemo-f{display:flex;justify-content:flex-end;margin-top:8px}
.smemo-btn{height:32px;padding:0 12px;border:1px solid #DDDDDD;border-radius:4px;background:#fff;color:#444;font-size:12px;font-weight:600;font-family:inherit;cursor:pointer}
.smemo-btn:hover{background:#f5f5f5}
.memo-area{width:100%;border:1px solid #e8eaed;border-radius:4px;padding:8px;font-size:12px;min-height:80px;resize:vertical;outline:none;font-family:inherit}
.memo-area:focus{border-color:#003580}
.fee-field{display:flex;align-items:center;gap:8px;margin-bottom:8px}
.fee-field label{font-size:12px;color:#666;flex-shrink:0;width:60px}
.fee-field input{flex:1;border:1px solid #e8eaed;border-radius:4px;padding:5px 8px;font-size:12px;text-align:right;outline:none}
.fee-field input:focus{border-color:#003580}
/* 운반비 자동 계산 + 담당자 할증(12-08 결정: 기본 운반비는 T map 거리, 특수 지역·현장 할증은 담당자가 더함) */
.fr-calc{margin:4px 0 12px;padding:12px;border:1px solid #e8eaed;border-radius:8px;background:#fafbfc;font-size:12px}
.fr-calc-t{font-weight:600;color:#333;margin-bottom:8px}
.fr-calc-row{display:flex;align-items:center;gap:8px;margin-bottom:8px;position:relative}
.fr-calc-row select{flex:1;min-width:0;height:30px;border:1px solid #e8eaed;border-radius:4px;font-size:12px;padding:0 8px;background:#fff}
/* 지역 목록 = 고객 화면과 같은 직접 만든 목록(public/assets/freight-region.css), 이 화면 크기에 맞춤 */
.fr-calc-row .dd{flex:1}
.fr-calc-row .dd .dd-btn,.fr-calc-row .dd .dd-btn:hover{height:30px;padding:0 24px 0 8px;border-color:#e8eaed;border-radius:4px;font-size:12px;background-position:right 8px center}
.fr-calc-row .dd-list{max-height:242px}
.fr-calc-row .dd-list button{height:30px;font-size:12px;padding:0 8px}
.fr-calc-row input[type=number]{width:80px;border:1px solid #e8eaed;border-radius:4px;padding:4px 8px;font-size:12px;text-align:right}
.fr-ic{flex-shrink:0;width:30px;height:30px;display:flex;align-items:center;justify-content:center;border:1px solid #e8eaed;border-radius:4px;background:#fff;cursor:pointer;font-size:11px;padding:0}
.fr-qw{flex:1;position:relative;display:flex;min-width:0}
.fr-q{flex:1;min-width:0;height:30px;border:1px solid #e8eaed;border-radius:4px;padding:0 8px;font-size:12px}
.fr-sg{position:absolute;left:0;right:0;top:100%;z-index:5;list-style:none;margin:2px 0 0;padding:0;max-height:200px;overflow-y:auto;border:1px solid #e8eaed;border-radius:0;background:#fff}
.fr-sg[hidden]{display:none}
.fr-sg button{display:block;width:100%;text-align:left;padding:8px 12px;border:none;border-radius:0;background:none;font-size:12px;cursor:pointer}
.fr-sg button:hover{background:#f5f5f5}
.fr-btn{height:30px;padding:0 12px;border:1px solid #003580;border-radius:4px;background:#fff;color:#003580;font-size:12px;cursor:pointer}
.fr-btn.primary{background:#003580;color:#fff}
.fr-out{color:#555;line-height:1.6;white-space:pre-line;margin-bottom:8px}
.fr-base{display:flex;justify-content:space-between;align-items:baseline;font-size:13px;color:#333;margin:2px 0 8px}
.fr-base[hidden]{display:none}
.fr-base b{font-size:14px;color:#1a2035}
.fr-warn{display:flex;gap:8px;align-items:flex-start;margin:0 0 8px;line-height:1.5}
.fr-warn[hidden]{display:none}
.fr-warn svg{flex-shrink:0;margin-top:2px}
.fr-warn-t{color:#c2410c;font-size:12px}
.fr-warn-s{color:#666;font-size:11px}
.fr-sur-t{color:#666;margin:8px 0 8px}
.fr-seg{display:inline-flex;gap:4px;margin-bottom:8px}
.fr-seg button{border:none;background:none;border-radius:4px;padding:4px 12px;font-size:12px;color:#999;cursor:pointer}
.fr-seg button[aria-pressed=true]{background:#eef0f3;color:#1a2035;font-weight:600}
.fr-seg small{font-size:10px}
.fr-sur-row{display:flex;align-items:center;gap:8px;margin-bottom:8px}
.fr-sur-row input{flex:1;min-width:0;height:34px;border:1px solid #e0e0e0;border-radius:4px;padding:0 12px;font-size:13px;outline:none}
.fr-sur-row input:focus{border-color:#003580}
.fr-sur-row span{font-size:12px;color:#333;width:14px}
</style>

<!-- 상단 헤더 -->
<div style="display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap">
    <a href="/staff/index.php" style="font-size:13px;color:#888;text-decoration:none">← 목록</a>
    <div class="page-heading" style="margin:0">견적 #<?= $id ?></div>
    <?php
    $badgeClass = match($estimate['status']) {
        'REQUESTED' => 'badge-requested', 'WORKING' => 'badge-working',
        'SENT' => 'badge-sent', 'APPROVED' => 'badge-approved', default => 'badge-canceled'
    };
    ?>
    <span class="badge <?= $badgeClass ?>"><?= $statusLabels[$estimate['status']] ?? $estimate['status'] ?></span>
    <span style="font-size:12px;color:#aaa;margin-left:auto">접수: <?= $h(substr($estimate['created_at'], 0, 10)) ?></span>
</div>

<div class="est-layout">
<!-- 왼쪽: 내용 -->
<div>
    <!-- 구매품목 -->
    <div class="est-section">
        <div class="est-section-title">구매품목 목록</div>
        <div class="card" style="overflow-x:auto">
            <table class="item-table">
                <thead>
                    <tr>
                        <th>품명</th><th>규격</th><th>요청단가</th>
                        <th>수정단가</th><th>수량</th><th>파렛트</th><th>무게(kg)</th><th>소계</th>
                    </tr>
                </thead>
                <tbody id="item-tbody">
                <?php foreach ($items as $idx => $it): ?>
                    <?php
                    $reqPrice  = (int)$it['unit_price'];
                    $adjPrice  = $it['adjusted_price'] !== null ? (int)$it['adjusted_price'] : '';
                    $dispPrice = $it['adjusted_price'] !== null ? (int)$it['adjusted_price'] : $reqPrice;
                    $lineTotal = $dispPrice * (int)$it['quantity'];
                    ?>
                    <tr data-item-id="<?= (int)$it['id'] ?>">
                        <td style="font-weight:600;max-width:140px<?= (int)($it['product_active'] ?? 1) === 1 ? '' : ';color:#9aa0a6' ?>"><?= $h($it['product_name']) ?><?php if ((int)($it['product_active'] ?? 1) !== 1): ?><span style="display:block;font-size:11px;font-weight:400;color:#6b7280">지금은 없는 상품입니다</span><?php endif; ?></td>
                        <td style="font-size:11px;color:#666;max-width:100px"><?= $h($it['spec']) ?></td>
                        <td style="text-align:right;color:#888"><?= number_format($reqPrice) ?>원</td>
                        <td>
                            <?php if ($isEditable): ?>
                            <input type="number" class="price-input adj-price" name="adj_price[<?= $idx ?>]"
                                   value="<?= $adjPrice ?>" placeholder="<?= number_format($reqPrice) ?>"
                                   data-idx="<?= $idx ?>" min="0">
                            <?php else: ?>
                            <span style="font-size:12px;color:<?= $adjPrice !== '' ? '#003580' : '#aaa' ?>">
                                <?= $adjPrice !== '' ? number_format((int)$adjPrice).'원' : '-' ?>
                            </span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center"><?= (int)$it['quantity'] ?>개</td>
                        <td>
                            <?php if ($isEditable): ?>
                            <input type="number" class="num-input" name="pallet[<?= $idx ?>]"
                                   value="<?= (int)$it['pallet_cnt'] ?>" min="0" data-idx="<?= $idx ?>">
                            <?php else: ?>
                            <span style="font-size:12px"><?= (int)$it['pallet_cnt'] ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($isEditable): ?>
                            <input type="number" class="num-input" name="weight[<?= $idx ?>]"
                                   value="<?= (int)$it['weight_kg'] ?>" min="0" data-idx="<?= $idx ?>">
                            <?php else: ?>
                            <span style="font-size:12px"><?= number_format((int)$it['weight_kg']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="line-total" style="text-align:right;font-weight:600" data-idx="<?= $idx ?>">
                            <?= number_format($lineTotal) ?>원
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php pos_render_sections($estimate); // 발주서·송장(12-15, 표가 없으면 안 보임) ?>

    <!-- 배송 요청사항 -->
    <div class="est-section">
        <div class="est-section-title">요청 정보</div>
        <div class="card" style="padding:16px;display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <div>
                <div style="font-size:11px;color:#888;margin-bottom:3px">납품지</div>
                <div style="font-size:13px;font-weight:600"><?= $h($estimate['site_address'] ?? '-') ?></div>
            </div>
            <div>
                <div style="font-size:11px;color:#888;margin-bottom:3px">희망 납품일</div>
                <div style="font-size:13px;font-weight:600"><?php
                    // 희망 납품일: 견적 요청 화면은 requested_delivery_at(일시)에 저장(app/estimate.php). requested_date 는 옛 칸(읽기만)
                    $reqAt = (string) ($estimate['requested_delivery_at'] ?? '');
                    if ($reqAt !== '') {
                        $reqTs   = strtotime($reqAt);
                        $reqShow = $reqTs ? date(date('H:i', $reqTs) === '00:00' ? 'Y-m-d' : 'Y-m-d H:i', $reqTs) : $reqAt;
                    } else {
                        $reqShow = (string) ($estimate['requested_date'] ?? '') ?: '미정';
                    }
                    echo $h($reqShow);
                ?></div>
            </div>
            <?php if ($estimate['memo']): ?>
            <div style="grid-column:span 2">
                <div style="font-size:11px;color:#888;margin-bottom:3px">고객 메모</div>
                <div style="font-size:13px;background:#f8f9fb;padding:10px;border-radius:8px"><?= $h($estimate['memo']) ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 직원 메모 -->
    <div class="est-section">
        <div class="est-section-title">직원 메모 (내부용)</div>
        <textarea class="smemo" id="staff-memo" aria-label="직원 메모" maxlength="1000" placeholder="고객에게 보이지 않는 내부 메모입니다."><?= $h($estimate['staff_memo'] ?? '') ?></textarea>
        <div class="smemo-f"><button type="button" class="smemo-btn" onclick="saveMemo()">저장</button></div>
    </div>
</div>

<!-- 오른쪽: 패널 -->
<div class="side-panel">
    <!-- 고객 정보 -->
    <div class="info-box">
        <div class="info-box-title">고객 정보</div>
        <div class="info-row">
            <span class="info-label">고객명</span>
            <span class="info-value"><?= $h($estimate['customer_name']) ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">연락처</span>
            <span class="info-value"><?= $h($estimate['phone']) ?></span>
        </div>
        <?php if ($estimate['company_name']): ?>
        <div class="info-row">
            <span class="info-label">회사명</span>
            <span class="info-value"><?= $h($estimate['company_name']) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($estimate['email']): ?>
        <div class="info-row">
            <span class="info-label">이메일</span>
            <span class="info-value" style="font-size:11px"><?= $h($estimate['email']) ?></span>
        </div>
        <?php endif; ?>
    </div>

    <!-- 담당 직원 -->
    <div class="info-box">
        <div class="info-box-title">담당 직원</div>
        <div class="info-row">
            <span class="info-label">담당자</span>
            <span class="info-value"><?= $h($estimate['staff_name'] ?? '미배정') ?></span>
        </div>
    </div>

    <!-- 견적 금액 -->
    <div class="info-box">
        <div class="info-box-title">견적 금액</div>
        <?php if ($isEditable): ?>
        <div class="fee-field">
            <label>운임비</label>
            <input type="number" id="shipping-fee" value="<?= (int)($estimate['shipping_fee'] ?? 0) ?>" min="0">
        </div>
        <?php
        $frItems = [];
        foreach ($items as $it) { $frItems[] = (int) $it['product_id'] . ':' . max(1, min(99999, (int) $it['quantity'])); }
        $frGuess = freight_region_from_address((string) ($estimate['site_address'] ?? ''));
        ?>
        <div class="fr-calc" data-items="<?= $h(implode(',', $frItems)) ?>">
            <div class="fr-calc-t">운반비 계산 (기본 운반비 + 할증)</div>
            <div class="fr-calc-row"><span id="fr-dest-box" style="display:contents"></span></div>
            <div class="fr-calc-row"><button type="button" class="fr-btn" onclick="frStaffCalc()">기본 운반비 계산</button></div>
            <div class="fr-base" id="fr-base-row" hidden><span>기본 운반비</span><b id="fr-base-val"></b></div>
            <div class="fr-warn" id="fr-warn" hidden>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#c2410c" stroke-width="2" aria-hidden="true"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg>
                <div><div class="fr-warn-t">대체 거리 기준으로 계산되었습니다.</div><div class="fr-warn-s">견적 확정 전 실제 운임비를 확인해 주세요.</div></div>
            </div>
            <div class="fr-out" id="fr-staff-out">현장 지역을 고르고 기본 운반비를 계산하세요.</div>
            <div class="fr-sur-t">추가 할증</div>
            <div class="fr-seg" role="group" aria-label="할증 방식">
                <button type="button" id="fr-mode-pct" aria-pressed="false" onclick="frStaffMode('pct')">비율 <small>(%)</small></button>
                <button type="button" id="fr-mode-amt" aria-pressed="true" onclick="frStaffMode('amt')">금액 <small>(원)</small></button>
            </div>
            <div class="fr-sur-row"><input type="number" id="fr-sur" min="0" value="0" inputmode="numeric" aria-label="추가 할증" oninput="frStaffSum()"><span id="fr-sur-unit">원</span></div>
            <div class="fr-calc-row"><span id="fr-staff-sum" style="flex:1">-</span><button type="button" class="fr-btn primary" onclick="frStaffApply()">운임비에 넣기</button></div>
        </div>
        <div class="fee-field">
            <label>할인금액</label>
            <input type="number" id="discount-amt" value="<?= (int)($estimate['discount_amt'] ?? 0) ?>" min="0">
        </div>
        <?php else: ?>
        <div class="total-row">
            <span style="color:#888">운임비</span>
            <span><?= number_format((int)($estimate['shipping_fee'] ?? 0)) ?>원</span>
        </div>
        <div class="total-row">
            <span style="color:#888">할인금액</span>
            <span style="color:#c62828">-<?= number_format((int)($estimate['discount_amt'] ?? 0)) ?>원</span>
        </div>
        <?php endif; ?>
        <div class="total-row" style="padding-top:8px;border-top:1px solid #e8eaed;margin-top:4px">
            <span style="color:#888">상품 소계</span>
            <span id="subtotal-display"><?= number_format($subtotal) ?>원</span>
        </div>
        <div class="total-row grand">
            <span>합계</span>
            <span id="total-display"><?= number_format($total) ?>원</span>
        </div>
    </div>

    <?php if ($payInfo): $pa = $payInfo['amount']; $praw = $payLatest['raw'] ?? []; ?>
    <!-- 고객 결제 -->
    <div class="info-box">
        <div class="info-box-title">고객 결제<?= payment_config()['mode'] === 'test' ? ' (테스트)' : '' ?></div>
        <div class="total-row"><span style="color:#888">회원 구분</span><span><?= in_array($payInfo['owner_role'], ['corporate','staff','admin'], true) ? '기업회원' : '개인회원' ?></span></div>
        <?php if ($payLatest): ?>
        <div class="total-row">
            <span style="color:#888">결제 상태</span>
            <span><?php
                $ps = ($praw['status'] ?? '');
                echo $h($payLatest['order_status'] === 'CANCELED' || $payLatest['payment_status'] === 'CANCELED' ? '취소'
                    : ($payLatest['payment_status'] === 'DONE' ? '결제 완료'
                    : ($ps === 'VIRTUAL_ACCOUNT_ISSUED' ? '입금 대기' : '결제 진행 전')));
            ?></span>
        </div>
        <?php if (payment_method_label($praw) !== ''): ?><div class="total-row"><span style="color:#888">결제 수단</span><span><?= $h(payment_method_label($praw)) ?></span></div><?php endif; ?>
        <div class="total-row"><span style="color:#888">결제 번호</span><span style="font-size:11px;font-family:monospace"><?= $h($payLatest['payment_id']) ?></span></div>
        <?php endif; ?>
        <div class="total-row" style="padding-top:8px;border-top:1px solid #e8eaed;margin-top:4px"><span style="color:#888">상품 금액</span><span><?= number_format($pa['goods']) ?>원</span></div>
        <div class="total-row"><span style="color:#888">부가세</span><span><?= number_format($pa['vat']) ?>원</span></div>
        <div class="total-row grand"><span>결제 금액</span><span><?= $pa['ok'] ? number_format($pa['final']) . '원' : '가격 문의 품목 있음' ?></span></div>
        <?php if ($isAdmin && $payLatest && $payLatest['order_status'] !== 'CANCELED' && ($payLatest['payment_status'] === 'DONE' || ($praw['status'] ?? '') === 'VIRTUAL_ACCOUNT_ISSUED')): ?>
        <button class="btn btn-secondary" style="width:100%;height:36px;margin-top:8px" onclick="cancelPayment('<?= $h($payLatest['payment_id']) ?>')">결제 취소</button>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- 액션 버튼 -->
    <div class="info-box" style="padding:14px">
        <?php if ($isEditable): ?>
        <div class="action-bar" style="flex-direction:column">
            <button class="btn btn-secondary" style="width:100%;height:36px" onclick="saveEstimate()">저장</button>
            <button class="btn btn-primary" style="width:100%;height:36px;margin-top:6px" onclick="sendEstimate()">견적서 발송</button>
        </div>
        <?php elseif ($estimate['status'] === 'SENT'): ?>
        <div class="action-bar" style="flex-direction:column">
            <button class="btn btn-success" style="width:100%;height:36px" onclick="changeStatus('approve')">완료 처리</button>
            <button class="btn btn-secondary" style="width:100%;height:36px;margin-top:6px" onclick="changeStatus('cancel')">취소</button>
        </div>
        <?php else: ?>
        <div style="font-size:12px;color:#aaa;text-align:center">이 견적은 수정할 수 없습니다.</div>
        <?php endif; ?>
    </div>
</div>
</div><!-- /.est-layout -->

<link rel="stylesheet" href="/assets/freight-region.css?v=20261209b">
<script src="/assets/freight-region.js?v=20261209"></script>
<script>
// 운반비 자동 계산(견적 요청 화면과 같은 계산, /api/freight-cart.php) + 담당자 할증 → 운임비 칸. 저장은 기존 '저장' 버튼
(function () {
    const box = document.getElementById('fr-dest-box');
    if (!box) return;
    let base = null;
    const dest = FreightRegion(box, { data: <?= json_encode(freight_region_js_data(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
        cls: { sel: '', ic: 'fr-ic', qw: 'fr-qw', q: 'fr-q', sg: 'fr-sg' }, name: '현장 지역',
        value: <?= json_encode($frGuess ?? '', JSON_UNESCAPED_UNICODE) ?>, onChange: () => { base = null; frStaffSum(); } });
    const out = document.getElementById('fr-staff-out');
    window.frStaffCalc = async function () {
        const k = dest.get();
        if (!k) { out.textContent = '현장 지역을 골라 주세요.'; return; }
        out.textContent = '계산 중…'; base = null; frStaffSum();
        document.getElementById('fr-base-row').hidden = true; document.getElementById('fr-warn').hidden = true;
        const items = document.querySelector('.fr-calc').dataset.items;
        try {
            const d = await (await fetch('/api/freight-cart.php?dest=' + encodeURIComponent(k) + '&items=' + encodeURIComponent(items))).json();
            if (!d.ok) { out.textContent = d.error || '계산하지 못했습니다.'; return; }
            if (d.status === 'ok') {
                base = parseInt(d.freight) || 0;
                document.getElementById('fr-base-val').textContent = base.toLocaleString() + '원';
                document.getElementById('fr-base-row').hidden = false;
                document.getElementById('fr-warn').hidden = d.source !== 'table';
                out.textContent = '경기 → ' + d.dest + ' 약 ' + Math.round(d.km) + 'km\n' + d.trucks
                    + (d.missing > 0 ? '\n중량 정보 없는 품목 ' + d.missing + '개는 빠짐' : '');
            } else if (d.status === 'negotiate') { out.textContent = d.msg || '자동 계산 대상이 아닙니다.'; }
            else { out.textContent = '중량 정보가 있는 품목이 없어 계산할 수 없습니다.'; }
        } catch (e) { out.textContent = '계산하지 못했습니다.'; }
        frStaffSum();
    };
    let mode = 'amt';
    window.frStaffMode = function (m) {
        mode = m;
        document.getElementById('fr-mode-pct').setAttribute('aria-pressed', String(m === 'pct'));
        document.getElementById('fr-mode-amt').setAttribute('aria-pressed', String(m === 'amt'));
        const inp = document.getElementById('fr-sur');
        inp.value = '0'; inp.max = m === 'pct' ? '100' : ''; inp.step = m === 'pct' ? '1' : '1000';
        document.getElementById('fr-sur-unit').textContent = m === 'pct' ? '%' : '원';
        frStaffSum();
    };
    window.frStaffSum = function () {
        const el = document.getElementById('fr-staff-sum');
        if (base === null) { el.textContent = '-'; return null; }
        const v = Math.max(0, parseFloat(document.getElementById('fr-sur').value) || 0);
        const add = mode === 'pct' ? Math.round(base * Math.min(v, 100) / 100) : Math.round(v);
        const sum = base + add;
        el.textContent = '합계 ' + sum.toLocaleString() + '원' + (add > 0 ? ' (할증 ' + add.toLocaleString() + '원 포함)' : '');
        return sum;
    };
    window.frStaffApply = function () {
        const sum = frStaffSum();
        if (sum === null) { out.textContent = '먼저 기본 운반비를 계산하세요.'; return; }
        const f = document.getElementById('shipping-fee');
        f.value = String(sum);
        f.dispatchEvent(new Event('input', { bubbles: true }));
    };
})();
</script>
<script>
const ESTIMATE_ID = <?= $id ?>;

// 品목 데이터 수집
function collectItems() {
    const rows = document.querySelectorAll('#item-tbody tr[data-item-id]');
    return Array.from(rows).map(row => {
        const id      = parseInt(row.dataset.itemId);
        const adjInp  = row.querySelector('.adj-price');
        const palInp  = row.querySelector('input[name^="pallet"]');
        const wgtInp  = row.querySelector('input[name^="weight"]');
        return {
            id,
            adjusted_price: adjInp  ? (adjInp.value  !== '' ? adjInp.value  : null) : null,
            pallet_cnt:     palInp  ? parseInt(palInp.value)  || 0 : 0,
            weight_kg:      wgtInp  ? parseInt(wgtInp.value)  || 0 : 0,
        };
    });
}

async function saveEstimate() {
    const body = {
        id:           ESTIMATE_ID,
        action:       'save',
        staff_memo:   document.getElementById('staff-memo')?.value || '',
        shipping_fee: parseInt(document.getElementById('shipping-fee')?.value) || 0,
        discount_amt: parseInt(document.getElementById('discount-amt')?.value) || 0,
        items:        collectItems(),
    };
    const res = await fetch('/api/staff/estimates.php', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify(body),
    });
    // 오류는 200 + ok:false + error 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
    const data = await res.json().catch(() => null);
    if (data && data.ok) {
        showToast('저장되었습니다.');
        recalcTotal();
        return true;
    }
    alert('저장 실패: ' + ((data && data.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
    return false;
}

// 직원 메모만 저장(견적 상태와 관계없이 — 12-14 시안)
async function saveMemo() {
    const res = await fetch('/api/staff/po-shipment.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'memo', estimate_id: ESTIMATE_ID, memo: document.getElementById('staff-memo').value }),
    });
    const data = await res.json().catch(() => null);
    if (data && data.ok) { showToast('저장되었습니다.'); return; }
    alert('저장 실패: ' + ((data && data.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
}

async function sendEstimate() {
    if (!confirm('견적서를 발송 처리하시겠습니까?\n발송 후에는 수정이 불가합니다.')) return;
    if (!(await saveEstimate())) return;   // 저장이 안 되면 발송하지 않음(수정 단가·운임·할인이 빠진 채 발송 방지)
    const res = await fetch('/api/staff/estimates.php', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ id: ESTIMATE_ID, action: 'send' }),
    });
    // 오류는 200 + ok:false + error 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
    const data = await res.json().catch(() => null);
    if (data && data.ok) {
        showToast('견적서가 발송 처리되었습니다.');
        setTimeout(() => location.href = '/staff/index.php?tab=SENT', 1000);
    } else {
        alert('오류: ' + ((data && data.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
    }
}

async function changeStatus(action) {
    const labels = { approve: '완료 처리', cancel: '취소 처리' };
    if (!confirm(`${labels[action] || action}하시겠습니까?`)) return;
    const res = await fetch('/api/staff/estimates.php', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ id: ESTIMATE_ID, action }),
    });
    // 오류는 200 + ok:false + error 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
    const data = await res.json().catch(() => null);
    if (data && data.ok) {
        showToast('처리되었습니다.');
        setTimeout(() => location.reload(), 800);
    } else {
        alert('오류: ' + ((data && data.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.'));
    }
}

// 관리자 결제 취소(전액) — 사유 필수, 기록은 서버 로그(app/logs/payment.log)
async function cancelPayment(paymentId) {
    const reason = prompt('결제 취소 사유를 입력하세요. (고객에게 전액 환불됩니다)');
    if (reason === null) return;
    if (!reason.trim()) { alert('취소 사유를 입력하세요.'); return; }
    const res = await fetch('/api/staff/payment-cancel.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ paymentId, reason: reason.trim() }),
    });
    const data = await res.json().catch(() => null);
    if (data && data.ok) { showToast('결제를 취소했습니다.'); setTimeout(() => location.reload(), 800); }
    else { alert('오류: ' + ((data && data.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.')); }
}

// 합계 재계산
function recalcTotal() {
    const rows = document.querySelectorAll('#item-tbody tr[data-item-id]');
    let subtotal = 0;
    rows.forEach(row => {
        const adjInp = row.querySelector('.adj-price');
        const qty    = parseInt(row.querySelector('td:nth-child(5)')?.textContent) || 0;
        // 원래 단가(요청단가)
        const reqText = row.querySelector('td:nth-child(3)')?.textContent.replace(/[^0-9]/g,'') || '0';
        const price   = adjInp && adjInp.value !== '' ? parseInt(adjInp.value)||0 : parseInt(reqText)||0;
        subtotal += price * qty;
        const lnEl = row.querySelector('.line-total');
        if (lnEl) lnEl.textContent = (price * qty).toLocaleString() + '원';
    });
    const sf = parseInt(document.getElementById('shipping-fee')?.value) || 0;
    const da = parseInt(document.getElementById('discount-amt')?.value) || 0;
    const total = subtotal + sf - da;
    const sub = document.getElementById('subtotal-display');
    const tot = document.getElementById('total-display');
    if (sub) sub.textContent = subtotal.toLocaleString() + '원';
    if (tot) tot.textContent = total.toLocaleString() + '원';
}

// 실시간 합계 재계산
document.querySelectorAll('.adj-price, #shipping-fee, #discount-amt').forEach(el => {
    el.addEventListener('input', recalcTotal);
});

function showToast(msg) {
    const t = document.createElement('div');
    t.textContent = msg;
    t.style.cssText = 'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:#1a2035;color:#fff;padding:10px 20px;border-radius:8px;font-size:13px;z-index:9999;pointer-events:none;opacity:1;transition:opacity .4s';
    document.body.appendChild(t);
    setTimeout(() => { t.style.opacity = '0'; setTimeout(() => t.remove(), 400); }, 2000);
}
</script>

<?php render_staff_footer(); ?>
