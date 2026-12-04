<?php
declare(strict_types=1);
/**
 * 견적서 유효기간 자동 만료 (사용자 요청 2026-12-04)
 *
 * 직원이 발송한 견적서(SENT)는 발행일부터 7일까지 유효하다(견적서 화면 '유효기간 YYYY-MM-DD까지 (발행일부터 7일)').
 * 그 날짜가 지나면(발행일 + 8일 0시부터) 상태를 '기간 만료'(EXPIRED)로 바꾼다.
 *  - 닷홈에는 예약 실행(cron)이 없어 견적 화면을 열 때 실행한다(요청마다 한 번, 바꿀 행이 없으면 아무 일도 안 함).
 *  - 가상계좌를 발급받아 입금을 기다리는 견적은 바꾸지 않는다(입금되면 결제 완료로 처리돼야 함).
 *    결제창만 열고 그만둔 견적은 만료된다. 만료 직전에 결제창에서 결제가 끝나면 완료로 바뀐다(payment.php).
 *  - 날짜는 DB 시계로 계산한다(sent_at 을 NOW() 로 넣은 같은 시계 — PHP·DB 시간대 차이 없음).
 *  - 금액·가격 칸은 건드리지 않는다(상태 칸만).
 */

require_once __DIR__ . '/payment.php';   // payment_schema_ready — orders.estimate_id 칸이 있을 때만 입금 대기 확인

const ESTIMATE_VALID_DAYS = 7;

/** 유효기간이 지난 발송 견적을 '기간 만료'로. 바꾼 행 수를 돌려준다(실패해도 화면은 그대로). */
function estimate_expire_sent(): int
{
    static $done = false;
    if ($done) { return 0; }
    $done = true;
    $pdo = db();
    if (!$pdo) { return 0; }
    try {
        $sql = "UPDATE estimates SET status = 'EXPIRED'
                 WHERE status = 'SENT' AND sent_at IS NOT NULL AND sent_at < (CURDATE() - INTERVAL " . ESTIMATE_VALID_DAYS . " DAY)";
        if (payment_schema_ready()) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM orders o JOIN payments p ON p.order_id = o.id
                                      WHERE o.estimate_id = estimates.id AND o.status = 'PENDING'
                                        AND p.status = 'READY' AND p.raw_response LIKE '%VIRTUAL_ACCOUNT_ISSUED%')";
        }
        $st = $pdo->prepare($sql);
        $st->execute();
        return $st->rowCount();
    } catch (\Throwable $e) {
        error_log('[estimate_expire] ' . $e->getMessage());
        return 0;
    }
}
