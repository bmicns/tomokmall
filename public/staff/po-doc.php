<?php
declare(strict_types=1);
/**
 * 발주서·배송의뢰서 A4 보기·인쇄(직원) — /staff/po-doc.php?type=PO|SHIP&id=N
 * 팩스 PDF 와 같은 HTML(app/po_doc.php). 화면 위 [PDF 저장]·[인쇄] 줄은 인쇄할 때 숨김, &pdf=1 = 서버 PDF 내려받기(12-15)
 */
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/auth.php';
require __DIR__ . '/../../app/po_doc.php';

require_staff();

$type = ($_GET['type'] ?? '') === 'SHIP' ? 'SHIP' : 'PO';
$id = (int) ($_GET['id'] ?? 0);
$doc = pos_schema_ready() ? pos_load_doc($type, $id) : null;
if (!$doc) {
    http_response_code(404);
    echo '문서를 찾을 수 없습니다.';
    exit;
}

if (($_GET['pdf'] ?? '') === '1') {
    require __DIR__ . '/../../app/pdf.php';
    try {
        $bytes = pdf_render(pos_doc_html($type, $doc, pdf_head()));
    } catch (\Throwable $e) {
        error_log('[po-doc] pdf: ' . $e->getMessage());
        http_response_code(500);
        echo 'PDF 를 만들지 못했습니다. 잠시 후 다시 시도해 주세요.';
        exit;
    }
    pdf_send_download($bytes, ($type === 'PO' ? '발주서_' . $doc['po_no'] : '배송의뢰서_' . $doc['ship_no']) . '.pdf');
    exit;
}

$head = '<meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/fonts.css">'
    . '<style>@media screen{body{background:#f5f6fa}.doc{margin:0 auto 24px;box-shadow:0 1px 4px rgba(0,0,0,.12)}'
    . '.bar{width:794px;max-width:100%;margin:0 auto;padding:16px 0;display:flex;justify-content:space-between;align-items:center;font-family:Paperlogy,sans-serif}'
    . '.bar a{font-size:13px;color:#888;text-decoration:none}'
    . '.bar button{height:40px;padding:0 16px;border:none;border-radius:4px;background:#003580;color:#fff;font-size:13px;font-weight:600;font-family:inherit;cursor:pointer}'
    . '.bar button:hover{background:#002460}.bar .acts{display:flex;gap:8px}'
    . '.bar a.line{display:inline-flex;align-items:center;height:40px;padding:0 16px;border:1px solid #DDDDDD;border-radius:4px;background:#fff;color:#222;font-size:13px;font-weight:600}.bar a.line:hover{background:#F5F5F5}}@media print{.bar{display:none}}</style>';
$html = pos_doc_html($type, $doc, $head);
$bar = '<div class="bar"><a href="/staff/estimate-detail.php?id=' . (int) $doc['estimate_id'] . '">← 견적 #' . (int) $doc['estimate_id'] . '</a><div class="acts"><a class="line" href="/staff/po-doc.php?type=' . $type . '&amp;id=' . (int) $doc['id'] . '&amp;pdf=1">PDF 저장</a><button type="button" onclick="window.print()">인쇄</button></div></div>';
echo str_replace('<body>', '<body>' . $bar, $html);
