<?php
declare(strict_types=1);
/**
 * 관리자 — 비교견적 점검 (마스터님 요청 2026-12-09 '잘못 읽은 부분을 따로 모아 반복되는 패턴을 찾아 고치는 기능', 결정 = 점검 화면 + 주 1회 분석, DB 변경 없음)
 * 책임: 비교견적 기록(chat_logs 의 compare_quote 이벤트 — 1년 보관)을 읽어 ① 못 찾은 품목 ② 비슷한 이름으로 찾은 줄(잘못 찾았을 수 있음)
 *       ③ 바로잡은 표기를 건수 많은 순으로 보여 줌. 고치는 것은 코드(app/quick_match.php 규격 글자·app/compare_quote.php 표기 바로잡기 표)에서.
 * 금지: 쓰기 없음(읽기 전용), 회원 정보·사진은 다루지 않음(기록에 없음).
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/admin_layout.php';
require_once __DIR__ . '/../app/quick_match.php';
require_once __DIR__ . '/../app/compare_quote.php';
require_admin();

const CMPCK_DAYS = [7 => '최근 7일', 30 => '최근 30일', 90 => '최근 90일', 365 => '최근 1년'];
const CMPCK_MAX_LOGS = 2000;   // 한 번에 읽는 기록 수(견적서 사진 수)

$days = (int) ($_GET['days'] ?? 30);
if (!isset(CMPCK_DAYS[$days])) { $days = 30; }

$logs = [];
$err  = false;
try {
    $st = db()->prepare(
        "SELECT created_at, events_json FROM chat_logs
          WHERE tools_json LIKE '%compare_quote%' AND created_at >= DATE_SUB(NOW(), INTERVAL :d DAY)
          ORDER BY id DESC LIMIT " . CMPCK_MAX_LOGS
    );
    $st->execute([':d' => $days]);
    foreach ($st->fetchAll() as $row) {
        $evs = json_decode((string) $row['events_json'], true);
        foreach (is_array($evs) ? $evs : [] as $ev) {
            if (is_array($ev) && ($ev['type'] ?? '') === 'compare_quote') {
                $logs[] = ['at' => substr((string) $row['created_at'], 0, 10), 'ev' => $ev];
            }
        }
    }
} catch (\Throwable $e) {
    error_log('admin-compare-check: ' . $e->getMessage());
    $err = true;
}
$rv = cmp_review($logs);
$missN = array_sum(array_column($rv['missing'], 'count'));
$simN  = array_sum(array_column($rv['similar'], 'count'));

render_admin_header('비교견적 점검', 'compare-check');
?>
<style>
.cc-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:16px}
.cc-bar select{height:36px;border:1px solid #e8eaed;border-radius:4px;padding:0 12px;font-size:13px;background:#fff;color:#1a2035;outline:none;font-family:inherit}
.cc-bar select:focus{border-color:#004EA1}
.cc-help{font-size:12px;color:#888;line-height:1.5}
.cc-sec{margin-bottom:24px}
.cc-sec .card-header{flex-wrap:wrap;gap:4px 12px}
.cc-desc{font-size:12px;color:#888;line-height:1.5}
.cc-table{width:100%;border-collapse:collapse;font-size:13px}
.cc-table th{background:#f8f9fb;padding:8px 16px;text-align:left;font-weight:600;color:#555;border-bottom:1px solid #e8eaed;white-space:nowrap}
.cc-table td{padding:12px 16px;border-bottom:1px solid #f0f0f0;color:#333;vertical-align:top;line-height:1.4}
.cc-table tr:last-child td{border-bottom:none}
.cc-num{text-align:right;white-space:nowrap;width:72px}
.cc-date{white-space:nowrap;width:108px;color:#888}
.cc-spec{display:block;margin-top:4px;font-size:12px;color:#888}
.cc-to{color:#004EA1}
.cc-empty{padding:40px 20px;text-align:center;color:#888;font-size:13px}
.cc-err{padding:12px 16px;font-size:13px;color:#c62828}
.cc-wrap{overflow-x:auto}
</style>

<div class="page-heading">비교견적 점검</div>

<div class="cc-bar">
    <select aria-label="기간" onchange="location.href='?days='+this.value">
        <?php foreach (CMPCK_DAYS as $d => $label): ?>
        <option value="<?= $d ?>"<?= $d === $days ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select>
    <span class="cc-help">AI 빠른 상담 창에서 회원이 올린 견적서를 읽은 결과입니다. 자주 나오는 줄부터 고치면 됩니다.</span>
</div>

<?php if ($err): ?>
<div class="card cc-sec"><div class="cc-err">기록을 읽지 못했습니다. 잠시 후 다시 열어 주세요.</div></div>
<?php endif; ?>

<div class="kpi-grid">
    <div class="kpi-card"><div><div class="kpi-val"><?= number_format($rv['sheets']) ?></div><div class="kpi-label">올린 견적서(장)</div></div></div>
    <div class="kpi-card"><div><div class="kpi-val"><?= number_format($rv['lines']) ?></div><div class="kpi-label">읽은 품목(줄)</div></div></div>
    <div class="kpi-card"><div><div class="kpi-val"><?= number_format($rv['exact']) ?></div><div class="kpi-label">이름이 같은 상품으로 찾은 줄</div></div></div>
    <div class="kpi-card"><div><div class="kpi-val"><?= number_format($simN) ?></div><div class="kpi-label">비슷한 이름으로 찾은 줄</div></div></div>
    <div class="kpi-card"><div><div class="kpi-val"><?= number_format($missN) ?></div><div class="kpi-label">못 찾은 줄(읽기 애매 <?= number_format($rv['unclear']) ?>)</div></div></div>
</div>

<section class="card cc-sec" aria-labelledby="cc-miss-h">
    <div class="card-header">
        <h2 class="card-title" id="cc-miss-h">못 찾은 품목</h2>
        <span class="cc-desc">같은 품명은 한 줄로 묶었습니다. 사이트에 있는 상품인데 못 찾았다면 품명 표기를 맞춰야 합니다.</span>
    </div>
    <div class="cc-wrap">
    <?php if (!$rv['missing']): ?>
        <div class="cc-empty">이 기간에 못 찾은 품목이 없습니다.</div>
    <?php else: ?>
        <table class="cc-table">
            <thead><tr><th>견적서 품명</th><th>규격 예</th><th class="cc-num">건수</th><th class="cc-num">대안 있음</th><th class="cc-num">읽기 애매</th><th class="cc-date">최근</th></tr></thead>
            <tbody>
            <?php foreach ($rv['missing'] as $m): ?>
            <tr>
                <td><?= e($m['name']) ?></td>
                <td><?= $m['examples'] ? e(implode(', ', $m['examples'])) : '-' ?></td>
                <td class="cc-num"><?= (int) $m['count'] ?></td>
                <td class="cc-num"><?= (int) $m['with_alts'] ?></td>
                <td class="cc-num"><?= (int) $m['unclear'] ?></td>
                <td class="cc-date"><?= e($m['last']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    </div>
</section>

<section class="card cc-sec" aria-labelledby="cc-sim-h">
    <div class="card-header">
        <h2 class="card-title" id="cc-sim-h">비슷한 이름으로 찾은 줄</h2>
        <span class="cc-desc">품명이 똑같지 않아 비슷한 상품으로 찾은 줄입니다. 다른 상품이 잡혔다면 잘못 찾은 것입니다.</span>
    </div>
    <div class="cc-wrap">
    <?php if (!$rv['similar']): ?>
        <div class="cc-empty">이 기간에 비슷한 이름으로 찾은 줄이 없습니다.</div>
    <?php else: ?>
        <table class="cc-table">
            <thead><tr><th>견적서 품명·규격</th><th>찾은 상품</th><th class="cc-num">건수</th><th class="cc-date">최근</th></tr></thead>
            <tbody>
            <?php foreach ($rv['similar'] as $m): ?>
            <tr>
                <td><?= e($m['name']) ?><span class="cc-spec"><?= e($m['spec'] !== '' ? $m['spec'] : '-') ?></span></td>
                <td class="cc-to"><?= e($m['our_name']) ?><span class="cc-spec"><?= e($m['our_spec']) ?></span></td>
                <td class="cc-num"><?= (int) $m['count'] ?></td>
                <td class="cc-date"><?= e($m['last']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    </div>
</section>

<section class="card cc-sec" aria-labelledby="cc-fix-h">
    <div class="card-header">
        <h2 class="card-title" id="cc-fix-h">바로잡은 표기</h2>
        <span class="cc-desc">손글씨 등을 잘못 읽어 표기 바로잡기 표로 고친 줄입니다(예: 벤체종 → 벤치종, 0600 → Ø600).</span>
    </div>
    <div class="cc-wrap">
    <?php if (!$rv['fixed']): ?>
        <div class="cc-empty">이 기간에 바로잡은 표기가 없습니다.</div>
    <?php else: ?>
        <table class="cc-table">
            <thead><tr><th>읽은 글</th><th>바로잡은 글</th><th class="cc-num">건수</th><th class="cc-date">최근</th></tr></thead>
            <tbody>
            <?php foreach ($rv['fixed'] as $m): ?>
            <tr>
                <td><?= e($m['read']) ?></td>
                <td class="cc-to"><?= e($m['now']) ?></td>
                <td class="cc-num"><?= (int) $m['count'] ?></td>
                <td class="cc-date"><?= e($m['last']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    </div>
</section>

<?php render_admin_footer(); ?>
