<?php
declare(strict_types=1);
/**
 * 팝빌 e-팩스(마스터님 12-11 확정, 12-15 연동 코드) — 발주서·배송의뢰서 PDF 를 팩스로 보내고 결과를 조회한다.
 * SDK: app/vendor/linkhub/popbill(linkhub/popbill 1.68.2, MIT) — 가져온 버전은 app/vendor/VENDORS.md
 *
 * 설정(/app/.env — 키는 getenv() 로만, 코드·로그에 남기지 않음):
 *   POPBILL_LINK_ID      연동 신청으로 받은 LinkID
 *   POPBILL_SECRET_KEY   SecretKey
 *   POPBILL_CORP_NUM     팝빌 회원 사업자번호(숫자 10자리)
 *   POPBILL_FAX_SENDER   팩스 발신번호(팝빌에 등록한 번호)
 *   POPBILL_USER_ID      (선택) 팝빌 회원 아이디
 *   POPBILL_IS_TEST      1 = 팝빌 테스트 환경(기본), 0 = 운영. 테스트 환경은 실제 팩스가 가지 않는다
 *
 * 결과 코드(팝빌 문서 '팩스 상태'): state 0 접수 · 1 변환중 · 2 전송중 · 3 완료 · 4 취소,
 * state 3 일 때 result 100 = 성공, 그 밖 = 실패(503 통화중, 504 잘못된 번호, 505 응답 없음, 508·513 결번 등).
 */

require_once __DIR__ . '/vendor/autoload.php';

/** 설정값(없으면 '') */
function popbill_cfg(string $key): string
{
    return trim((string) (getenv($key) ?: ''));
}

/** 키·사업자번호·발신번호가 모두 있는지 — 없으면 전송 버튼은 안내만 */
function popbill_fax_ready(): bool
{
    return popbill_cfg('POPBILL_LINK_ID') !== '' && popbill_cfg('POPBILL_SECRET_KEY') !== ''
        && popbill_corp_num() !== '' && popbill_fax_number(popbill_cfg('POPBILL_FAX_SENDER')) !== '';
}

function popbill_is_test(): bool
{
    return popbill_cfg('POPBILL_IS_TEST') !== '0';
}

function popbill_corp_num(): string
{
    $n = preg_replace('/\D/', '', popbill_cfg('POPBILL_CORP_NUM'));
    return strlen((string) $n) === 10 ? (string) $n : '';
}

/** 팩스 번호 정리: 숫자만, 8~12자리가 아니면 '' */
function popbill_fax_number(string $v): string
{
    $n = (string) preg_replace('/\D/', '', $v);
    return preg_match('/^\d{8,12}$/', $n) ? $n : '';
}

/** SDK 객체(요청마다 새로) */
function popbill_fax_service(): \Linkhub\Popbill\PopbillFax
{
    $svc = new \Linkhub\Popbill\PopbillFax(popbill_cfg('POPBILL_LINK_ID'), popbill_cfg('POPBILL_SECRET_KEY'));
    $svc->IsTest(popbill_is_test());
    $svc->IPRestrictOnOff(true);
    $svc->UseStaticIP(false);
    $svc->UseLocalTimeYN(true);
    return $svc;
}

/** 팝빌 오류 → 직원에게 보일 문장(코드는 로그에만) */
function popbill_error_text(\Throwable $e): string
{
    error_log('[popbill] ' . get_class($e) . ' ' . $e->getCode() . ': ' . $e->getMessage());
    if ($e instanceof \Linkhub\Popbill\PopbillException || $e instanceof \Linkhub\LinkhubException) {
        return '팩스를 접수하지 못했습니다. (' . $e->getMessage() . ')';
    }
    return '팩스 서버에 연결하지 못했습니다. 잠시 후 다시 시도해 주세요.';
}

/**
 * 파일(쪽 그림 여러 장 또는 PDF)을 팩스 한 건으로 보냄 → ['ok'=>true,'receipt_num'=>…] 또는 ['ok'=>false,'error'=>…]
 * $files: [['fileName'=>…, 'fileData'=>바이트], …] — 팝빌 한 번에 20개까지
 * $requestNum: 우리 쪽 요청 번호(중복 전송 방지, 영문·숫자·-·_ 36자까지)
 */
function popbill_fax_send(array $files, string $to, string $toName, string $title, string $requestNum): array
{
    if (!popbill_fax_ready()) {
        return ['ok' => false, 'error' => '팩스 연동 설정(팝빌 인증키와 발신번호)이 아직 되지 않았습니다.'];
    }
    $num = popbill_fax_number($to);
    if ($num === '') { return ['ok' => false, 'error' => '받는 곳 팩스 번호가 올바르지 않습니다.']; }
    try {
        $receipt = popbill_fax_service()->SendFAXBinary(
            popbill_corp_num(),
            popbill_fax_number(popbill_cfg('POPBILL_FAX_SENDER')),
            [['rcv' => $num, 'rcvnm' => mb_substr($toName, 0, 30)]],
            array_slice($files, 0, 20),
            null,
            popbill_cfg('POPBILL_USER_ID') ?: null,
            mb_substr(defined('SITE_COMPANY_NAME') ? SITE_COMPANY_NAME : '', 0, 30) ?: null,
            false,
            mb_substr($title, 0, 50),
            substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $requestNum), 0, 36) ?: null
        );
        return ['ok' => true, 'receipt_num' => (string) $receipt];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => popbill_error_text($e)];
    }
}

/** 팝빌 결과 → 우리 상태. 아직 끝나지 않았으면 null */
function popbill_fax_result_map(int $state, int $result): ?array
{
    if ($state === 4) { return ['FAIL', (string) $result, '전송 취소']; }
    if ($state !== 3) { return null; }
    if ($result === 100) { return ['SUCCESS', '100', '전송 성공']; }
    $msg = [503 => '통화중', 504 => '잘못된 수신번호', 505 => '응답 없음', 506 => '수화기 들었음(확인 불가)',
            508 => '콜 혼잡 또는 결번', 513 => '수신번호 결번', 517 => '음성 감지(확인 불가)'][$result] ?? '전송 실패';
    return ['FAIL', (string) $result, $msg];
}

/**
 * 접수번호로 결과 조회 → ['result'=>'SUCCESS'|'FAIL'|'REQUESTED', 'code'=>…, 'message'=>…] 또는 null(설정 없음)
 * 끝나지 않았거나 조회에 실패하면 result 'REQUESTED' + 팝빌 상태값·오류를 message 에 담는다(12-16 — '전송 중'이 길 때 원인 확인용)
 */
function popbill_fax_detail(string $receiptNum): ?array
{
    if (!popbill_fax_ready() || $receiptNum === '') { return null; }
    try {
        $list = popbill_fax_service()->GetFaxDetail(popbill_corp_num(), $receiptNum, popbill_cfg('POPBILL_USER_ID') ?: null);
    } catch (\Throwable $e) {
        error_log('[popbill] detail ' . $e->getCode() . ': ' . $e->getMessage());
        return ['result' => 'REQUESTED', 'code' => null, 'message' => mb_substr('조회 오류 ' . $e->getCode() . ': ' . $e->getMessage(), 0, 200)];
    }
    $s = $list[0] ?? null;
    if (!$s) { return ['result' => 'REQUESTED', 'code' => null, 'message' => '조회 결과 없음']; }
    $m = popbill_fax_result_map((int) $s->state, (int) $s->result);
    if ($m) { return ['result' => $m[0], 'code' => $m[1], 'message' => $m[2]]; }
    return ['result' => 'REQUESTED', 'code' => null, 'message' => '팝빌 상태 ' . (int) $s->state . ' 결과 ' . (int) $s->result . ' (' . date('H:i:s') . ' 조회)'];
}
