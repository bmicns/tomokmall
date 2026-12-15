<?php
declare(strict_types=1);
/**
 * 견적서 A4 문서 HTML(고객 마이페이지 [견적서 출력] — 인쇄·PDF 저장이 같은 HTML, 12-15 마스터님 요청)
 * 시안: 담당자 확정 전 = '견적서 A4(After)'(예상 운반비 미산정·예상 견적금액), 확정 뒤(SENT·APPROVED) = 'EstDocAfter2'(운반비·견적금액).
 * 금액은 화면(my-estimate.php)과 같은 값 — payment_load_estimate()·estimate_amount_summary() 그대로 쓰고 새로 계산하지 않는다.
 * 배치는 표(table)만(dompdf). CSS 는 발주서·배송의뢰서와 같은 인쇄·팩스 문서 CSS(pos_doc_css) + 합계 아래 안내.
 * 필요: app/layout.php(SITE_COMPANY_*), app/payment.php, app/estimate.php
 */

require_once __DIR__ . '/po_doc.php';

/** $data = payment_load_estimate() 결과 */
function est_doc_html(array $data, string $head = ''): string
{
    $h    = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
    $won  = fn(int $v) => number_format($v) . '원';
    $est  = $data['estimate'];
    $amt  = $data['amount'];
    $confirmed = in_array((string) $est['status'], ['SENT', 'APPROVED'], true);
    $corp = ($data['owner_role'] ?? '') === 'corporate';

    $sentTs = !empty($est['sent_at']) ? strtotime((string) $est['sent_at']) : false;
    $baseTs = $sentTs ?: (strtotime((string) ($est['created_at'] ?? '')) ?: time());
    $reqAt  = (string) ($est['requested_delivery_at'] ?? '');
    if ($reqAt !== '' && ($t = strtotime($reqAt))) {
        $reqShow = date(date('H:i', $t) === '00:00' ? 'Y.m.d' : 'Y.m.d H:i', $t);
    } else {
        $rd = (string) ($est['requested_date'] ?? '');
        $reqShow = $rd !== '' && ($t = strtotime($rd)) ? date('Y.m.d', $t) : '미정';
    }

    $meta = ['견적번호' => '#' . (int) $est['id'], '견적일' => date('Y.m.d', $baseTs), '유효기간' => date('Y.m.d', strtotime('+7 days', $baseTs)) . '까지'];
    $body = '<table class="top"><tr><td><div class="ttl">견적서</div></td><td style="text-align:right"><table class="meta">'
        . implode('', array_map(fn($k, $v) => '<tr><th>' . $h($k) . '</th><td>' . $h($v) . '</td></tr>', array_keys($meta), $meta)) . '</table></td></tr></table>';

    $box = function (string $title, array $rows) use ($h): string {
        $o = '<div class="box"><div class="box-h">' . $h($title) . '</div><table>';
        $n = count($rows);
        foreach (array_values($rows) as $i => [$k, $v]) {
            $cls = trim(($i === 0 ? 'f' : '') . ' ' . ($i === $n - 1 ? 'l' : ''));
            $o .= '<tr' . ($cls ? ' class="' . $cls . '"' : '') . '><th>' . $h($k) . '</th><td>' . (trim((string) $v) === '' ? '-' : $h($v)) . '</td></tr>';
        }
        return $o . '</table></div>';
    };
    $body .= '<table class="two"><tr><td class="col">'
        . $box('고객', [[$corp ? '담당자' : '고객명', $est['customer_name'] ?? ''], ['전화', $est['phone'] ?? ''], ['이메일', $est['email'] ?? ''], ['현장 주소', $est['site_address'] ?? '']])
        . '</td><td class="gap"></td><td class="col">'
        . $box('공급자', [['상호', SITE_COMPANY_NAME], ['대표이사', '김동의'], ['전화', SITE_CONTACT_PHONE], ['이메일', SITE_CONTACT_EMAIL]])
        . '</td></tr></table>';

    $rows = '';
    $inquiry = false;
    foreach ($data['items'] as $i => $it) {
        $raw = trim((string) ($it['spec'] ?? ''));
        $sp  = parse_spec_field($raw);
        $spec = $sp['spec'] !== '' ? spec_size_label($raw) : ($raw !== '' && !str_contains($raw, ':') ? $raw : '');
        $unit = unit_display_label($sp['unit']);
        $pu = (int) $it['pay_unit'];
        if ($pu <= 0) { $inquiry = true; }
        $rows .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($it['name'] ?? '') . '</td><td>' . ($spec !== '' ? $h($spec) : '-') . '</td><td class="c">' . ($unit !== '' ? $h($unit) : '-')
            . '</td><td class="r">' . number_format((int) $it['quantity']) . '</td><td class="r">' . ($pu > 0 ? $won($pu) : '가격 문의') . '</td><td class="r">'
            . ((int) $it['pay_subtotal'] > 0 ? $won((int) $it['pay_subtotal']) : '-') . '</td></tr>';
    }
    $sum = fn(string $k, string $v, string $cls = '') => '<tr' . ($cls ? ' class="' . $cls . '"' : '') . '><td colspan="3"></td><td class="k" colspan="3">' . $k . '</td><td class="r">' . $h($v) . '</td></tr>';
    if ($confirmed) {
        $sums = $sum('상품 합계 (부가세 별도)', $won($amt['goods']), 'f')
            . $sum('운반비 (부가세 별도)', $won($amt['shipping']))
            . ($amt['discount'] > 0 ? $sum('할인', '-' . $won($amt['discount'])) : '')
            . $sum('부가세 (10%)', $won($amt['vat']), 'v')
            . $sum('견적금액<small>부가세 및 운반비 포함</small>', $won($amt['final']), 'g');
        $notes = [];
    } else {
        $s = estimate_amount_summary((int) $amt['goods'], null);
        $sums = $sum('상품 합계 (부가세 별도)', $won($amt['goods']), 'f')
            . $sum('예상 운반비 (부가세 별도)', '미산정')
            . $sum('부가세 (10%, 운반비 제외)', $won($s['vat']), 'v')
            . $sum('예상 견적금액<small>부가세 포함, 운반비 제외</small>', $won($s['final']), 'g');
        $notes = ['※ 현재 견적금액에는 운반비가 포함되어 있지 않습니다.', '※ 운반비는 담당자 확인 후 확정됩니다.'];
    }
    if ($inquiry) { $notes[] = "※ '가격 문의' 품목은 금액에 포함되지 않았으며, 담당자가 별도로 안내드립니다."; }
    $body .= '<div class="sec">견적 품목</div><table class="tb"><thead><tr><th style="width:40px" class="c">No</th><th>품목명</th><th style="width:150px">규격</th><th style="width:48px" class="c">단위</th><th style="width:56px" class="r">수량</th><th style="width:88px" class="r">단가</th><th style="width:96px" class="r">금액</th></tr></thead>'
        . '<tbody>' . $rows . '</tbody><tbody class="sum">' . $sums . '</tbody></table>';
    if ($notes) {
        $body .= '<div class="notes">' . implode('', array_map(fn($n) => '<p>' . $h($n) . '</p>', $notes)) . '</div>';
    }

    $body .= '<div class="sec">견적 조건</div><table class="kv"><tr><th>납품 희망일</th><td>' . $h($reqShow) . '</td></tr>'
        . '<tr><th>유의사항</th><td>상품 재고 및 납품 일정은 주문 전 확인해 주시기 바랍니다.<br>주문은 결제 완료 후 진행됩니다.</td></tr></table>';
    $body .= '<div class="sec">입금 계좌</div><table class="kv"><tr><th>은행명</th><td>하나은행</td></tr><tr><th>계좌번호</th><td>238-910024-56104</td></tr><tr><th>예금주</th><td>(주)비엠아이씨앤에스</td></tr></table>';
    $body .= '<div class="foot"><div>위와 같이 견적합니다.</div><div class="decl-d">' . date('Y.m.d', $baseTs) . '</div><div class="seal">' . $h(SITE_COMPANY_NAME) . '</div></div>';

    $css = pos_doc_css()
        . '.tb tbody.sum td.k small{display:block;font-size:12px;font-weight:400;color:#333;margin:2px 0 0}'
        . '.notes{margin-top:8px;color:#333;line-height:1.5}.notes p{margin:0;padding-left:16px;text-indent:-16px}';
    return '<!DOCTYPE html><html lang="ko"><head><meta charset="utf-8"><title>견적서 #' . (int) $est['id'] . '</title>'
        . '<style>' . $css . '</style>' . $head . '</head><body><div class="doc">' . $body . '</div></body></html>';
}
