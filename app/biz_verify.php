<?php
declare(strict_types=1);
/**
 * 기업회원 가입 사업자 확인(국세청 사업자등록정보 진위확인 및 상태조회 — 마스터님 12-18 확정)
 *
 * - API: 공공데이터포털 '국세청_사업자등록정보 진위확인 및 상태조회 서비스'(15081808) 진위확인(validate) 1회로
 *   번호·대표자명·개업일자 일치 + 사업 상태(계속·휴업·폐업)·과세유형까지 받는다. 서버에서만 호출(키 노출 방지).
 * - 키: 운영 /app/.env 의 NTS_BIZ_API_KEY(공공데이터포털 Decoding 키) — getenv 로만 읽는다.
 * - 조회가 안 되면(키 없음·연결 실패·응답 이상) 가입을 막는다(마스터님 12-18 결정).
 * - 확인 결과는 세션에 두고 가입 API 가 그 값으로 저장한다(브라우저가 보낸 사업자 값은 믿지 않음).
 * - 이미 가입한 기업회원은 확인을 받지 않는다(로그인·이용에 이 파일을 쓰지 않음 — 마스터님 12-18 결정).
 */

const BIZ_VERIFY_URL        = 'https://api.odcloud.kr/api/nts-businessman/v1/validate';
const BIZ_VERIFY_TIMEOUT    = 8;
const BIZ_VERIFY_TTL        = 1800;   // 확인 후 가입까지 30분
const BIZ_VERIFY_SESSION    = 'biz_verified';
const BIZ_VERIFY_LIMIT_SESS = 10;     // 세션당 10분에 10번
const BIZ_VERIFY_LIMIT_IP   = 30;     // 같은 IP 1시간에 30번(쿠키 없이 반복 호출해 하루 한도를 쓰는 것 방지)
const BIZ_VERIFY_RATE_DIR   = __DIR__ . '/cache/biz_verify';

/** 고객에게 보이는 문구(시안 V6BizJoinAfter 그대로) */
const BIZ_VERIFY_MSG = [
    'format'     => '사업자등록번호 10자리를 정확히 입력해 주세요.',
    'ceo'        => '대표자명을 입력해 주세요.',
    'date'       => '개업일자 8자리를 정확히 입력해 주세요.',
    'ok'         => '정상 사업자로 확인되었습니다.',
    'closed'     => '폐업한 사업자는 기업회원으로 가입할 수 없습니다.',
    'suspended'  => '휴업 중인 사업자는 기업회원으로 가입할 수 없습니다.',
    'mismatch'   => '입력하신 정보가 국세청에 등록된 정보와 일치하지 않습니다.',
    'error'      => '국세청 조회가 원활하지 않습니다. 잠시 후 다시 시도해 주세요.',
    'too_many'   => '확인 요청이 많습니다. 잠시 후 다시 시도해 주세요.',
];

/** 숫자만 남긴다 */
function biz_digits(string $s): string
{
    return (string) preg_replace('/\D+/', '', $s);
}

/** 사업자등록번호 체크섬(국세청 공개 규칙 — 가중치 1,3,7,1,3,7,1,3,5) */
function biz_no_valid(string $no): bool
{
    $d = biz_digits($no);
    if (strlen($d) !== 10 || $d === '0000000000') {
        return false;
    }
    $w = [1, 3, 7, 1, 3, 7, 1, 3, 5];
    $s = 0;
    for ($i = 0; $i < 9; $i++) {
        $s += (int) $d[$i] * $w[$i];
    }
    $s += intdiv((int) $d[8] * 5, 10);
    return (10 - $s % 10) % 10 === (int) $d[9];
}

/** 123-45-67890 형식 */
function biz_no_format(string $no): string
{
    $d = biz_digits($no);
    return strlen($d) === 10 ? substr($d, 0, 3) . '-' . substr($d, 3, 2) . '-' . substr($d, 5) : $d;
}

/** 개업일자 YYYYMMDD(점·하이픈 허용) → 실제 있는 날짜이고 오늘 이전이면 8자리, 아니면 null */
function biz_open_date(string $s): ?string
{
    $d = biz_digits($s);
    if (strlen($d) !== 8) {
        return null;
    }
    $y = (int) substr($d, 0, 4); $m = (int) substr($d, 4, 2); $day = (int) substr($d, 6, 2);
    if ($y < 1900 || !checkdate($m, $day, $y) || $d > date('Ymd')) {
        return null;
    }
    return $d;
}

/** 대표자명: 앞뒤·연속 공백 정리, 1~40자 */
function biz_ceo_name(string $s): ?string
{
    $n = trim((string) preg_replace('/\s+/u', ' ', $s));
    return ($n === '' || mb_strlen($n) > 40) ? null : $n;
}

/**
 * 입력 검사. 문제가 있으면 오류 코드(format·ceo·date), 없으면 null
 */
function biz_verify_input_error(string $no, string $ceo, string $open): ?string
{
    if (!biz_no_valid($no)) {
        return 'format';
    }
    if (biz_ceo_name($ceo) === null) {
        return 'ceo';
    }
    if (biz_open_date($open) === null) {
        return 'date';
    }
    return null;
}

/**
 * 국세청 진위확인 응답(JSON 문자열) → 결과
 * @return array{result:string, tax_type?:string}  result = ok|closed|suspended|mismatch|error
 */
function biz_verify_parse(string $json, string $bNo): array
{
    $j = json_decode($json, true);
    if (!is_array($j) || ($j['status_code'] ?? '') !== 'OK' || !is_array($j['data'] ?? null)) {
        return ['result' => 'error'];
    }
    $row = null;
    foreach ($j['data'] as $r) {
        if (is_array($r) && biz_digits((string) ($r['b_no'] ?? '')) === $bNo) {
            $row = $r;
            break;
        }
    }
    if ($row === null) {
        return ['result' => 'error'];
    }
    // valid 01 = 일치, 02 = 확인할 수 없음(번호·대표자명·개업일자 중 하나가 다름, 미등록 포함)
    if ((string) ($row['valid'] ?? '') !== '01') {
        return ['result' => 'mismatch'];
    }
    $st  = is_array($row['status'] ?? null) ? $row['status'] : [];
    $cd  = (string) ($st['b_stt_cd'] ?? '');
    $tax = trim((string) ($st['tax_type'] ?? ''));
    if ($cd === '03') {
        $end = biz_digits((string) ($st['end_dt'] ?? ''));
        return ['result' => 'closed'] + (strlen($end) === 8 ? ['end_dt' => biz_open_date_sql($end)] : []);
    }
    if ($cd === '02') {
        return ['result' => 'suspended'];
    }
    if ($cd !== '01') {
        // 일치는 했지만 상태를 못 받음 → 상태를 모르면 가입을 막는다(조회 장애와 같게)
        return ['result' => 'error'];
    }
    return ['result' => 'ok', 'tax_type' => $tax];
}

/**
 * 국세청 진위확인 호출. 키·연결·응답 문제는 result=error(로그에는 사유만, 키·입력값은 남기지 않음)
 * @return array{result:string, tax_type?:string}
 */
function biz_verify_call(string $bNo, string $ceo, string $open): array
{
    $key = (string) getenv('NTS_BIZ_API_KEY');
    if ($key === '' || !function_exists('curl_init')) {
        biz_verify_log($key === '' ? '키 없음' : 'curl 없음');
        return ['result' => 'error'];
    }
    // 로컬 통합 테스트(tests/biz_join.test.php)만: 127.0.0.1 가짜 국세청 주소. 운영 .env 에는 두지 않는다
    $base = (string) getenv('NTS_BIZ_API_URL_TEST');
    $base = str_starts_with($base, 'http://127.0.0.1:') ? $base : BIZ_VERIFY_URL;
    $url  = $base . '?serviceKey=' . rawurlencode($key) . '&returnType=JSON';
    $body = json_encode(['businesses' => [['b_no' => $bNo, 'start_dt' => $open, 'p_nm' => $ceo]]], JSON_UNESCAPED_UNICODE);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => BIZ_VERIFY_TIMEOUT,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT      => 'tomokmall-bizverify/1.0',
    ]);
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_errno($ch);
    curl_close($ch);
    if ($res === false || $err !== 0) {
        biz_verify_log("연결 실패(curl {$err})");
        return ['result' => 'error'];
    }
    if ($code !== 200) {
        biz_verify_log("HTTP {$code}");
        return ['result' => 'error'];
    }
    $out = biz_verify_parse((string) $res, $bNo);
    if ($out['result'] === 'error') {
        biz_verify_log('응답 형식 이상');
    }
    return $out;
}

/** 실패 사유만 기록(키·사업자 정보·대표자명은 남기지 않음 — P0-7) */
function biz_verify_log(string $why): void
{
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    @file_put_contents($dir . '/biz-verify.log', date('Y-m-d H:i:s') . "\t" . $why . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * 요청 한도. 넘으면 false. $now·$dir 는 테스트용
 */
function biz_verify_rate_ok(string $ip, ?int $now = null, string $dir = BIZ_VERIFY_RATE_DIR): bool
{
    $now ??= time();
    // 세션: 10분에 10번
    $hits = array_values(array_filter((array) ($_SESSION['biz_verify_hits'] ?? []), fn($t) => is_int($t) && $t > $now - 600));
    if (count($hits) >= BIZ_VERIFY_LIMIT_SESS) {
        return false;
    }
    // IP: 1시간에 30번(파일, IP 는 해시로만)
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $file = $dir . '/' . hash('sha256', 'bizv|' . $ip) . '.json';
    $ipHits = [];
    if (is_file($file)) {
        $ipHits = array_values(array_filter((array) json_decode((string) @file_get_contents($file), true), fn($t) => is_int($t) && $t > $now - 3600));
    }
    if (count($ipHits) >= BIZ_VERIFY_LIMIT_IP) {
        return false;
    }
    $hits[] = $now;
    $ipHits[] = $now;
    $_SESSION['biz_verify_hits'] = $hits;
    @file_put_contents($file, json_encode($ipHits), LOCK_EX);
    if (random_int(1, 50) === 1) {
        foreach ((array) glob($dir . '/*.json') as $f) {
            if (is_string($f) && @filemtime($f) < $now - 3600) {
                @unlink($f);
            }
        }
    }
    return true;
}

/** 확인 성공을 세션에 저장 */
function biz_verify_remember(string $bNo, string $ceo, string $open, string $taxType, ?int $now = null): void
{
    $_SESSION[BIZ_VERIFY_SESSION] = [
        'b_no' => $bNo, 'ceo' => $ceo, 'open' => $open, 'tax_type' => $taxType, 'at' => $now ?? time(),
    ];
}

/** 세션의 확인 결과(30분 안, 번호가 같을 때만). 없으면 null */
function biz_verify_session(string $bNo, ?int $now = null): ?array
{
    $v = $_SESSION[BIZ_VERIFY_SESSION] ?? null;
    if (!is_array($v) || ($v['b_no'] ?? '') !== biz_digits($bNo) || (int) ($v['at'] ?? 0) < ($now ?? time()) - BIZ_VERIFY_TTL) {
        return null;
    }
    return $v;
}

function biz_verify_forget(): void
{
    unset($_SESSION[BIZ_VERIFY_SESSION]);
}

/** 8자리 개업일자 → DATE 문자열 */
function biz_open_date_sql(string $ymd): string
{
    return substr($ymd, 0, 4) . '-' . substr($ymd, 4, 2) . '-' . substr($ymd, 6, 2);
}
