<?php
declare(strict_types=1);
/**
 * 기업회원 가입 사업자 확인·사업장 주소(마스터님 12-18) 통합 테스트 — 로컬 테스트 DB(*_test) 전용.
 * 가짜 국세청(tests/fixtures/nts_mock, 127.0.0.1)으로 /api/auth/biz-verify.php → /api/auth/register.php 흐름을 확인한다.
 *
 * 확인: 정상 → 가입(사업자 칸·사업장 주소 저장, 값은 세션의 확인 값), 확인 없이·다른 번호로 기업회원 가입 거부,
 *       폐업·휴업·불일치·조회 오류(500)·키 없음 → 확인 실패(가입 막힘), 상호명·사업장 주소 필수, 개인회원 가입은 그대로,
 *       탈퇴하면 사업자 칸 비움.
 * 실행: php tests/biz_join.test.php (.env.local 의 로컬 _test DB, users 에 20261218 칸이 있어야 함)
 */
ob_start();
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/privacy.php';
require_once __DIR__ . '/../app/biz_verify.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond, $detail = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; }
    else       { $fail++; echo "  ✗ {$name}" . ($detail !== null ? '  — ' . mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 300) : '') . "\n"; }
}

$dbName = (string) ($config['db']['name'] ?? '');
$dbHost = (string) ($config['db']['host'] ?? '');
if (!preg_match('/_test$/', $dbName) || !in_array($dbHost, ['127.0.0.1', 'localhost', 'mysql'], true) || !db() || !function_exists('curl_init')
    || !privacy_user_column_exists(db(), 'biz_no')) {
    echo "SKIP: 로컬 테스트 DB(*_test, users 사업자 칸 반영)·curl 에서만 실행합니다.\n";
    ob_end_flush();
    exit(0);
}
$pdo = db();

$start = static function (string $root, array $env): array {
    $port = 18000 + random_int(0, 1999);
    $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp, null, $env);
    for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) { break; } usleep(100000); }
    return [$p, $port];
};
[$mock, $mockPort] = $start(realpath(__DIR__ . '/fixtures/nts_mock'), ['PATH' => (string) getenv('PATH')]);
$env = ['OPENAI_API_KEY' => 'test-not-a-key', 'NTS_BIZ_API_KEY' => 'test-not-a-key', 'NTS_BIZ_API_URL_TEST' => "http://127.0.0.1:{$mockPort}/index.php"];
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'PATH'] as $k) { $env[$k] = (string) getenv($k); }
[$web, $port] = $start(realpath(__DIR__ . '/../public'), $env);
$envNoKey = $env; $envNoKey['NTS_BIZ_API_KEY'] = '';
[$webNoKey, $portNoKey] = $start(realpath(__DIR__ . '/../public'), $envNoKey);
register_shutdown_function(static function () use ($web, $mock, $webNoKey) { proc_terminate($web); proc_terminate($mock); proc_terminate($webNoKey); });

$post = static function (string $path, array $json, array &$jar, ?int $p = null) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . ($p ?? $port) . $path);
    $headers = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($json, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_HEADERFUNCTION => static function ($c, $h) use (&$headers) { $headers[] = $h; return strlen($h); }]);
    if ($jar) { curl_setopt($ch, CURLOPT_COOKIE, implode('; ', array_map(static fn($k, $v) => "{$k}={$v}", array_keys($jar), $jar))); }
    $raw = (string) curl_exec($ch);
    curl_close($ch);
    foreach ($headers as $h) {
        if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', trim($h), $m)) { $jar[$m[1]] = $m[2]; }
    }
    return json_decode($raw, true) ?? ['raw' => mb_substr($raw, 0, 200)];
};

$tag = bin2hex(random_bytes(4));
$emails = [];
$reg = static function (array $extra, array &$jar) use ($post, $tag, &$emails): array {
    $email = 'biz-' . $tag . '-' . count($emails) . '@example.test';
    $emails[] = $email;
    return $post('/api/auth/register.php', $extra + ['name' => '[TEST] 담당자', 'email' => $email, 'password' => 'test-pw-1234',
        'agree_terms' => true, 'agree_privacy' => true, 'age_14' => true], $jar) + ['email' => $email];
};
$okBiz = ['b_no' => '220-81-11115', 'ceo' => '홍길동', 'open_date' => '20200101'];
$corp  = ['role' => 'corporate', 'company_name' => '[TEST] 상호', 'biz_no' => '2208111115', 'biz_zip' => '08506', 'biz_address' => '[TEST] 서울 금천구 가산디지털1로 168', 'biz_address_detail' => '[TEST] 101호'];

echo "[사업자 확인]\n";
$jar = [];
$r = $post('/api/auth/biz-verify.php', $okBiz, $jar);
ok('정상 사업자 → ok·과세유형', ($r['ok'] ?? false) === true && ($r['tax_type'] ?? '') === '부가가치세 일반과세자' && $r['message'] === '정상 사업자로 확인되었습니다.', $r);
$j2 = [];
foreach ([['104-81-22227', 'closed'], ['606-88-33331', 'suspended'], ['314-86-11114', 'mismatch'], ['123-45-67891', 'error'], ['220-81-11116', 'format']] as [$no, $want]) {
    $r = $post('/api/auth/biz-verify.php', ['b_no' => $no] + $okBiz, $j2);
    ok("{$no} → {$want}", ($r['ok'] ?? true) === false && ($r['result'] ?? '') === $want, $r);
    if ($want === 'closed') { ok('폐업일자 함께', ($r['end_dt'] ?? '') === '2025-06-30', $r); }
}
$r = $post('/api/auth/biz-verify.php', ['ceo' => '김철수'] + $okBiz, $j2);
ok('대표자명 다름 → mismatch', ($r['result'] ?? '') === 'mismatch', $r);
$j3 = [];
$r = $post('/api/auth/biz-verify.php', $okBiz, $j3, $portNoKey);
ok('키 없음 → error(조회 안 되면 막힘)', ($r['result'] ?? '') === 'error' && $r['message'] === '국세청 조회가 원활하지 않습니다. 잠시 후 다시 시도해 주세요.', $r);

echo "[기업회원 가입]\n";
$none = [];
$r = $reg($corp, $none);
ok('확인 없이 → 거부(1단계로)', ($r['ok'] ?? true) === false && ($r['step'] ?? 0) === 1, $r);
$r = $reg($corp, $j2);   // 실패만 한 세션
ok('확인 실패 세션 → 거부', ($r['ok'] ?? true) === false && ($r['step'] ?? 0) === 1, $r);
$r = $reg(['biz_no' => '1048122227'] + $corp, $jar);
ok('확인한 번호와 다른 번호 → 거부', ($r['ok'] ?? true) === false, $r);
$r = $reg(['company_name' => ''] + $corp, $jar);
ok('상호명 없음 → 거부', ($r['ok'] ?? true) === false && ($r['error'] ?? '') === '상호명을 입력해 주세요.', $r);
$r = $reg(['biz_zip' => ''] + $corp, $jar);
ok('사업장 주소 없음 → 거부', ($r['ok'] ?? true) === false && ($r['error'] ?? '') === '사업장 주소를 검색해 주세요.', $r);
$r = $reg($corp, $jar);
ok('확인 후 가입 성공', ($r['ok'] ?? false) === true, $r);
$st = $pdo->prepare('SELECT id, role, company_name, biz_no, biz_ceo_name, biz_open_date, biz_verified_at, biz_zip, biz_address, biz_address_detail, address_zip, address FROM users WHERE email = ?');
$st->execute([$r['email']]);
$u = $st->fetch() ?: [];
ok('저장: 기업회원·상호·사업자 칸', ($u['role'] ?? '') === 'corporate' && $u['company_name'] === '[TEST] 상호' && $u['biz_no'] === '2208111115'
    && $u['biz_ceo_name'] === '홍길동' && $u['biz_open_date'] === '2020-01-01' && $u['biz_verified_at'] !== null, $u);
ok('저장: 사업장 주소(기본 배송지 칸은 비움)', $u['biz_zip'] === '08506' && str_contains((string) $u['biz_address'], '가산디지털1로') && $u['biz_address_detail'] === '[TEST] 101호'
    && $u['address_zip'] === null && $u['address'] === null, $u);
$r = $reg($corp, $jar);
ok('같은 확인으로 두 번째 가입 거부(확인은 한 번만)', ($r['ok'] ?? true) === false && ($r['step'] ?? 0) === 1, $r);

echo "[개인회원 가입 그대로]\n";
$jc = [];
$r = $reg(['role' => 'customer', 'biz_no' => '2208111115', 'biz_zip' => '08506', 'biz_address' => 'x'], $jc);
$st->execute([$r['email']]);
$c = $st->fetch() ?: [];
ok('개인회원은 사업자 확인 없이 가입, 사업자 칸 저장 안 함', ($r['ok'] ?? false) === true && ($c['role'] ?? '') === 'customer' && $c['biz_no'] === null && $c['biz_zip'] === null, [$r, $c]);

echo "[탈퇴하면 사업자 칸 비움]\n";
privacy_withdraw_user((int) $u['id']);
$st2 = $pdo->prepare('SELECT is_active, biz_no, biz_ceo_name, biz_open_date, biz_zip, biz_address, biz_address_detail FROM users WHERE id = ?');
$st2->execute([(int) $u['id']]);
$w = $st2->fetch() ?: [];
ok('탈퇴 후 사업자 정보·사업장 주소 NULL', (int) $w['is_active'] === 0 && $w['biz_no'] === null && $w['biz_ceo_name'] === null && $w['biz_open_date'] === null
    && $w['biz_zip'] === null && $w['biz_address'] === null && $w['biz_address_detail'] === null, $w);

// 정리: 테스트 회원(탈퇴 처리된 행 포함)·요청 한도 파일
$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $u['id']]);
$del = $pdo->prepare('DELETE FROM users WHERE email = ?');
foreach ($emails as $e) { $del->execute([$e]); }
@unlink(BIZ_VERIFY_RATE_DIR . '/' . hash('sha256', 'bizv|127.0.0.1') . '.json');

echo "\n결과: {$pass} 통과, {$fail} 실패\n";
ob_end_flush();
exit($fail > 0 ? 1 : 0);
