<?php
declare(strict_types=1);
/**
 * 발주서·배송의뢰서(송장) A4 문서 HTML — 화면 인쇄(/staff/po-doc.php)와 팩스 PDF 가 같은 HTML 을 쓴다.
 * 시안 '발주서 A4'·'송장 A4'(12-14~15 확정): 인쇄·팩스 문서 가이드(선 2px·1px #000, 줄 1px #666666,
 * 배경·색 글자 없음, 보조 글자 #333 까지, 최소 12px, 상자는 가로선만, 서명란 없이 회사명만).
 * PDF 변환기(dompdf)가 grid·flex 를 못 그려서 배치는 표(table)로만 한다.
 */

require_once __DIR__ . '/po_shipment.php';

const POS_COMPANY_NAME    = '주식회사 비엠아이씨앤에스';
const POS_COMPANY_PHONE   = '010-2826-6385';
const POS_COMPANY_ADDRESS = '서울특별시 금천구 디지털로10길 78, 8층 813호';

/** 문서 공통 CSS(A4 794×1123px = 96dpi) */
function pos_doc_css(): string
{
    return <<<CSS
@page{size:A4;margin:0}
*{box-sizing:border-box}
body{margin:0;background:#fff}
.doc{width:794px;min-height:1123px;padding:48px;background:#fff;color:#000;font-family:'Paperlogy',sans-serif;font-size:12px;line-height:1.4}
.top{width:100%;border-collapse:collapse;border-bottom:2px solid #000}
.top td{vertical-align:bottom;padding:0 0 12px}
.ttl{font-size:32px;font-weight:700;letter-spacing:8px;line-height:1.3}
.meta{border-collapse:collapse;margin-left:auto}
.meta th{text-align:left;font-weight:700;padding:2px 12px 2px 0;white-space:nowrap}
.meta td{text-align:right;color:#333;padding:2px 0;white-space:nowrap}
.two{width:100%;border-collapse:collapse;table-layout:fixed;margin-top:16px}
.two td.col{vertical-align:top;padding:0;border-top:1px solid #000;border-bottom:1px solid #000}
.two td.gap{width:16px;padding:0}
.box-h{font-weight:700;padding:8px;border-bottom:1px solid #000}
.box table{width:100%;border-collapse:collapse}
.box th{width:72px;text-align:left;font-weight:700;padding:4px 8px;white-space:nowrap;vertical-align:top}
.box td{padding:4px 8px 4px 0;color:#333}
.box tr.f th,.box tr.f td{padding-top:8px}
.box tr.l th,.box tr.l td{padding-bottom:8px}
.sec{font-size:13px;font-weight:700;margin:16px 0 8px;line-height:1.3}
.tb{width:100%;border-collapse:collapse;table-layout:fixed}
.tb th{font-weight:700;padding:8px;border-top:1px solid #000;border-bottom:1px solid #000;text-align:left;white-space:nowrap}
.tb td{padding:8px;border-bottom:1px solid #666666;vertical-align:top}
.tb .r{text-align:right;white-space:nowrap}
.tb .c{text-align:center}
.tb tbody.sum td{border-bottom:none;padding:4px 8px;color:#333}
.tb tbody.sum tr.f td{padding-top:8px}
.tb tbody.sum tr.v td{padding-bottom:8px}
.tb tbody.sum tr.g td.k,.tb tbody.sum tr.g td.r{border-top:2px solid #000;padding-top:8px;font-size:14px;font-weight:700;color:#000}
.kv{width:100%;border-collapse:collapse;border-top:1px solid #000}
.kv th{width:104px;text-align:left;font-weight:700;padding:8px;border-bottom:1px solid #666666;white-space:nowrap;vertical-align:top}
.kv td{padding:8px;border-bottom:1px solid #666666;color:#222}
.leg{padding:12px 8px}
.leg-n{font-size:14px;font-weight:700;line-height:1.3;margin-bottom:2px}
.leg-a{color:#222}
.leg-k{color:#333;margin-top:8px}
.leg-d{color:#222;margin-top:2px}
.leg table{border-collapse:collapse;margin-top:4px;width:auto}
.leg th{width:auto;text-align:left;font-weight:700;padding:2px 8px 2px 0;white-space:nowrap}
.leg td{color:#333;padding:2px 16px 2px 0;white-space:nowrap}
.foot{margin-top:24px;text-align:center;font-size:13px;line-height:1.4}
.decl-d{margin-top:8px}
.seal{margin-top:16px}
CSS;
}

/**
 * 팩스로 보낼 때만 덧붙이는 CSS — 팩스 표준 해상도(세로 약 100dpi)에서 12px 보통 굵기 한글은
 * 가로획이 사라져 글자가 깨져 보임(12-16 시험 전송). 글자를 키우고 본문도 SemiBold·검정으로.
 * 인쇄·PDF 저장 화면은 그대로.
 */
function pos_doc_fax_css(): string
{
    return '<style>'
        . '.doc{font-size:14px;color:#000}'
        . '.doc td,.leg-a,.leg-k,.leg-d,.foot{font-weight:600;color:#000}'
        . '.meta td,.box td,.kv td,.leg td,.tb tbody.sum td{color:#000}'
        . '.sec{font-size:16px}.foot{font-size:14px}.leg-n{font-size:16px}'
        . '.tb tbody.sum tr.g td.k,.tb tbody.sum tr.g td.r{font-size:16px}'
        . '</style>';
}

/** 문서 HTML 전체(<html>…). $fontCss = @font-face(화면은 /assets/fonts.css 링크, PDF 는 파일 경로) */
function pos_doc_html(string $type, array $d, string $head = ''): string
{
    $h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
    $dash = fn($v) => trim((string) ($v ?? '')) !== '' ? $h($v) : '-';
    $day = fn(?string $v) => $v ? date('Y.m.d', strtotime($v)) : '-';
    $staffName = '';
    if (!empty($d['created_by'])) {
        $st = db()->prepare('SELECT name FROM users WHERE id = :id');
        $st->execute(['id' => $d['created_by']]);
        $staffName = (string) ($st->fetchColumn() ?: '');
    }
    $box = function (string $title, array $rows) use ($h): string {
        $rows = array_values(array_filter($rows, fn($r) => $r[1] !== null));
        $n = count($rows);
        $o = '<div class="box-h">' . $h($title) . '</div><div class="box"><table>';
        foreach ($rows as $i => [$k, $v]) {
            $cls = trim(($i === 0 ? 'f ' : '') . ($i === $n - 1 ? 'l' : ''));
            $o .= '<tr' . ($cls ? ' class="' . $cls . '"' : '') . '><th>' . $h($k) . '</th><td>' . ($v === '' ? '-' : $h($v)) . '</td></tr>';
        }
        return $o . '</table></div>';
    };
    $two = fn(string $a, string $b) => '<table class="two"><tr><td class="col">' . $a . '</td><td class="gap"></td><td class="col">' . $b . '</td></tr></table>';
    $top = fn(string $title, array $meta) => '<table class="top"><tr><td><div class="ttl">' . $h($title) . '</div></td><td><table class="meta">'
        . implode('', array_map(fn($k, $v) => '<tr><th>' . $h($k) . '</th><td>' . $h($v) . '</td></tr>', array_keys($meta), $meta)) . '</table></td></tr></table>';

    if ($type === 'PO') {
        $body = $top('발주서', ['발주번호' => $d['po_no'], '발주일' => $day($d['created_at']), '견적번호' => '#' . (int) $d['estimate_id']]);
        $body .= $two(
            $box('납품업체', [['상호', (string) $d['vendor_name']], ['담당자', (string) ($d['vendor_contact'] ?? '')], ['전화', (string) ($d['vendor_phone'] ?? '')], ['팩스', (string) ($d['vendor_fax'] ?? '')]]),
            $box('발주자', [['상호', POS_COMPANY_NAME], ['담당자', $staffName], ['전화', POS_COMPANY_PHONE], ['주소', POS_COMPANY_ADDRESS]])
        );
        $rows = '';
        foreach ($d['items'] as $i => $it) {
            $rows .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($it['product_name']) . '</td><td>' . $dash(str_replace('*', '×', (string) $it['spec'])) . '</td><td class="c">' . $dash($it['unit'])
                . '</td><td class="r">' . number_format((int) $it['quantity']) . '</td><td class="r">' . pos_won((int) $it['purchase_unit_price']) . '</td><td class="r">' . pos_won((int) $it['line_amount']) . '</td></tr>';
        }
        $supply = (int) $d['supply_amount'];
        $vat = (int) $d['vat_amount'];
        $body .= '<div class="sec">발주 품목</div><table class="tb"><thead><tr><th style="width:40px" class="c">No</th><th>품목명</th><th style="width:150px">규격</th><th style="width:48px" class="c">단위</th><th style="width:56px" class="r">수량</th><th style="width:96px" class="r">매입 단가</th><th style="width:104px" class="r">금액</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody><tbody class="sum">'
            . '<tr class="f"><td colspan="4"></td><td class="k" colspan="2">공급가액</td><td class="r">' . pos_won($supply) . '</td></tr>'
            . '<tr class="v"><td colspan="4"></td><td class="k" colspan="2">부가세 (10%)</td><td class="r">' . pos_won($vat) . '</td></tr>'
            . '<tr class="g"><td colspan="4"></td><td class="k" colspan="2">합계</td><td class="r">' . pos_won($supply + $vat) . '</td></tr></tbody></table>';
        // 배차 정보: 같은 업체 송장이 있으면 그 차량
        $veh = '';
        $st = db()->prepare("SELECT vehicles FROM shipments WHERE purchase_order_id = :id AND status <> 'CANCELED' ORDER BY id DESC LIMIT 1");
        $st->execute(['id' => $d['id']]);
        $vj = $st->fetchColumn();
        if ($vj) { $veh = '당사에서 지정한 화물차(' . pos_vehicles_text(json_decode((string) $vj, true) ?: []) . ')로 운송할 예정입니다.'; }
        $kv = [['출고 요청 일시', pos_dt_show($d['out_requested_at'])], ['납품 요청 일시', pos_dt_show($d['delivery_at'])], ['납품 장소', (string) ($d['delivery_place'] ?? '')]];
        if ($veh !== '') { $kv[] = ['배차 정보', $veh]; }
        $kv[] = ['요청사항', (string) ($d['request_memo'] ?? '')];
        $body .= '<div class="sec">출고 및 납품 정보</div><table class="kv">';
        foreach ($kv as [$k, $v]) { $body .= '<tr><th>' . $h($k) . '</th><td>' . ($v === '' || $v === '-' ? '-' : nl2br($h($v))) . '</td></tr>'; }
        $body .= '</table><div class="foot">위와 같이 발주합니다.<div class="decl-d">' . $day($d['created_at']) . '</div><div class="seal">' . $h(POS_COMPANY_NAME) . '</div></div>';
    } else {
        $poNo = '-';
        if (!empty($d['purchase_order_id'])) {
            $st = db()->prepare('SELECT po_no FROM purchase_orders WHERE id = :id');
            $st->execute(['id' => $d['purchase_order_id']]);
            $poNo = (string) ($st->fetchColumn() ?: '-');
        }
        $body = $top('배송의뢰서', ['송장번호' => $d['ship_no'], '작성일' => $day($d['created_at']), '발주번호' => $poNo]);
        $body .= $two(
            $box('운송업체', [['상호', (string) $d['carrier_name']], ['담당자', (string) ($d['carrier_contact'] ?? '')], ['전화', (string) ($d['carrier_phone'] ?? '')]]),
            $box('의뢰자', [['상호', POS_COMPANY_NAME], ['담당자', $staffName], ['전화', POS_COMPANY_PHONE]])
        );
        $leg = fn(string $t, $name, $addr, string $k, $at, $who, $tel) => '<div class="box-h">' . $h($t) . '</div><div class="leg"><div class="leg-n">' . $dash($name) . '</div><div class="leg-a">' . $dash($addr)
            . '</div><div class="leg-k">' . $h($k) . '</div><div class="leg-d">' . $h(pos_dt_show($at)) . '</div><table><tr><th>담당자</th><td>' . $dash($who) . '</td><th>전화</th><td>' . $dash($tel) . '</td></tr></table></div>';
        $body .= '<div class="sec">운송 정보</div>' . str_replace('class="two"', 'class="two" style="margin-top:0"', $two(
            $leg('상차지', $d['load_name'], $d['load_address'], '상차 일시', $d['load_at'], $d['load_contact'], $d['load_phone']),
            $leg('하차지', $d['unload_name'], $d['unload_address'], '하차 일시', $d['unload_at'], $d['unload_contact'], $d['unload_phone'])
        ));
        $vr = '';
        foreach ($d['vehicles'] as $i => $v) {
            $vr .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($v['type'] ?? '') . '</td><td class="c">' . max(1, (int) ($v['count'] ?? 1)) . '</td><td>' . $dash($v['driver'] ?? '') . '</td><td>' . $dash($v['plate'] ?? '') . '</td><td>' . $dash($v['phone'] ?? '') . '</td></tr>';
        }
        $body .= '<div class="sec">배차 정보</div><table class="tb"><thead><tr><th style="width:40px" class="c">No</th><th style="width:120px">차종</th><th style="width:56px" class="c">대수</th><th style="width:120px">기사명</th><th>차량번호</th><th style="width:160px">기사 연락처</th></tr></thead><tbody>' . $vr . '</tbody></table>';
        $ir = '';
        foreach ($d['items'] as $i => $it) {
            $ir .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($it['name']) . '</td><td>' . $dash(str_replace('*', '×', (string) $it['spec'])) . '</td><td class="c">' . $dash($it['unit']) . '</td><td class="r">' . number_format((int) $it['qty'])
                . '</td><td class="r">' . ((int) $it['kg'] > 0 ? number_format((int) $it['kg']) . 'kg' : '-') . '</td></tr>';
        }
        $body .= '<div class="sec">운송 품목</div><table class="tb"><thead><tr><th style="width:40px" class="c">No</th><th>품목명</th><th style="width:150px">규격</th><th style="width:48px" class="c">단위</th><th style="width:56px" class="r">수량</th><th style="width:104px" class="r">품목 중량</th></tr></thead>'
            . '<tbody>' . $ir . '</tbody><tbody class="sum"><tr class="f v"><td colspan="2"></td><td class="k" colspan="3">총중량</td><td class="r">' . number_format((int) $d['total_weight_kg']) . 'kg</td></tr>'
            . '<tr class="g"><td colspan="2"></td><td class="k" colspan="3">운송비 (VAT 별도)</td><td class="r">' . pos_won((int) $d['confirmed_freight']) . '</td></tr></tbody></table>';
        $req = [];
        if (trim((string) ($d['load_method'] ?? '')) !== '') { $req[] = ['상차 방법', (string) $d['load_method']]; }
        if (trim((string) ($d['unload_method'] ?? '')) !== '') { $req[] = ['하차 방법', (string) $d['unload_method']]; }
        $req[] = ['요청사항', (string) ($d['request_memo'] ?? '')];
        $body .= '<div class="sec">운송 요청사항</div><table class="kv">';
        foreach ($req as [$k, $v]) { $body .= '<tr><th>' . $h($k) . '</th><td>' . (trim($v) === '' ? '-' : nl2br($h($v))) . '</td></tr>'; }
        $body .= '</table><div class="foot">위와 같이 운송을 의뢰합니다.<div class="decl-d">' . $day($d['created_at']) . '</div><div class="seal">' . $h(POS_COMPANY_NAME) . '</div></div>';
    }
    $title = $type === 'PO' ? '발주서 ' . $d['po_no'] : '배송의뢰서 ' . $d['ship_no'];
    return '<!DOCTYPE html><html lang="ko"><head><meta charset="utf-8"><title>' . $h($title) . '</title>'
        . '<style>' . pos_doc_css() . '</style>' . $head . '</head><body><div class="doc">' . $body . '</div></body></html>';
}
