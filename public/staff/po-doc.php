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
    . '.bar > a{font-size:13px;color:#888;text-decoration:none}'
    // 위 버튼 = 흰 바탕 테두리 버튼 2개 + 아이콘(시안 '문서 상세보기 상단 버튼(After)', 마스터님 12-16)
    . '.bar .acts{display:flex;gap:8px}'
    . '.bar .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;height:40px;padding:0 16px;border:1px solid #DDDDDD;border-radius:4px;background:#fff;color:#333;font-size:13px;font-weight:500;line-height:1.3;font-family:inherit;cursor:pointer;text-decoration:none;white-space:nowrap;box-sizing:border-box}'
    . '.bar .btn svg{width:14px;height:14px;flex:none;color:#666}.bar .btn:hover{background:#F5F5F5}'
    . '}@media print{.bar{display:none}}</style>';
$html = pos_doc_html($type, $doc, $head);
$bar = '<div class="bar"><a href="/staff/estimate-detail.php?id=' . (int) $doc['estimate_id'] . '">← 견적 #' . (int) $doc['estimate_id'] . '</a><div class="acts"><a class="btn" href="/staff/po-doc.php?type=' . $type . '&amp;id=' . (int) $doc['id'] . '&amp;pdf=1"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>PDF 저장</a><button type="button" class="btn" onclick="window.print()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 9V4h10v5M7 17H5a1 1 0 0 1-1-1v-6a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1h-2"/><path d="M7 14h10v6H7z"/></svg>인쇄</button></div></div>';
echo str_replace('<body>', '<body>' . $bar, $html);
