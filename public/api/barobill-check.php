<?php
declare(strict_types=1);
/**
 * [임시] 바로빌 팩스 연동 점검(마스터님 12-23 요청 "6개 값 확인") — 확인이 끝나면 ?done=1 로 스스로 삭제.
 * 값(인증키·아이디·비밀번호·번호)은 응답·로그에 내지 않는다. 형식이 맞는지와 바로빌 응답 코드만 알려 준다.
 * 접근: 일회용 토큰(해시만 저장) + 만료 시각. 팩스는 보내지 않는다. DB 는 쓰지 않는다.
 */
require __DIR__ . '/../../app/bootstrap.php';

const BBC_HASH = '7098b37d33c0dd7b5c18f26897e4debbc105ebfbcf1d0b1cef2bbc017104cfcf';
const BBC_EXPIRES = '2026-12-26 00:00:00 +0900';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$tok = (string) ($_SERVER['HTTP_X_CHECK_TOKEN'] ?? '');
if (time() > (int) strtotime(BBC_EXPIRES) || $tok === '' || !hash_equals(BBC_HASH, hash('sha256', $tok))) {
    http_response_code(404);
    echo '{}';
    exit;
}
if (($_GET['done'] ?? '') === '1') {
    echo json_encode(['deleted' => unlink(__FILE__)]);
    exit;
}

$env = static fn(string $k): string => trim((string) (getenv($k) ?: ''));
$key = $env('BAROBILL_CERT_KEY');
$corp = (string) preg_replace('/\D/', '', $env('BAROBILL_CORP_NUM'));
$id = $env('BAROBILL_USER_ID');
$pw = $env('BAROBILL_USER_PASS');
$from = (string) preg_replace('/\D/', '', $env('BAROBILL_FAX_SENDER'));
$test = $env('BAROBILL_IS_TEST') !== '0';

$out = ['values' => [
    'cert_key'   => $key === '' ? 'empty' : (preg_match('/^[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}$/i', $key) ? 'ok' : 'bad_format'),
    'corp_num'   => $corp === '' ? 'empty' : (strlen($corp) === 10 ? 'ok' : 'bad_format'),
    'user_id'    => $id === '' ? 'empty' : (preg_match('/^[\x21-\x7e]{1,20}$/', $id) ? 'ok' : 'bad_format'),
    'user_pass'  => $pw === '' ? 'empty' : 'ok',
    'fax_sender' => $from === '' ? 'empty' : (preg_match('/^\d{8,12}$/', $from) ? 'ok' : 'bad_format'),
    'is_test'    => $env('BAROBILL_IS_TEST') === '' ? 'empty' : ($test ? 'test' : 'live'),
    'shadowed'   => env_shadowed_keys('BAROBILL_'),
]];
$cv = curl_version();
$out['server'] = ['ftp_ext' => extension_loaded('ftp'), 'soap_ext' => extension_loaded('soap'),
    'curl_ftp' => in_array('ftp', $cv['protocols'], true), 'curl_sftp' => in_array('sftp', $cv['protocols'], true)];

/** SOAP 1.1 호출(curl) → 결과 XML(XPath) 또는 null */
$soap = static function (bool $isTest, string $op, array $args) use (&$out): ?DOMXPath {
    $xml = '';
    foreach ($args as $k => $v) { $xml .= "<$k>" . htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES) . "</$k>"; }
    $c = curl_init('https://' . ($isTest ? 'testws' : 'ws') . '.baroservice.com/FAX.asmx');
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "http://ws.baroservice.com/' . $op . '"'],
        CURLOPT_POSTFIELDS => '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><'
            . $op . ' xmlns="http://ws.baroservice.com/">' . $xml . '</' . $op . '></soap:Body></soap:Envelope>']);
    $r = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if (!is_string($r) || $code !== 200) { $out['http'][] = [$op, $isTest ? 'test' : 'live', $code, curl_errno($c)]; return null; }
    $d = new DOMDocument();
    if (!$d->loadXML($r, LIBXML_NONET)) { return null; }
    $x = new DOMXPath($d);
    $x->registerNamespace('b', 'http://ws.baroservice.com/');
    return $x;
};
$api = static function (bool $isTest) use ($soap, $key, $corp, $id, $from): array {
    $base = ['CERTKEY' => $key, 'CorpNum' => $corp];
    $val = static fn(?DOMXPath $x, string $n): ?string => $x ? (string) $x->evaluate("string(//b:$n)") : null;
    $r = ['sender_registered' => $val($soap($isTest, 'CheckFaxFromNumber', $base + ['FromNumber' => $from]), 'CheckFaxFromNumberResult'),
        'balance' => $val($soap($isTest, 'GetBalanceCostAmountEx', $base), 'GetBalanceCostAmountExResult')];
    $x = $soap($isTest, 'GetCorpMemberContacts', $base + ['CheckCorpNum' => $corp]);
    $ids = [];
    if ($x) { foreach ($x->query('//b:Contact/b:ID') as $n) { $ids[] = $n->textContent; } }
    $r['member_count'] = count(array_filter($ids, static fn($v) => $v !== ''));
    $r['user_id_in_members'] = in_array(strtolower($id), array_map('strtolower', $ids), true);
    foreach (['sender_registered', 'balance'] as $k) {
        if ($r[$k] !== null && (float) $r[$k] < 0) { $r[$k . '_error'] = $val($soap($isTest, 'GetErrString', ['CERTKEY' => $key, 'ErrCode' => (int) $r[$k]]), 'GetErrStringResult'); }
    }
    return $r;
};
/** FTP(수동 모드): 로그인 → 작은 점검 파일 올리기 → 지우기. 오류는 번호만 */
$ftp = static function (bool $isTest) use ($id, $pw): array {
    $host = $isTest ? 'testftp.barobill.co.kr:9031' : 'ftp.barobill.co.kr:9030';
    $name = 'tm-check-' . bin2hex(random_bytes(4)) . '.txt';
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, "check\n");
    rewind($fh);
    $c = curl_init("ftp://$host/$name");
    curl_setopt_array($c, [CURLOPT_USERNAME => $id, CURLOPT_PASSWORD => $pw, CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => 6,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20, CURLOPT_POSTQUOTE => ["DELE $name"]]);
    $ok = curl_exec($c) !== false;
    return ['upload_and_delete' => $ok, 'curl_errno' => curl_errno($c), 'ftp_code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'sec' => round((float) curl_getinfo($c, CURLINFO_TOTAL_TIME), 1)];
};
$port = static function (string $h, int $p): string {
    $e = 0; $m = '';
    $s = @fsockopen($h, $p, $e, $m, 6);
    if ($s) { fclose($s); return 'open'; }
    return 'fail:' . $e;
};
$out['ports'] = ['ftp_test' => $port('testftp.barobill.co.kr', 9031), 'ftp_live' => $port('ftp.barobill.co.kr', 9030),
    'sftp_test' => $port('testftp.barobill.co.kr', 2202), 'sftp_live' => $port('ftp.barobill.co.kr', 2201)];
// 테스트·운영 모두 물어본다: 인증키·가입이 어느 환경의 것인지 알기 위해
foreach (['test' => true, 'live' => false] as $n => $t) {
    $out['api_' . $n] = $api($t);
    $out['ftp_' . $n] = $out['ports']['ftp_' . $n] === 'open' ? $ftp($t) : null;
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
