<?php
declare(strict_types=1);
/**
 * 관리자 — 탈퇴 사유 (사용자 결정 2026-11-27, data-decisions P1 / 화면 디자인 확정 2026-11-30 '관리자 탈퇴 사유')
 * 회원 탈퇴 때 고른 사유·남기실 말씀(회원과 연결 없음, 전화·이메일·사업자번호 모양은 저장 전에 지움 — app/privacy.php).
 * 기한 없이 보관하고 관리자가 이 화면에서 직접 지운다(api/admin/withdraw-reasons.php).
 * 화면: 전체 N건·정렬 / [선택하기] → 왼쪽 체크 칸 + [선택 삭제 (n)] | [취소] / 10건씩 쪽 나눔(가운데).
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/admin_layout.php';
require __DIR__ . '/../app/privacy.php';
require_admin();

$reasonLabels = PRIVACY_WITHDRAW_REASONS;
$roleLabels   = ['customer' => '개인회원', 'corporate' => '기업회원'];

$sort    = ($_GET['sort'] ?? '') === 'asc' ? 'asc' : 'desc';
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;
$deleted = max(0, (int) ($_GET['deleted'] ?? 0));   // 방금 지운 건수(안내 한 줄)

$pdo      = db();
$hasTable = $pdo && privacy_table_exists($pdo, 'withdraw_reasons');
$rows     = [];
$total    = 0;

if ($hasTable) {
    try {
        $total = (int) $pdo->query('SELECT COUNT(*) FROM withdraw_reasons')->fetchColumn();
        $page  = min($page, max(1, (int) ceil($total / $perPage)));
        $offset = ($page - 1) * $perPage;
        $dir = $sort === 'asc' ? 'ASC' : 'DESC';
        $rows = $pdo->query(
            "SELECT id, reason_code, memo, member_role, created_on FROM withdraw_reasons
              ORDER BY id {$dir} LIMIT {$perPage} OFFSET {$offset}"
        )->fetchAll();
    } catch (\Throwable $e) {
        error_log('admin-withdraw-reasons: ' . $e->getMessage());
    }
}
$offset     = ($page - 1) * $perPage;
$totalPages = max(1, (int) ceil($total / $perPage));
$qs = static fn(array $over): string => '?' . http_build_query(array_filter(
    array_merge(['sort' => $sort === 'asc' ? 'asc' : '', 'page' => $page > 1 ? $page : ''], $over),
    static fn($v) => $v !== '' && $v !== null
));

render_admin_header('탈퇴 사유', 'withdraw-reasons');
?>
<style>
.wr-bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:12px 16px;border-bottom:1px solid #e8eaed}
.wr-total{font-size:13px;color:#555}
.wr-total b{color:#004EA1}
.wr-done{font-size:12px;color:#2e7d32}
.wr-tools{margin-left:auto;display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.wr-tools select{height:36px;border:1px solid #e8eaed;border-radius:4px;padding:0 10px;font-size:13px;background:#fff;color:#1a2035;outline:none;font-family:inherit}
.wr-tools select:focus{border-color:#004EA1}
.wr-tools .btn{font-family:inherit}
.wr-tools .btn:disabled{opacity:.45;cursor:default}
.wr-sel-only{display:none}
.wr-selecting .wr-sel-only{display:inline-flex;align-items:center}
.wr-selecting .wr-not-sel{display:none}
.wr-table{width:100%;border-collapse:collapse;font-size:13px}
.wr-table th{height:51px;background:#f8f9fb;padding:9px 14px;text-align:left;font-weight:600;color:#555;border-bottom:1px solid #e8eaed;white-space:nowrap}
.wr-table td{height:53px;padding:10px 14px;border-bottom:1px solid #f0f0f0;color:#333;vertical-align:top}
.wr-table .wr-ck{display:none;width:48px}
.wr-selecting .wr-table .wr-ck{display:table-cell}
.wr-selecting .wr-table tr.sel td{background:#eef4fb}
.wr-ckl{display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;cursor:pointer}
.wr-ckl input{width:16px;height:16px;margin:0;accent-color:#004EA1;cursor:pointer}
.wr-no{color:#888}
.wr-memo{white-space:pre-wrap;word-break:break-all}
.wr-none{color:#999}
.wr-empty{padding:40px 20px;text-align:center;color:#888;font-size:13px}
.wr-pages{display:flex;justify-content:center;gap:5px;flex-wrap:wrap;padding:12px 16px}
.wr-pages .page-btn{display:inline-flex;align-items:center;justify-content:center;text-decoration:none}
.wr-err{font-size:12px;color:#c62828}
</style>

<div class="page-heading">탈퇴 사유</div>

<?php if (!$hasTable): ?>
<div class="card"><div class="wr-empty">탈퇴 사유 표가 아직 없습니다. <code>database/20261127_withdraw_reasons.sql</code> 을 먼저 반영해 주세요.</div></div>
<?php else: ?>
<section class="card" id="wr-card" aria-label="탈퇴 사유 목록">
    <div class="wr-bar">
        <div class="wr-total">전체 <b><?= $total ?></b>건</div>
        <?php if ($deleted > 0): ?><span class="wr-done" role="status"><?= $deleted ?>건을 삭제했습니다.</span><?php endif; ?>
        <span class="wr-err" id="wr-err" role="alert"></span>
        <div class="wr-tools">
            <?php if ($rows): ?>
            <button type="button" class="btn btn-secondary wr-not-sel" id="wr-start">선택하기</button>
            <button type="button" class="btn btn-danger wr-sel-only" id="wr-del" disabled>선택 삭제</button>
            <button type="button" class="btn btn-secondary wr-sel-only" id="wr-cancel">취소</button>
            <?php endif; ?>
            <select aria-label="정렬" onchange="location.href=this.value">
                <option value="<?= e($qs(['sort' => '', 'page' => ''])) ?>"<?= $sort === 'desc' ? ' selected' : '' ?>>탈퇴일 최근 순</option>
                <option value="<?= e($qs(['sort' => 'asc', 'page' => ''])) ?>"<?= $sort === 'asc' ? ' selected' : '' ?>>탈퇴일 오래된 순</option>
            </select>
        </div>
    </div>
    <div style="overflow-x:auto">
    <?php if (!$rows): ?>
        <div class="wr-empty">남긴 탈퇴 사유가 없습니다.</div>
    <?php else: ?>
        <table class="wr-table">
            <thead><tr>
                <th class="wr-ck"><label class="wr-ckl"><input type="checkbox" id="wr-all" aria-label="이 쪽 전체 선택"></label></th>
                <th style="width:64px">번호</th>
                <th style="width:120px">탈퇴일</th>
                <th style="width:100px">회원 종류</th>
                <th style="width:260px">탈퇴 사유</th>
                <th>남기실 말씀</th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $i => $r):
                $rc = $r['reason_code'] === null ? null : (int) $r['reason_code'];
                $no = $sort === 'asc' ? $offset + $i + 1 : $total - $offset - $i;   // 같은 행은 정렬과 관계없이 같은 번호
                $date = (string) $r['created_on'];
            ?>
            <tr>
                <td class="wr-ck"><label class="wr-ckl"><input type="checkbox" class="wr-row-ck" value="<?= (int) $r['id'] ?>" aria-label="<?= e($date) ?> 탈퇴 사유 선택"></label></td>
                <td class="wr-no"><?= $no ?></td>
                <td style="white-space:nowrap"><?= e($date) ?></td>
                <td style="white-space:nowrap"><?= e($roleLabels[$r['member_role']] ?? (string) $r['member_role']) ?></td>
                <td><?= $rc === null ? '<span class="wr-none">고르지 않음</span>' : e($reasonLabels[$rc] ?? ('#' . $rc)) ?></td>
                <td class="wr-memo"><?= ($r['memo'] ?? '') === '' ? '<span class="wr-none">-</span>' : e((string) $r['memo']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    </div>
    <?php if ($totalPages > 1): ?>
    <nav class="wr-pages" aria-label="쪽 이동">
        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
        <a href="<?= e($qs(['page' => $p > 1 ? $p : ''])) ?>" class="page-btn<?= $p === $page ? ' active' : '' ?>" aria-label="<?= $p ?>쪽"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
        <?php endfor; ?>
    </nav>
    <?php endif; ?>
</section>

<!-- 삭제 확인 창(관리자 화면 기존 모달) -->
<div class="modal-overlay" id="wr-confirm" role="dialog" aria-modal="true" aria-labelledby="wr-confirm-h">
    <div class="modal-box" style="width:420px">
        <h3 id="wr-confirm-h" style="margin-bottom:10px">선택한 <span id="wr-confirm-n">0</span>건을 삭제할까요?</h3>
        <p style="font-size:13px;color:#555;line-height:1.6">삭제한 탈퇴 사유는 되돌릴 수 없습니다.</p>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" id="wr-confirm-no">취소</button>
            <button type="button" class="btn" style="background:#c62828;color:#fff" id="wr-confirm-yes">삭제</button>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    var card = document.getElementById('wr-card');
    var start = document.getElementById('wr-start');
    if (!card || !start) return;
    var del = document.getElementById('wr-del'), cancel = document.getElementById('wr-cancel');
    var all = document.getElementById('wr-all'), err = document.getElementById('wr-err');
    var cks = Array.prototype.slice.call(document.querySelectorAll('.wr-row-ck'));
    var modal = document.getElementById('wr-confirm');
    function picked() { return cks.filter(function (c) { return c.checked; }).map(function (c) { return parseInt(c.value, 10); }); }
    function sync() {
        var n = picked().length;
        del.disabled = n === 0;
        del.textContent = '선택 삭제' + (n ? ' (' + n + ')' : '');
        all.checked = n > 0 && n === cks.length;
        cks.forEach(function (c) { c.closest('tr').classList.toggle('sel', c.checked); });
    }
    function setMode(on) {
        card.classList.toggle('wr-selecting', on);
        if (!on) { cks.forEach(function (c) { c.checked = false; }); }
        err.textContent = '';
        sync();
        (on ? cancel : start).focus();
    }
    start.addEventListener('click', function () { setMode(true); });
    cancel.addEventListener('click', function () { setMode(false); });
    all.addEventListener('change', function () { cks.forEach(function (c) { c.checked = all.checked; }); sync(); });
    cks.forEach(function (c) { c.addEventListener('change', sync); });
    function closeModal() { modal.classList.remove('open'); del.focus(); }
    del.addEventListener('click', function () {
        if (!picked().length) return;
        document.getElementById('wr-confirm-n').textContent = picked().length;
        modal.classList.add('open');
        document.getElementById('wr-confirm-no').focus();
    });
    document.getElementById('wr-confirm-no').addEventListener('click', closeModal);
    modal.addEventListener('click', function (ev) { if (ev.target === modal) closeModal(); });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && modal.classList.contains('open')) closeModal(); });
    document.getElementById('wr-confirm-yes').addEventListener('click', async function () {
        var btn = this, ids = picked();
        btn.disabled = true;
        try {
            var res = await fetch('/api/admin/withdraw-reasons.php', {
                method: 'POST', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'delete', ids: ids})
            });
            var d = await res.json().catch(function () { return null; });
            if (d && d.ok) {
                var u = new URL(location.href);
                u.searchParams.set('deleted', String(d.deleted || 0));
                location.href = u.toString();
                return;
            }
            err.textContent = (d && d.error) || '삭제하지 못했습니다.';
        } catch (e) { err.textContent = '네트워크 오류가 발생했습니다.'; }
        btn.disabled = false;
        closeModal();
    });
})();
</script>
<?php render_admin_footer(); ?>
