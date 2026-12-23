<?php
declare(strict_types=1);
/**
 * 바로빌 e-팩스(마스터님 12-23 — 팝빌에서 변경) — 발주서·배송의뢰서를 팩스로 보내고 결과를 조회한다.
 * 방식: 쪽 그림을 바로빌 파일 서버에 올리고(암호화되는 SFTP 먼저, 안 되면 FTP) SOAP API 로 전송을 요청한다.
 *       접수되면 바로빌이 올린 파일을 지운다. SDK 없이 curl 만 사용.
 * 문서: https://dev.barobill.co.kr/docs/references/팩스전송-API
 *
 * 설정(/app/.env — 키는 getenv() 로만, 코드·로그에 남기지 않음):
 *   BAROBILL_CERT_KEY    연동인증키(테스트용·운영용이 다름)
 *   BAROBILL_CORP_NUM    바로빌 회원 사업자번호(숫자 10자리)
 *   BAROBILL_USER_ID     바로빌 회원 아이디(개발자센터 계정 아님)
 *   BAROBILL_USER_PASS   그 아이디의 비밀번호(파일 서버 접속)
 *   BAROBILL_FAX_SENDER  팩스 발신번호(바로빌에 등록한 번호)
 *   BAROBILL_IS_TEST     1 = 테스트 환경(기본), 0 = 운영
 */

const BAROBILL_NS = 'http://ws.baroservice.com/';

/** 설정값(없으면 '') */
function barobill_cfg(string $key): string
{
    return trim((string) (getenv($key) ?: ''));
}

/** 팩스에 필요한 값이 모두 있는지 — 없으면 전송 버튼은 안내만 */
function barobill_fax_ready(): bool
{
    return barobill_cfg('BAROBILL_CERT_KEY') !== '' && barobill_corp_num() !== ''
        && barobill_cfg('BAROBILL_USER_ID') !== '' && barobill_cfg('BAROBILL_USER_PASS') !== ''
        && barobill_fax_number(barobill_cfg('BAROBILL_FAX_SENDER')) !== '';
}

function barobill_is_test(): bool
{
    return barobill_cfg('BAROBILL_IS_TEST') !== '0';
}

function barobill_corp_num(): string
{
    $n = (string) preg_replace('/\D/', '', barobill_cfg('BAROBILL_CORP_NUM'));
    return strlen($n) === 10 ? $n : '';
}

/** 팩스 번호 정리: 숫자만, 8~12자리가 아니면 '' */
function barobill_fax_number(string $v): string
{
    $n = (string) preg_replace('/\D/', '', $v);
    return preg_match('/^\d{8,12}$/', $n) ? $n : '';
}

/** SOAP 요청 본문. 값이 배열이면 string 목록(ArrayOfString) */
function barobill_soap_body(string $op, array $args): string
{
    $esc = static fn($v): string => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $xml = '';
    foreach ($args as $k => $v) {
        $xml .= "<$k>" . (is_array($v) ? implode('', array_map(static fn($s) => '<string>' . $esc($s) . '</string>', $v)) : $esc($v)) . "</$k>";
    }
    return '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
        . "<$op xmlns=\"" . BAROBILL_NS . "\">$xml</$op></soap:Body></soap:Envelope>";
}

/** SOAP 응답에서 이름들의 값 읽기 → ['이름' => 글자|null] */
function barobill_soap_values(string $xml, array $names): array
{
    $out = array_fill_keys($names, null);
    $d = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $ok = $xml !== '' && $d->loadXML($xml, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($old);
    if (!$ok) { return $out; }
    foreach ($names as $n) {
        $el = $d->getElementsByTagNameNS(BAROBILL_NS, $n)->item(0);
        if ($el) { $out[$n] = trim($el->textContent); }
    }
    return $out;
}

/** 바로빌 팩스 API 호출 → 응답 XML. 연결 실패·HTTP 오류는 예외 */
function barobill_call(string $op, array $args): string
{
    $c = curl_init('https://' . (barobill_is_test() ? 'testws' : 'ws') . '.baroservice.com/FAX.asmx');
    curl_setopt_array($c, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "' . BAROBILL_NS . $op . '"'],
        CURLOPT_POSTFIELDS     => barobill_soap_body($op, ['CERTKEY' => barobill_cfg('BAROBILL_CERT_KEY')] + $args),
    ]);
    $r = curl_exec($c);
    $http = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if (!is_string($r) || $http !== 200) {
        throw new RuntimeException($op . ' HTTP ' . $http . ' curl ' . curl_errno($c));
    }
    return $r;
}

/** 바로빌 오류 코드(음수) → 설명. 설명을 못 받으면 '오류 코드 …' */
function barobill_error_text(int $code): string
{
    try {
        $t = (string) barobill_soap_values(barobill_call('GetErrString', ['ErrCode' => $code]), ['GetErrStringResult'])['GetErrStringResult'];
    } catch (\Throwable $e) {
        $t = '';
    }
    return $t === '' || preg_match('/^-?\d+$/', $t) ? '오류 코드 ' . $code : $t;
}

/** 파일 서버 주소. 바로빌은 같은 계정으로 SFTP 와 FTP 를 모두 받는다 */
function barobill_file_url(string $proto, string $name = ''): string
{
    $port = barobill_is_test() ? ['sftp' => 2202, 'ftp' => 9031] : ['sftp' => 2201, 'ftp' => 9030];
    return $proto . '://' . (barobill_is_test() ? 'testftp' : 'ftp') . '.barobill.co.kr:' . $port[$proto] . '/' . rawurlencode($name);
}

/** 파일 서버 연결(여러 파일을 한 연결로) */
function barobill_file_open(string $proto): \CurlHandle
{
    $c = curl_init();
    curl_setopt_array($c, [
        CURLOPT_USERNAME       => barobill_cfg('BAROBILL_USER_ID'),
        CURLOPT_PASSWORD       => barobill_cfg('BAROBILL_USER_PASS'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
    ]);
    if ($proto === 'sftp') {
        curl_setopt($c, CURLOPT_SSH_AUTH_TYPES, CURLSSH_AUTH_PASSWORD);
        // 서버 신분(호스트 키) 확인: 처음 접속 때 지문을 기억하고, 달라지면 비밀번호를 보내기 전에 끊음
        if (defined('CURLOPT_SSH_HOSTKEYFUNCTION')) {
            curl_setopt($c, CURLOPT_SSH_HOSTKEYFUNCTION, static fn($ch, int $type, string $key, int $len): int
                => barobill_hostkey_ok(hash('sha256', $key)) ? CURLKHMATCH_OK : CURLKHMATCH_MISMATCH);
        }
    }
    return $c;
}

/** 기억해 둔 지문과 같은지(처음이면 기억). 바로빌이 서버 키를 바꾸면 app/cache/barobill-hostkey-*.txt 를 지우면 된다 */
function barobill_hostkey_ok(string $fingerprint, ?string $file = null): bool
{
    $file ??= __DIR__ . '/cache/barobill-hostkey-' . (barobill_is_test() ? 'test' : 'live') . '.txt';
    $known = is_file($file) ? trim((string) file_get_contents($file)) : '';
    if ($known === '') {
        if ((!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true)) || file_put_contents($file, $fingerprint) === false) {
            error_log('[barobill] 서버 지문을 저장하지 못함');
        }
        return true;
    }
    if (hash_equals($known, $fingerprint)) { return true; }
    error_log('[barobill] 파일 서버 지문이 바뀜 — 바로빌에 확인 뒤 ' . basename($file) . ' 삭제');
    $GLOBALS['barobill_hostkey_mismatch'] = true;
    return false;
}

/** 파일들 올리기(['이름' => 바이트]). 실패하면 예외 */
function barobill_file_put(string $proto, array $files): void
{
    $c = barobill_file_open($proto);
    foreach ($files as $name => $data) {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $data);
        rewind($fh);
        curl_setopt_array($c, [CURLOPT_URL => barobill_file_url($proto, (string) $name), CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => strlen($data)]);
        $ok = curl_exec($c) !== false;
        fclose($fh);
        if (!$ok) { throw new RuntimeException($proto . ' 올리기 실패 curl ' . curl_errno($c)); }
    }
}

/**
 * 암호화되는 SFTP 로 올리고, 서버 환경 때문에 안 되면 FTP 로(바로빌 기본 방식 — 12-23 닷홈에서 접속 확인). 쓴 방식을 돌려줌.
 * 서버 지문이 바뀐 경우는 FTP 로 넘어가지 않고 멈춘다.
 */
function barobill_upload(array $files): string
{
    try {
        barobill_file_put('sftp', $files);
        return 'sftp';
    } catch (\Throwable $e) {
        error_log('[barobill] ' . $e->getMessage());
        if (!empty($GLOBALS['barobill_hostkey_mismatch'])) { throw $e; }
    }
    try {
        barobill_file_put('ftp', $files);
        return 'ftp';
    } catch (\Throwable $e) {
        barobill_file_remove('ftp', array_keys($files));
        throw $e;
    }
}

/** 접수되지 않은 파일 지우기(받는 분 정보가 있는 문서라 남기지 않음). 실패는 로그만 */
function barobill_file_remove(string $proto, array $names): void
{
    $c = barobill_file_open($proto);
    curl_setopt_array($c, [CURLOPT_URL => barobill_file_url($proto), CURLOPT_NOBODY => true,
        CURLOPT_QUOTE => array_map(static fn($n) => $proto === 'sftp' ? '*rm /' . $n : '*DELE ' . $n, $names)]);
    if (curl_exec($c) === false) { error_log('[barobill] 올린 파일 삭제 실패 ' . $proto . ' curl ' . curl_errno($c)); }
}

/**
 * 쪽 그림 여러 장을 팩스 한 건으로 보냄 → ['ok'=>true,'receipt_num'=>…] 또는 ['ok'=>false,'error'=>…]
 * $pages: 그림(PNG) 바이트 목록 — 바로빌은 한 번에 10개까지
 * $requestNum: 올리는 파일 이름에 쓰는 우리 쪽 번호(영문·숫자·-)
 */
function barobill_fax_send(array $pages, string $to, string $toName, string $requestNum): array
{
    if (!barobill_fax_ready()) {
        return ['ok' => false, 'error' => '팩스 연동 설정이 아직 되지 않았습니다.'];
    }
    $num = barobill_fax_number($to);
    if ($num === '') { return ['ok' => false, 'error' => '받는 곳 팩스 번호가 올바르지 않습니다.']; }
    if ($pages === [] || count($pages) > 10) {
        return ['ok' => false, 'error' => '팩스는 한 번에 10장까지 보낼 수 있습니다.'];
    }
    $base = (string) preg_replace('/[^A-Za-z0-9-]/', '', $requestNum);
    $files = [];
    foreach (array_values($pages) as $i => $png) { $files[$base . '-' . ($i + 1) . '.png'] = $png; }
    $names = array_keys($files);
    try {
        $proto = barobill_upload($files);
    } catch (\Throwable $e) {
        error_log('[barobill] ' . $e->getMessage());
        return ['ok' => false, 'error' => '팩스 서버에 연결하지 못했습니다. 잠시 후 다시 시도해 주세요.'];
    }
    try {
        $xml = barobill_call('SendFaxFromFTPEx', [
            'CorpNum'     => barobill_corp_num(),
            'SenderID'    => barobill_cfg('BAROBILL_USER_ID'),
            'FileCount'   => count($names),
            'FileNames'   => $names,
            'FromNumber'  => barobill_fax_number(barobill_cfg('BAROBILL_FAX_SENDER')),
            'ToNumber'    => $num,
            'ReceiveCorp' => mb_substr($toName, 0, 30),
            'ReceiveName' => '',
            'SendDT'      => '',
            'RefKey'      => '',
        ]);
        $key = (string) barobill_soap_values($xml, ['SendFaxFromFTPExResult'])['SendFaxFromFTPExResult'];
    } catch (\Throwable $e) {
        // 요청은 갔는데 답을 못 받았을 수 있음 — 두 번 보내지 않게 안내
        error_log('[barobill] ' . $e->getMessage());
        return ['ok' => false, 'error' => '팩스 접수 결과를 받지 못했습니다. 다시 보내기 전에 바로빌 사이트의 팩스 전송내역을 확인해 주세요.'];
    }
    if ($key === '' || preg_match('/^-\d+$/', $key)) {
        error_log('[barobill] send ' . ($key === '' ? '빈 응답' : $key));
        barobill_file_remove($proto, $names);
        return ['ok' => false, 'error' => '팩스를 접수하지 못했습니다.' . ($key === '' ? '' : ' (' . barobill_error_text((int) $key) . ')')];
    }
    return ['ok' => true, 'receipt_num' => $key];
}

/**
 * 바로빌 결과 → 우리 상태 [결과, 코드, 문장]. 아직 끝나지 않았으면 null
 * state 0 변환 대기 · 1 변환중 · 2 전송중 · 3 완료 · 4 예약취소 · 5 변환실패 · 6 전송실패 · 7 일부만 성공 · 8 용량초과(음수 = 조회 오류)
 * result 802 = 완료, 그 밖은 실패 까닭
 */
function barobill_fax_result_map(int $state, string $result): ?array
{
    if ($state < 3 || ($state === 3 && $result === '')) { return null; }
    if ($state === 3 && $result === '802') { return ['SUCCESS', '802', '전송 성공']; }
    $msg = ['101' => '파일 변환 실패', '103' => '파일 용량 초과', '801' => '일부 쪽만 전송됨', '803' => '통화중', '804' => '잘못된 수신번호',
            '805' => '응답 없음', '807' => '수신 거부'][$result]
        ?? [4 => '전송 취소', 5 => '파일 변환 실패', 7 => '일부 쪽만 전송됨', 8 => '파일 용량 초과'][$state] ?? '전송 실패';
    return ['FAIL', $result !== '' ? $result : 'S' . $state, $msg];
}

/** 접수번호로 결과 조회 → ['result'=>'SUCCESS'|'FAIL', 'code'=>…, 'message'=>…] 또는 null(진행 중·조회 실패) */
function barobill_fax_detail(string $receiptNum): ?array
{
    if (!barobill_fax_ready() || $receiptNum === '') { return null; }
    try {
        $v = barobill_soap_values(barobill_call('GetFaxMessageEx2', ['CorpNum' => barobill_corp_num(), 'SendKey' => $receiptNum]), ['SendState', 'SendResult']);
    } catch (\Throwable $e) {
        error_log('[barobill] detail ' . $e->getMessage());
        return null;
    }
    if ($v['SendState'] === null || (int) $v['SendState'] < 0) {
        error_log('[barobill] detail ' . ($v['SendState'] ?? '빈 응답'));
        return null;
    }
    $m = barobill_fax_result_map((int) $v['SendState'], (string) $v['SendResult']);
    return $m ? ['result' => $m[0], 'code' => $m[1], 'message' => $m[2]] : null;
}
