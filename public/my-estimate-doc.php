<?php
declare(strict_types=1);
/**
 * 회원 견적서 출력 — GET /my-estimate-doc.php?id=N (본인 견적만)
 *  - 화면: A4 견적서 + 위 [인쇄]·[PDF 저장] (인쇄할 때 위 줄은 숨김)
 *  - &pdf=1: 서버에서 만든 PDF 내려받기(dompdf — 인쇄 화면과 같은 HTML, app/estimate_doc.php)
 * 마스터님 12-15: 마이페이지 견적 상세의 [견적서 출력]에서 인쇄·PDF 저장 둘 다
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';
require __DIR__ . '/../app/layout.php';
require __DIR__ . '/../app/payment.php';
require __DIR__ . '/../app/estimate.php';
require __DIR__ . '/../app/estimate_doc.php';

$id = (int) ($_GET['id'] ?? 0);
if (!is_logged_in()) {
    redirect('/login.php?redirect=' . urlencode('/my-estimate-doc.php?id=' . $id));
}
$user = current_user();
try {
    $data = payment_load_estimate($id);
} catch (\Throwable $e) {
    $data = null;
}
if (!$data || (int) ($data['estimate']['user_id'] ?? 0) !== (int) $user['id'] || ($data['estimate']['status'] ?? '') === 'CANCELED') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '견적을 찾을 수 없습니다.';
    exit;
}

if (($_GET['pdf'] ?? '') === '1') {
    require __DIR__ . '/../app/pdf.php';
    try {
        $bytes = pdf_render(est_doc_html($data, pdf_head()));
    } catch (\Throwable $e) {
        error_log('[my-estimate-doc] pdf: ' . $e->getMessage());
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        echo '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.';
        exit;
    }
    pdf_send_download($bytes, '견적서_' . $id . '.pdf');
    exit;
}

$head = '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><link rel="stylesheet" href="/assets/fonts.css">'
    . '<style>@media screen{body{background:#F5F5F5}.doc{margin:0 auto 24px;box-shadow:0 1px 4px rgba(0,0,0,.12)}'
    . '.bar{width:794px;max-width:100%;margin:0 auto;padding:16px 0;display:flex;justify-content:space-between;align-items:center;gap:8px;font-family:Paperlogy,sans-serif}'
    . '.bar a.back{font-size:13px;color:#666;text-decoration:none}.bar a.back:hover{color:#222}'
    . '.bar .acts{display:flex;gap:8px}'
    . '.bar .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;height:40px;padding:0 16px;border:1px solid #DDDDDD;border-radius:4px;background:#fff;color:#333;font-size:13px;font-weight:500;line-height:1.3;font-family:inherit;cursor:pointer;text-decoration:none;white-space:nowrap;box-sizing:border-box}'
    . '.bar .btn svg{width:14px;height:14px;flex:none;color:#666}.bar .btn:hover{background:#F5F5F5}' . '}'
    . '@media screen and (max-width:820px){.bar{padding:16px}.doc{transform-origin:top left}}'
    . '@media print{.bar{display:none}}</style>';
$html = est_doc_html($data, $head);
$bar = '<div class="bar"><a class="back" href="/my-estimate.php?id=' . $id . '">← 견적서</a><div class="acts">'
    . '<a class="btn" href="/my-estimate-doc.php?id=' . $id . '&amp;pdf=1"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>PDF 저장</a>'
    . '<button type="button" class="btn" onclick="window.print()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 9V4h10v5M7 17H5a1 1 0 0 1-1-1v-6a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1h-2"/><path d="M7 14h10v6H7z"/></svg>인쇄</button></div></div>';
echo str_replace('<body>', '<body>' . $bar, $html);
