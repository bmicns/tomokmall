<?php
declare(strict_types=1);
/**
 * 발주서·배송의뢰서 팩스 보내기(팝빌) — 직원 견적 상세 [전송하기]·[전송 내역]
 *  1) 문서 HTML(app/po_doc.php) → 서버 PDF(app/pdf.php, dompdf)
 *  2) 팝빌로 접수(app/popbill_fax.php) → doc_send_logs 에 접수번호 기록, 문서 상태 SENT
 *  3) 보낸 PDF 는 app/cache/fax-docs/<기록 id>.pdf 에 그대로 보관(다시 보내기·확인용, 웹에서 직접 열 수 없음)
 *  4) [전송 내역]을 열 때 아직 결과가 없는 기록을 팝빌에 조회해 성공·실패로 바꿈
 */

require_once __DIR__ . '/po_doc.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/popbill_fax.php';

const POS_FAX_DIR = __DIR__ . '/cache/fax-docs';

/** 문서 1장 팩스 전송 → ['ok'=>true] 또는 ['ok'=>false,'error'=>…] */
function pos_fax_send(string $type, array $doc, int $staffId): array
{
    if (!popbill_fax_ready()) {
        return ['ok' => false, 'error' => '팩스 연동 설정(팝빌 인증키와 발신번호)이 아직 되지 않아 전송할 수 없습니다. 인쇄해서 보내 주세요.'];
    }
    $to     = (string) ($type === 'PO' ? ($doc['vendor_fax'] ?? '') : ($doc['carrier_fax'] ?? ''));
    $toName = (string) ($type === 'PO' ? ($doc['vendor_name'] ?? '') : ($doc['carrier_name'] ?? ''));
    if (popbill_fax_number($to) === '') {
        return ['ok' => false, 'error' => ($type === 'PO' ? '납품업체' : '운송업체') . ' 팩스 번호가 없거나 올바르지 않습니다. 업체 정보를 확인해 주세요.'];
    }
    $no    = (string) ($type === 'PO' ? $doc['po_no'] : $doc['ship_no']);
    $title = ($type === 'PO' ? '발주서 ' : '배송의뢰서 ') . $no;
    try {
        $html = pos_doc_html($type, $doc, pdf_head());
        $pdf = pdf_render($html);                    // 보낸 문서 보관용(인쇄본과 같음)
        $pages = pdf_render_fax_images($html);       // 팩스로 보내는 것 = 팩스 규격(1728×2292) 흑백 그림(글자 깨짐·털 방지, 12-16)
    } catch (\Throwable $e) {
        error_log('[po-fax] pdf: ' . $e->getMessage());
        return ['ok' => false, 'error' => '팩스로 보낼 PDF 를 만들지 못했습니다. 잠시 후 다시 시도해 주세요.'];
    }

    $pdo = db();
    $pdo->prepare('INSERT INTO doc_send_logs (doc_type, doc_id, method, to_number, result, sent_by) VALUES (:t, :d, \'FAX\', :n, \'REQUESTED\', :u)')
        ->execute(['t' => $type, 'd' => (int) $doc['id'], 'n' => popbill_fax_number($to), 'u' => $staffId]);
    $logId = (int) $pdo->lastInsertId();

    $files = [];
    foreach ($pages as $i => $png) {
        $files[] = ['fileName' => $title . (count($pages) > 1 ? '-' . ($i + 1) : '') . '.png', 'fileData' => $png];
    }
    $r = popbill_fax_send($files, $to, $toName, $title, 'TM' . $type . $logId . '-' . date('ymdHis'));
    if (!$r['ok']) {
        $pdo->prepare("UPDATE doc_send_logs SET result = 'FAIL', result_message = :m, completed_at = NOW() WHERE id = :id")
            ->execute(['m' => mb_substr($r['error'], 0, 255), 'id' => $logId]);
        return $r;
    }
    $pdo->prepare('UPDATE doc_send_logs SET receipt_num = :r WHERE id = :id')->execute(['r' => $r['receipt_num'], 'id' => $logId]);
    $pdo->prepare('UPDATE ' . ($type === 'PO' ? 'purchase_orders' : 'shipments') . " SET status = 'SENT' WHERE id = :id")
        ->execute(['id' => (int) $doc['id']]);

    // 보낸 문서 보관: 인쇄본 PDF + 실제로 팩스에 보낸 쪽 그림(실패해도 전송은 된 것 — 로그만)
    if (is_dir(POS_FAX_DIR) || @mkdir(POS_FAX_DIR, 0775, true)) {
        $saved = @file_put_contents(POS_FAX_DIR . '/' . $logId . '.pdf', $pdf) !== false;
        foreach ($pages as $i => $png) {
            $saved = @file_put_contents(POS_FAX_DIR . '/' . $logId . '-' . ($i + 1) . '.png', $png) !== false && $saved;
        }
        if (!$saved) { error_log('[po-fax] 보낸 문서 보관 실패: log ' . $logId); }
    }
    return ['ok' => true];
}

/** 결과가 아직 없는 전송 기록을 팝빌에 조회해 갱신 */
function pos_fax_refresh(string $type, int $docId): void
{
    if (!popbill_fax_ready()) { return; }
    $st = db()->prepare("SELECT id, receipt_num FROM doc_send_logs WHERE doc_type = :t AND doc_id = :d AND result = 'REQUESTED' AND receipt_num IS NOT NULL ORDER BY id DESC LIMIT 5");
    $st->execute(['t' => $type, 'd' => $docId]);
    foreach ($st->fetchAll() as $l) {
        $r = popbill_fax_detail((string) $l['receipt_num']);
        if (!$r) { continue; }
        if ($r['result'] === 'REQUESTED') {   // 아직 끝나지 않음 — 상태값만 남김
            db()->prepare('UPDATE doc_send_logs SET result_message = :m WHERE id = :id')->execute(['m' => $r['message'], 'id' => (int) $l['id']]);
            continue;
        }
        db()->prepare('UPDATE doc_send_logs SET result = :r, result_code = :c, result_message = :m, completed_at = NOW() WHERE id = :id')
            ->execute(['r' => $r['result'], 'c' => $r['code'], 'm' => $r['message'], 'id' => (int) $l['id']]);
    }
}
