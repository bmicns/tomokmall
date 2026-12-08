<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/layout.php';
require_once __DIR__ . '/../app/cart.php';   // estimate_display_totals — 이전주문 금액(회원 할인가)
require_once __DIR__ . '/../app/privacy.php'; // 탈퇴 사유 목록(PRIVACY_WITHDRAW_REASONS)
require_once __DIR__ . '/../app/estimate_expire.php';  // 발송 7일 지난 견적 → 기간 만료
estimate_expire_sent();

if (!is_logged_in()) {
    redirect('/login.php?redirect=' . urlencode('/mypage.php'));
}

$user   = current_user();
$uid    = (int) $user['id'];
$pdo    = db();
$isCorp = in_array($user['role'], ['corporate', 'staff', 'admin'], true);

$sLabels = ['REQUESTED'=>'접수됨','WORKING'=>'작성중','SENT'=>'견적 도착','APPROVED'=>'완료','EXPIRED'=>'기간 만료','CANCELED'=>'취소','DELIVERED'=>'납품완료'];
$sBadges = ['REQUESTED'=>'badge-req','WORKING'=>'badge-wip','SENT'=>'badge-sent','APPROVED'=>'badge-done','EXPIRED'=>'badge-off','CANCELED'=>'badge-off','DELIVERED'=>'badge-done'];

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
                <input id="p-role" class="info-input info-input-ro" type="text" value="<?= e(['customer' => '개인회원', 'corporate' => '기업회원', 'staff' => '직원', 'admin' => '관리자'][$user['role']] ?? $user['role']) ?>" disabled>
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
        <?php // 카드 전체 = 견적 상세(결제) 링크 — '요청된 견적' 목록(my-estimates.php)과 같은 방식, 호버 테두리 없음(12-03) ?>
        <a class="ord-card" href="/my-estimate.php?id=<?= (int)$o['id'] ?>">
            <div class="ord-id">#<?= (int)$o['id'] ?></div>
            <div class="ord-info">
                <div class="ord-date"><?= e(substr($o['created_at'],0,10)) ?> 접수</div>
                <div class="ord-meta">품목 <?= (int)$o['item_cnt'] ?>종</div>
            </div>
            <div class="ord-amount"><?= $total>0 ? number_format($total).'원' : '담당자 문의' ?></div>
            <div><span class="<?= $badge ?>"><?= $label ?></span></div>
        </a>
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
        <?php // 관심상품(제목은 위 '자주찾는 품목' 하나만 — 11-30): 로그인 회원 공통(개인·기업). '즉시견적 바로가기' 버튼은 12-03 제거 ?>
        <div class="fav-head">
            <span class="fav-total">총 <strong id="fav-total">0</strong>개</span>
        </div>
        <div id="fav-list-wrap"><div class="mp-empty">불러오는 중...</div></div>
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
            <div class="wd-blocked-ico" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1"/><path d="M9 10h.01M12 10h3M9 14h.01M12 14h3M9 18h.01M12 18h3"/></svg></div>
            <h2 class="wd-blocked-title">진행 중인 견적을 확인해 주세요</h2>
            <p class="wd-blocked-desc">현재 진행 중인 견적이 <b><?= (int) $wdActiveCount ?>건</b> 있습니다.</p>
            <p class="wd-blocked-desc">진행 중인 견적이 취소되거나 거래가 완료되면 회원 탈퇴가 가능합니다.</p>
            <a href="/my-estimates.php" class="wd-blocked-link">진행 중인 견적 보기<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></a>
            <div class="wd-help">
                <div class="wd-help-head"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#004EA1" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 13a8 8 0 0 1 16 0"/><rect x="3" y="13" width="4" height="6" rx="1.5"/><rect x="17" y="13" width="4" height="6" rx="1.5"/><path d="M19 19c0 1.5-2 2.5-5 2.5"/></svg>회원 탈퇴에 도움이 필요하신가요?</div>
                <p class="wd-help-desc">견적 취소 또는 회원 탈퇴와 관련하여 궁금한 사항은 카카오톡 채널을 통해 문의해 주세요.</p>
                <button type="button" class="wd-help-btn" onclick="wdKakao(this)"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M12 4c-4.7 0-8.5 3-8.5 6.8 0 2.3 1.4 4.3 3.6 5.5L6.5 20l4.1-2.3c.5.1.9.1 1.4.1 4.7 0 8.5-3 8.5-6.9S16.7 4 12 4z"/></svg>카카오톡 채널 1:1 상담하기</button>
                <p class="wd-help-hours">상담 가능 시간 평일 09:00 ~ 18:00</p>
            </div>
        </div>
        <script>
        // 카카오톡 채널 1:1 상담 — 상담 시간 판단·시간 외 안내 창은 consult-request.js(로그인 계정에 로드), 없으면 채팅 창만 연다
        function wdKakao(btn) {
            if (typeof consultInHours === 'function' && typeof consultOffOpen === 'function') {
                if (consultInHours()) consultOpenKakao(); else consultOffOpen(btn);
            } else {
                window.open('https://pf.kakao.com/_uxexmvX/chat', '_blank', 'noopener');
            }
        }
        </script>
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
