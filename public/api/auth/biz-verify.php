<?php
declare(strict_types=1);
/**
 * POST /api/auth/biz-verify.php — 기업회원 가입 1단계 '사업자 확인'(마스터님 12-18)
 *
 * 입력(JSON): b_no(하이픈 허용), ceo(대표자명), open_date(YYYYMMDD)
 * 응답: 항상 HTTP 200 + {"ok":bool, "result":ok|format|ceo|date|closed|suspended|mismatch|error|too_many, "message":…, "tax_type"?}
 *       (닷홈이 4xx 본문을 바꾸므로 register.php 와 같은 방식)
 * 성공하면 세션에 확인 결과를 두고, 가입 API(register.php)가 그 값으로 저장한다.
 * 국세청 조회가 안 되면 result=error → 화면은 가입을 진행하지 않는다(마스터님 12-18 '조회 안 될 때 가입 막기').
 */

require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/biz_verify.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'result' => 'error', 'message' => '허용되지 않는 메서드입니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
$no   = (string) ($body['b_no'] ?? '');
$ceo  = (string) ($body['ceo'] ?? '');
$open = (string) ($body['open_date'] ?? '');

$reply = static function (string $result, array $extra = []): never {
    echo json_encode(['ok' => $result === 'ok', 'result' => $result, 'message' => BIZ_VERIFY_MSG[$result] ?? BIZ_VERIFY_MSG['error']] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
};

biz_verify_forget();   // 새로 확인하면 이전 확인은 버린다

$bad = biz_verify_input_error($no, $ceo, $open);
if ($bad !== null) {
    $reply($bad);
}
if (!biz_verify_rate_ok((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
    $reply('too_many');
}

$bNo  = biz_digits($no);
$name = (string) biz_ceo_name($ceo);
$date = (string) biz_open_date($open);
$res  = biz_verify_call($bNo, $name, $date);
if ($res['result'] === 'ok') {
    biz_verify_remember($bNo, $name, $date, (string) ($res['tax_type'] ?? ''));
    $reply('ok', ['tax_type' => (string) ($res['tax_type'] ?? ''), 'b_no' => biz_no_format($bNo)]);
}
$reply($res['result'], isset($res['end_dt']) ? ['end_dt' => (string) $res['end_dt']] : []);
