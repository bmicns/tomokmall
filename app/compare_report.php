<?php
declare(strict_types=1);
/**
 * 비교견적 오류 신고(마스터님 12-10 — 시안 1안): 비교 결과 아래 [오류 신고하기] → 시트에서 품목 여러 개·다른 점 1개('기타'면 200자 글) → compare_reports 표.
 *
 *  - 회원만(비교견적이 회원 전용), 본인 상담 키의 비교 결과만. 화면이 보낸 값은 '어느 줄인지'만 쓰고, 저장하는 품목은 상담 로그(chat_logs)에서 다시 꺼낸다.
 *  - 가격은 저장하지 않는다(P0-4 — 단가는 chat_log_id 로 상담 로그에서 봄). '기타' 글의 전화·이메일 모양은 지운다.
 *  - 보관: 1년(app/chat_guest.php 정리), 탈퇴 때 user_id 만 비움(app/privacy.php). 관리자 화면은 없음(지시 밖) — 주 1회 비교견적 분석이 읽는다.
 *
 *  cmp_report_reason_ok()  — 다른 점 코드 확인 (순수 함수)
 *  cmp_report_memo()       — '기타' 글 다듬기 (순수 함수)
 *  cmp_report_pick()       — 비교 결과 이벤트 + 고른 줄 → 저장할 품목 (순수 함수)
 *  cmp_report_find_log()   — 이 회원·상담 키의 최근 비교 결과 중 고른 줄이 모두 맞는 것 (DB 읽기)
 *  cmp_report_save()       — 저장 (DB 쓰기)
 */

require_once __DIR__ . '/quick_photo.php';   // quick_photo_scrub (전화·이메일 모양 지움)

const CMP_REPORT_REASONS  = ['read' => '품목명·규격을 잘못 읽었어요', 'num' => '수량·단가를 잘못 읽었어요', 'match' => '다른 제품이 찾아졌어요', 'etc' => '기타'];
const CMP_REPORT_MEMO_MAX = 200;
const CMP_REPORT_MAX_ITEMS = 10;   // 비교견적 한 장 최대 품목 수(CMP_MAX_ITEMS)와 같음
const CMP_REPORT_LOG_SCAN = 20;    // 고른 줄을 찾을 때 살펴볼 최근 비교 결과 수

function cmp_report_reason_ok(string $reason): bool
{
    return isset(CMP_REPORT_REASONS[$reason]);
}

/** '기타'일 때만 글을 남김 — 앞뒤 공백·줄바꿈 정리, 전화·이메일 모양 지움, 200자 */
function cmp_report_memo(string $reason, string $memo): string
{
    if ($reason !== 'etc') { return ''; }
    $memo = trim((string) preg_replace('/\s+/u', ' ', quick_photo_scrub($memo)));
    return mb_substr($memo, 0, CMP_REPORT_MEMO_MAX);
}

/**
 * 비교 결과(compare_quote 이벤트) + 고른 줄 [{kind:'row'|'miss', i, name}] → 저장할 품목. 한 줄이라도 맞지 않으면(이름이 다름·없는 줄) null.
 * @return list<array{kind:string,name:string,spec:string,qty:float|null,unit:string,product_id:int|null,our_name:string|null}>|null
 */
function cmp_report_pick(array $ev, array $sel): ?array
{
    if (($ev['type'] ?? '') !== 'compare_quote' || !$sel || count($sel) > CMP_REPORT_MAX_ITEMS) { return null; }
    $out = [];
    $seen = [];
    foreach ($sel as $s) {
        if (!is_array($s)) { return null; }
        $kind = ($s['kind'] ?? '') === 'miss' ? 'miss' : (($s['kind'] ?? '') === 'row' ? 'row' : '');
        $i = $s['i'] ?? null;
        if ($kind === '' || !is_int($i) || $i < 0 || isset($seen[$kind . $i])) { return null; }
        $r = $ev[$kind === 'row' ? 'rows' : 'miss'][$i] ?? null;
        if (!is_array($r) || (string) ($r['name'] ?? '') !== (string) ($s['name'] ?? '')) { return null; }
        $seen[$kind . $i] = true;
        $out[] = [
            'kind'       => $kind,
            'name'       => (string) $r['name'],
            'spec'       => (string) ($r['spec'] ?? ''),
            'qty'        => is_numeric($r['qty'] ?? null) ? (float) $r['qty'] : null,
            'unit'       => (string) ($r['unit'] ?? ''),
            'product_id' => $kind === 'row' ? (int) ($r['product_id'] ?? 0) : null,
            'our_name'   => $kind === 'row' ? (string) ($r['our_name'] ?? '') : null,
        ];
    }
    return $out;
}

/** 이 표가 있는지(SQL 반영 전이면 신고를 받지 않음) */
function cmp_report_ready(PDO $pdo): bool
{
    static $ok = null;
    if ($ok === null) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
        $st->execute(['t' => 'compare_reports']);
        $ok = (int) $st->fetchColumn() > 0;
    }
    return $ok;
}

/** 이 회원·상담 키의 최근 비교 결과 중 고른 줄이 모두 맞는 것 → [chat_log_id, 품목] 또는 null */
function cmp_report_find_log(PDO $pdo, string $sid, int $uid, array $sel): ?array
{
    $st = $pdo->prepare(
        "SELECT id, events_json FROM chat_logs WHERE session_key = :sid AND user_id = :uid AND tools_json LIKE '%compare_quote%'
          ORDER BY id DESC LIMIT " . CMP_REPORT_LOG_SCAN
    );
    $st->execute(['sid' => $sid, 'uid' => $uid]);
    foreach ($st->fetchAll() as $row) {
        $events = json_decode((string) $row['events_json'], true);
        foreach (is_array($events) ? $events : [] as $ev) {
            $items = is_array($ev) ? cmp_report_pick($ev, $sel) : null;
            if ($items !== null) { return [(int) $row['id'], $items]; }
        }
    }
    return null;
}

function cmp_report_save(PDO $pdo, int $uid, string $sid, int $logId, string $reason, string $memo, array $items): int
{
    $st = $pdo->prepare(
        'INSERT INTO compare_reports (user_id, session_key, chat_log_id, reason, memo, items_json) VALUES (:u, :s, :l, :r, :m, :i)'
    );
    $st->execute(['u' => $uid, 's' => $sid, 'l' => $logId, 'r' => $reason, 'm' => $memo === '' ? null : $memo,
        'i' => json_encode($items, JSON_UNESCAPED_UNICODE)]);
    return (int) $pdo->lastInsertId();
}
