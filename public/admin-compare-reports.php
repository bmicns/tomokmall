<?php
declare(strict_types=1);
/**
 * 관리자 — 비교견적 오류 신고 (마스터님 12-10 '신고 내용을 관리자 화면에서 볼 수 있게')
 * 회원이 AI 빠른 상담 비교 결과 아래 [오류 신고하기]로 남긴 신고(compare_reports — app/compare_report.php)를 읽기만 한다.
 * 보관 1년(자동 삭제), 지우기 기능은 없음. 가격은 이 표에 없음(신고한 줄의 품명·규격·수량·찾은 상품만).
 * 화면: 전체 N건·정렬 / 표(번호·신고일시·회원·다른 점·신고한 품목·기타 내용) / 20건씩 쪽 나눔(탈퇴 사유 화면과 같은 모양).
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/admin_layout.php';
require __DIR__ . '/../app/compare_report.php';
require_admin();

$sort    = ($_GET['sort'] ?? '') === 'asc' ? 'asc' : 'desc';
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 20;

$pdo      = db();
$hasTable = false;
$rows     = [];
$total    = 0;
try {
    $hasTable = $pdo && cmp_report_ready($pdo);
    if ($hasTable) {
        $total = (int) $pdo->query('SELECT COUNT(*) FROM compare_reports')->fetchColumn();
        $page  = min($page, max(1, (int) ceil($total / $perPage)));
        $offset = ($page - 1) * $perPage;
        $dir = $sort === 'asc' ? 'ASC' : 'DESC';
        $rows = $pdo->query(
            "SELECT r.id, r.user_id, r.reason, r.memo, r.items_json, r.created_at, u.name AS user_name, u.role AS user_role
               FROM compare_reports r LEFT JOIN users u ON u.id = r.user_id
              ORDER BY r.id {$dir} LIMIT {$perPage} OFFSET {$offset}"
        )->fetchAll();
    }
} catch (\Throwable $e) {
    error_log('admin-compare-reports: ' . $e->getMessage());
}
$offset     = ($page - 1) * $perPage;
$totalPages = max(1, (int) ceil($total / $perPage));
$qs = static fn(array $over): string => '?' . http_build_query(array_filter(
    array_merge(['sort' => $sort === 'asc' ? 'asc' : '', 'page' => $page > 1 ? $page : ''], $over),
    static fn($v) => $v !== '' && $v !== null
));
$roleLabels = ['customer' => '개인회원', 'corporate' => '기업회원', 'staff' => '직원', 'admin' => '관리자'];
$qtyText = static function ($q, string $u): string {
    if (!is_numeric($q)) { return '수량 없음'; }
    return rtrim(rtrim(number_format((float) $q, 2, '.', ','), '0'), '.') . $u;
};

render_admin_header('비교견적 오류 신고', 'compare-reports');
?>
<style>
.cr-bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:12px 16px;border-bottom:1px solid #e8eaed}
.cr-total{font-size:13px;color:#555}
.cr-total b{color:#004EA1}
.cr-tools{margin-left:auto;display:flex;gap:6px;align-items:center}
.cr-tools select{height:36px;border:1px solid #e8eaed;border-radius:4px;padding:0 10px;font-size:13px;background:#fff;color:#1a2035;outline:none;font-family:inherit}
.cr-tools select:focus{border-color:#004EA1}
.cr-table{width:100%;border-collapse:collapse;font-size:13px}
.cr-table th{height:51px;background:#f8f9fb;padding:9px 14px;text-align:left;font-weight:600;color:#555;border-bottom:1px solid #e8eaed;white-space:nowrap}
.cr-table td{padding:12px 14px;border-bottom:1px solid #f0f0f0;color:#333;vertical-align:top;line-height:1.5}
.cr-no{color:#888}
.cr-sub{display:block;margin-top:4px;font-size:12px;color:#888}
.cr-items{margin:0;padding:0;list-style:none}
.cr-items li + li{margin-top:8px;padding-top:8px;border-top:1px dashed #e8eaed}
.cr-name{font-weight:600}
.cr-memo{white-space:pre-wrap;word-break:break-all}
.cr-none{color:#999}
.cr-empty{padding:40px 20px;text-align:center;color:#888;font-size:13px}
.cr-pages{display:flex;justify-content:center;gap:5px;flex-wrap:wrap;padding:12px 16px}
.cr-pages .page-btn{display:inline-flex;align-items:center;justify-content:center;text-decoration:none}
</style>

<div class="page-heading">비교견적 오류 신고</div>

<?php if (!$hasTable): ?>
<div class="card"><div class="cr-empty">오류 신고 표가 아직 없습니다. <code>database/20261210_compare_reports.sql</code> 을 먼저 반영해 주세요.</div></div>
<?php else: ?>
<section class="card" aria-label="오류 신고 목록">
    <div class="cr-bar">
        <div class="cr-total">전체 <b><?= $total ?></b>건</div>
        <div class="cr-tools">
            <select aria-label="정렬" onchange="location.href=this.value">
                <option value="<?= e($qs(['sort' => '', 'page' => ''])) ?>"<?= $sort === 'desc' ? ' selected' : '' ?>>신고일 최근 순</option>
                <option value="<?= e($qs(['sort' => 'asc', 'page' => ''])) ?>"<?= $sort === 'asc' ? ' selected' : '' ?>>신고일 오래된 순</option>
            </select>
        </div>
    </div>
    <div style="overflow-x:auto">
    <?php if (!$rows): ?>
        <div class="cr-empty">아직 들어온 오류 신고가 없습니다.</div>
    <?php else: ?>
        <table class="cr-table">
            <thead><tr>
                <th style="width:64px">번호</th>
                <th style="width:150px">신고일시</th>
                <th style="width:130px">회원</th>
                <th style="width:200px">다른 점</th>
                <th>신고한 품목</th>
                <th style="width:240px">기타 내용</th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $i => $r):
                $no = $sort === 'asc' ? $offset + $i + 1 : $total - $offset - $i;
                $items = json_decode((string) $r['items_json'], true);
                $items = is_array($items) ? $items : [];
            ?>
            <tr>
                <td class="cr-no"><?= $no ?></td>
                <td style="white-space:nowrap"><?= e(substr((string) $r['created_at'], 0, 16)) ?></td>
                <td>
                    <?php if ($r['user_id'] === null): ?><span class="cr-none">탈퇴회원</span>
                    <?php else: ?><?= e((string) ($r['user_name'] ?? '')) ?><span class="cr-sub"><?= e($roleLabels[$r['user_role'] ?? ''] ?? '') ?> #<?= (int) $r['user_id'] ?></span><?php endif; ?>
                </td>
                <td><?= e(CMP_REPORT_REASONS[$r['reason']] ?? (string) $r['reason']) ?></td>
                <td>
                    <ul class="cr-items">
                    <?php foreach ($items as $it): ?>
                        <li>
                            <span class="cr-name"><?= e((string) ($it['name'] ?? '')) ?></span>
                            <span class="cr-sub">견적서: <?= e((string) ($it['spec'] ?? '')) ?> / <?= e($qtyText($it['qty'] ?? null, (string) ($it['unit'] ?? ''))) ?></span>
                            <span class="cr-sub">찾은 상품: <?= ($it['kind'] ?? '') === 'row'
                                ? e((string) ($it['our_name'] ?? '')) . ' #' . (int) ($it['product_id'] ?? 0)
                                : '일치 상품 없음' ?></span>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                </td>
                <td class="cr-memo"><?= ($r['memo'] ?? '') === '' ? '<span class="cr-none">-</span>' : e((string) $r['memo']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    </div>
    <?php if ($totalPages > 1): ?>
    <nav class="cr-pages" aria-label="쪽 이동">
        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
        <a href="<?= e($qs(['page' => $p > 1 ? $p : ''])) ?>" class="page-btn<?= $p === $page ? ' active' : '' ?>" aria-label="<?= $p ?>쪽"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
        <?php endfor; ?>
    </nav>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php render_admin_footer(); ?>
