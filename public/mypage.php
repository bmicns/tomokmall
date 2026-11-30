<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/layout.php';
require_once __DIR__ . '/../app/cart.php';   // estimate_display_totals — 이전주문 금액(회원 할인가)
require_once __DIR__ . '/../app/privacy.php'; // 탈퇴 사유 목록(PRIVACY_WITHDRAW_REASONS)

if (!is_logged_in()) {
    redirect('/login.php?redirect=' . urlencode('/mypage.php'));
}

$user   = current_user();
$uid    = (int) $user['id'];
$pdo    = db();
$isCorp = in_array($user['role'], ['corporate', 'staff', 'admin'], true);

$sLabels = ['REQUESTED'=>'접수됨','WORKING'=>'작성중','SENT'=>'발송됨','APPROVED'=>'완료','CANCELED'=>'취소','DELIVERED'=>'납품완료'];
$sBadges = ['REQUESTED'=>'badge-req','WORKING'=>'badge-wip','SENT'=>'badge-sent','APPROVED'=>'badge-done','CANCELED'=>'badge-off','DELIVERED'=>'badge-done'];

// 이전주문 목록
$orders = [];
try {
    $st = $pdo->prepare(
        "SELECT e.id, e.status, e.created_at,
                COUNT(ei.id) AS item_cnt,
                COALESCE(SUM(ei.quantity * ei.unit_price), 0) AS total_amount
         FROM estimates e
         LEFT JOIN estimate_items ei ON ei.estimate_id = e.id
         WHERE e.user_id = :uid
         GROUP BY e.id, e.status, e.created_at
         ORDER BY e.id DESC LIMIT 50"
    );
    $st->execute(['uid' => $uid]);
    $orders = $st->fetchAll();
    // 회원 화면 금액: 회원 등급별 할인가 합계(표시 전용 — 저장 단가·관리자 화면은 원래대로)
    $dispTotals = estimate_display_totals(array_column($orders, 'id'));
    foreach ($orders as $i => $row) {
        if (isset($dispTotals[(int) $row['id']])) { $orders[$i]['total_amount'] = $dispTotals[(int) $row['id']]; }
    }
} catch (\Throwable $e) { $orders = []; }

// 회원 탈퇴 메뉴: 개인·기업회원만(직원·관리자는 관리자에게 계정 정리 요청 — app/privacy.php)
$canWithdraw   = in_array($user['role'], PRIVACY_WITHDRAW_ROLES, true);
$wdActiveCount = 0;   // 진행 중 견적 — 있으면 탈퇴 화면 대신 안내만(탈퇴 API 도 같은 조건으로 막음)
if ($canWithdraw) {
    try { $wdActiveCount = privacy_active_estimate_count($uid); } catch (\Throwable $e) { $wdActiveCount = 0; }
}

$mpTabKeys = ['info', 'orders', 'favorites', 'sites'];
if ($canWithdraw) { $mpTabKeys[] = 'withdraw'; }
$activeTab = (string) ($_GET['tab'] ?? 'info');
if (!in_array($activeTab, $mpTabKeys, true)) { $activeTab = 'info'; }

render_header('마이페이지');
?>

<div class="mp-wrap mp-side-layout">
    <?php
    // 마이페이지 2안(왼쪽 세로 메뉴, 사용자 결정 2026-11-30 — 디자인 '마이페이지(After) 2안'):
    // 메뉴 [키, 이름]. 회원 탈퇴는 구분선 아래 따로(개인·기업회원만)
    $mpMenu = [
        ['info',      '정보수정'],
        ['orders',    '이전주문'],
        ['favorites', '자주찾는 품목'],
        ['sites',     '현장관리'],
    ];
    if ($canWithdraw) { $mpMenu[] = ['withdraw', '회원 탈퇴']; }
    ?>
    <nav class="mp-side" aria-label="마이페이지 메뉴">
        <div class="mp-side-title">마이페이지</div>
        <div class="mp-side-list">
            <?php foreach ($mpMenu as [$tk, $tl]): $on = $activeTab === $tk; ?>
            <?php if ($tk === 'withdraw'): ?><div class="mp-side-gap" aria-hidden="true"></div><?php endif; ?>
            <button type="button" class="mp-tab mp-side-btn<?= $on ? ' active' : '' ?>" data-tab="<?= $tk ?>"<?= $on ? ' aria-current="page"' : '' ?> onclick="switchTab('<?= $tk ?>')"><?= $tl ?></button>
            <?php endforeach; ?>
        </div>
    </nav>

    <div class="mp-main">
    <!-- ① 정보수정 -->
    <div id="tab-info" class="mp-tab-content" style="<?= $activeTab!=='info'?'display:none':'' ?>">
        <h1 class="mp-ptitle">정보수정</h1>
        <div class="info-form">
            <div class="info-field">
                <label class="info-label" for="p-role">회원 구분</label>
                <input id="p-role" class="info-input info-input-ro" type="text" value="<?= e(['customer' => '개인회원', 'corporate' => '기업회원', 'staff' => '직원', 'admin' => '관리자'][$user['role']] ?? $user['role']) ?>" readonly>
            </div>
            <div class="info-field">
                <label class="info-label">이름 / 담당자명</label>
                <input id="p-name" class="info-input" type="text" value="<?= e($user['name']) ?>" maxlength="80">
            </div>
            <div class="info-field">
                <label class="info-label">회사명</label>
                <input id="p-company" class="info-input" type="text" value="<?= e($user['company_name'] ?? '') ?>" maxlength="120">
            </div>
            <div class="info-field">
                <label class="info-label" for="p-phone">전화번호</label>
                <input id="p-phone" class="info-input" type="tel" value="" maxlength="40" placeholder="예: 010-1234-5678" autocomplete="tel" aria-describedby="p-phone-hint">
                <p class="info-hint" id="p-phone-hint">견적·주문 때 연락처 정보로 사용됩니다.</p>
            </div>
            <div class="info-field">
                <label class="info-label">주소</label>
                <div style="display:flex;gap:6px">
                    <input id="p-zip" class="info-input" type="text" placeholder="우편번호" style="flex:0 0 120px" readonly>
                    <button type="button" onclick="openDaumPost('mypage')" style="padding:0 14px;background:var(--color-primary);color:#fff;border:none;font-size:12px;font-weight:600;cursor:pointer;white-space:nowrap;font-family:var(--font)">주소 찾기</button>
                </div>
            </div>
            <div class="info-field">
                <input id="p-addr" class="info-input" type="text" placeholder="기본주소" readonly>
            </div>
            <div class="info-field">
                <input id="p-addr-detail" class="info-input" type="text" placeholder="상세주소 (동/호수 등)" maxlength="255" aria-describedby="p-addr-hint">
                <p class="info-hint" id="p-addr-hint">견적·주문 때 배송지 정보로 사용됩니다.</p>
            </div>
            <div class="info-field">
                <label class="info-label">이메일 (변경 불가)</label>
                <input class="info-input" type="email" value="<?= e($user['email']) ?>" disabled style="background:#f5f5f5;color:#999">
            </div>
            <p class="info-msg" id="info-msg"></p>
            <div><button class="info-btn" id="info-btn" onclick="saveProfile()">저장하기</button></div>

            <hr class="info-divider">
            <div class="info-section-title">비밀번호 변경</div>
            <div class="info-field">
                <label class="info-label">현재 비밀번호</label>
                <input id="p-cur-pw" class="info-input" type="password" placeholder="현재 비밀번호">
            </div>
            <div class="info-field">
                <label class="info-label">새 비밀번호 (8자 이상)</label>
                <input id="p-new-pw" class="info-input" type="password" placeholder="새 비밀번호">
            </div>
            <div class="info-field">
                <label class="info-label">새 비밀번호 확인</label>
                <input id="p-new-pw2" class="info-input" type="password" placeholder="새 비밀번호 재입력">
            </div>
            <p class="info-msg" id="pw-msg"></p>
            <div><button class="info-btn" id="pw-btn" onclick="changePw()">비밀번호 변경</button></div>

        </div>
    </div>

    <!-- ② 이전주문 -->
    <div id="tab-orders" class="mp-tab-content" style="<?= $activeTab!=='orders'?'display:none':'' ?>">
        <h1 class="mp-ptitle">이전주문</h1>
        <?php if ($orders): ?>
        <div class="ord-list">
        <?php foreach ($orders as $o):
            $badge = $sBadges[$o['status']] ?? 'badge-off';
            $label = $sLabels[$o['status']] ?? $o['status'];
            $total = (int)$o['total_amount'];
        ?>
        <div class="ord-card">
            <div class="ord-id">#<?= str_pad((string)$o['id'],5,'0',STR_PAD_LEFT) ?></div>
            <div class="ord-info">
                <div class="ord-date"><?= e(substr($o['created_at'],0,10)) ?> 접수</div>
                <div class="ord-meta">품목 <?= (int)$o['item_cnt'] ?>종</div>
            </div>
            <div class="ord-amount"><?= $total>0 ? number_format($total).'원' : '담당자 문의' ?></div>
            <div><span class="<?= $badge ?>"><?= $label ?></span></div>
            <?php if ($isCorp): ?>
            <button class="ord-reorder-btn" onclick="reorder(<?= (int)$o['id'] ?>)">재주문</button>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="mp-empty">접수된 주문이 없습니다.</div>
        <?php endif; ?>
    </div>

    <!-- ④ 현장관리 -->
    <div id="tab-sites" class="mp-tab-content" style="<?= $activeTab!=='sites'?'display:none':'' ?>">
        <h1 class="mp-ptitle">현장관리</h1>
        <div class="site-toolbar">
            <button class="site-add-btn" onclick="openSiteForm()">+ 현장 추가</button>
        </div>
        <div id="site-list-wrap"><div class="mp-empty">불러오는 중...</div></div>

        <!-- 현장 추가/수정 폼 -->
        <div id="site-form-wrap" style="display:none">
            <div class="site-form-overlay" onclick="closeSiteForm()"></div>
            <div class="site-form-box">
                <div class="site-form-title" id="site-form-title">현장 추가</div>
                <input type="hidden" id="sf-id" value="">
                <div class="info-field">
                    <label class="info-label">현장명 *</label>
                    <input id="sf-name" class="info-input" type="text" placeholder="예: 00아파트 현장" maxlength="120">
                </div>
                <div class="info-field">
                    <label class="info-label">주소</label>
                    <input id="sf-address" class="info-input" type="text" placeholder="시공 주소 (선택)">
                </div>
                <div class="info-field">
                    <label class="info-label">메모</label>
                    <textarea id="sf-memo" class="info-input" rows="3" placeholder="현장 메모 (선택)" style="resize:vertical;padding:10px 12px"></textarea>
                </div>
                <p class="info-msg" id="sf-msg"></p>
                <div style="display:flex;gap:8px;margin-top:16px">
                    <button class="info-btn" id="sf-btn" onclick="saveSite()">저장</button>
                    <button class="info-btn" onclick="closeSiteForm()" style="background:var(--color-surface);color:var(--color-text-primary);border:1px solid var(--color-border)">취소</button>
                </div>
            </div>
        </div>

        <!-- 현장 상세 (연결된 견적 목록) -->
        <div id="site-detail-wrap" style="display:none">
            <div class="site-detail-header">
                <button class="site-back-btn" onclick="closeSiteDetail()">← 목록으로</button>
                <span id="site-detail-name" class="site-detail-title"></span>
            </div>
            <div id="site-detail-orders"><div class="mp-empty">불러오는 중...</div></div>
            <div style="margin-top:16px">
                <div class="info-label" style="margin-bottom:8px">이전 주문을 현장에 연결</div>
                <div id="site-link-list"></div>
            </div>
        </div>
    </div>

    <!-- ③ 자주찾는 품목 -->
    <div id="tab-favorites" class="mp-tab-content" style="<?= $activeTab!=='favorites'?'display:none':'' ?>">
        <h1 class="mp-ptitle">자주찾는 품목</h1>
        <?php // 관심상품: 로그인 회원 공통(개인·기업). 즉시견적은 기업회원 전용 기능이라 링크만 기업회원에게 노출 ?>
        <div class="fav-head">
            <h2 class="fav-title">관심상품</h2>
            <span class="fav-total">총 <strong id="fav-total">0</strong>개</span>
        </div>
        <div id="fav-list-wrap"><div class="mp-empty">불러오는 중...</div></div>
        <?php if ($isCorp): ?>
        <a href="/estimate-quick.php" class="btn-to-quick">즉시견적 바로가기 →</a>
        <?php endif; ?>
    </div>

    <?php if ($canWithdraw): ?>
    <!-- ⑤ 회원 탈퇴(A안 — 계정 잠금 + 개인정보 지우기, 사용자 결정 2026-11-26, app/privacy.php · 화면 = 마이페이지 2안) -->
    <div id="tab-withdraw" class="mp-tab-content" style="<?= $activeTab!=='withdraw'?'display:none':'' ?>">
        <h1 class="mp-ptitle">회원 탈퇴</h1>
        <div id="wd-done" class="wd-done" hidden>
            <div class="wd-done-ico" aria-hidden="true"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5 9-10"/></svg></div>
            <div class="wd-done-title" role="status">회원 탈퇴가 완료되었습니다</div>
            <div class="wd-done-sub">그동안 토목몰을 이용해 주셔서 감사합니다.</div>
            <a href="/" class="wd-big-btn wd-home-btn">첫 화면으로</a>
        </div>
        <?php if ($wdActiveCount > 0): ?>
        <div class="wd-blocked" role="alert">
            <div class="wd-blocked-head"><svg width="19" height="19" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 10V7a5 5 0 0 1 10 0v3h1a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V11a1 1 0 0 1 1-1h1zm2 0h6V7a3 3 0 0 0-6 0v3z"/></svg>지금은 탈퇴할 수 없습니다</div>
            <div class="wd-blocked-body">
                <b>진행 중인 견적이 <?= (int) $wdActiveCount ?>건 있습니다.</b><br>
                납품이 끝난 뒤 다시 시도하시거나 고객센터로 문의해 주세요.
                <div><a href="/my-estimates.php" class="wd-blocked-link">견적 보기</a></div>
            </div>
        </div>
        <?php else: ?>
        <div id="wd-form">
            <h2 class="wd-h2">탈퇴 정보 입력</h2>
            <div class="wd-table">
                <div class="wd-row">
                    <div class="wd-th">아이디(이메일)</div>
                    <div class="wd-td wd-td-muted"><?= e($user['email']) ?></div>
                </div>
                <div class="wd-row">
                    <label class="wd-th" for="wd-pw">비밀번호 <span class="wd-star" aria-hidden="true">*</span></label>
                    <div class="wd-td"><input id="wd-pw" class="wd-field" type="password" autocomplete="current-password" maxlength="100" required oninput="syncWithdrawBtn()"></div>
                </div>
                <div class="wd-row">
                    <div class="wd-th" id="wd-reason-lbl">탈퇴 사유 <span class="wd-opt-tag">(선택)</span></div>
                    <div class="wd-td wd-reasons" role="radiogroup" aria-labelledby="wd-reason-lbl">
                        <?php foreach (PRIVACY_WITHDRAW_REASONS as $wdCode => $wdLabel): ?>
                        <label class="wd-opt"><input type="radio" name="wd-reason" value="<?= (int) $wdCode ?>" onchange="syncWithdrawMemo()"><?= e($wdLabel) ?></label>
                        <?php endforeach; ?>
                        <!-- '기타'를 고를 때만 남기실 말씀 칸(사용자 결정 2026-11-30) -->
                        <div class="wd-memo-box" id="wd-memo-box" hidden>
                            <textarea id="wd-memo" class="wd-memo" maxlength="<?= PRIVACY_WITHDRAW_MEMO_MAX ?>" aria-label="남기실 말씀" placeholder="탈퇴 사유를 적어 주세요. (<?= PRIVACY_WITHDRAW_MEMO_MAX ?>자 이내)" oninput="syncWithdrawMemo()"></textarea>
                            <div class="wd-memo-count" aria-hidden="true"><span id="wd-memo-len">0</span>/<?= PRIVACY_WITHDRAW_MEMO_MAX ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <h2 class="wd-h2 wd-h2-notice">탈퇴 안내</h2>
            <div class="wd-notice">
                <ul>
                    <li>탈퇴하면 이름·연락처·주소 등 회원 정보와 이전 상담, 현장, 관심상품이 바로 지워지며 되돌릴 수 없습니다.</li>
                    <li>주문 기록은 전자상거래법에 따라 5년 동안 따로 보관한 뒤 지웁니다.</li>
                    <li>진행 중인 견적·납품이 있으면 끝난 뒤에 탈퇴할 수 있습니다.</li>
                </ul>
            </div>
            <label class="wd-agree"><input type="checkbox" id="wd-agree" onchange="syncWithdrawBtn()"><span>위 안내 사항을 모두 확인했으며, 회원 탈퇴에 동의합니다. <span class="wd-req">(필수)</span></span></label>
            <p class="info-msg wd-msg" id="wd-msg" role="alert"></p>
            <div class="wd-actions"><button type="button" class="wd-big-btn wd-submit is-off" id="wd-btn" aria-disabled="true" onclick="withdrawAccount()">탈퇴하기</button></div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    </div>
</div>

<script>
const MP_ORDERS = <?= json_encode(array_map(function($o) {
    return ['id' => (int)$o['id'], 'created_at' => $o['created_at'], 'item_cnt' => (int)$o['item_cnt']];
}, $orders), JSON_UNESCAPED_UNICODE) ?>;
const MP_INIT = {activeTab: '<?= e($activeTab) ?>', isCorp: <?= $isCorp ? 'true' : 'false' ?>};
</script>
<?php $mpJsV = @filemtime(__DIR__ . '/assets/mypage.js') ?: 1; // 캐시버스팅(탈퇴 버튼 등 새 함수가 예전 캐시로 깨지지 않게) ?>
<script src="/assets/mypage.js?v=<?= (int) $mpJsV ?>"></script>
<?php render_footer(); ?>
