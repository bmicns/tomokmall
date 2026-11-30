<?php
declare(strict_types=1);
/**
 * 회원가입 2안(약관·처리방침 동의, 전화번호·주소 안 받음)·마이페이지 2안(왼쪽 메뉴·회원 탈퇴 화면)·
 * 견적 연락처 → 빈 회원 기본 연락처·배송지 채우기(사용자 결정 2026-11-27·11-30) 테스트 — 로컬 테스트 DB(*_test) 전용.
 *
 * 확인:
 *  - 가입 API: 동의 3개 중 하나라도 없으면 거절(행 안 만듦), 다 있으면 가입 — 보낸 전화번호·주소는 저장 안 함
 *  - 견적 연락처 채우기: 빈 칸만 채움(이미 적은 값 그대로), 직원은 안 채움
 *  - 마이페이지: 왼쪽 메뉴(정보수정·이전주문·자주찾는 품목·현장관리·회원 탈퇴), 회원 구분, 칸별 안내 줄,
 *          ?tab=withdraw 로 탈퇴 화면, 진행 중 견적이 있으면 표 대신 '지금은 탈퇴할 수 없습니다'(건수), 직원은 탈퇴 메뉴 없음
 * 테스트가 만든 행: users·estimates 의 [TEST] 행 — 끝에 지운다.
 * 실행: php tests/signup_mypage.test.php (.env.local 의 로컬 _test DB)
 */
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED & ~E_NOTICE);
ob_start();
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/estimate.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond, $detail = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; }
    else       { $fail++; echo "  ✗ {$name}" . ($detail !== null ? '  — ' . mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 300) : '') . "\n"; }
}

$dbName = (string) ($config['db']['name'] ?? '');
$dbHost = (string) ($config['db']['host'] ?? '');
if (!preg_match('/_test$/', $dbName) || !in_array($dbHost, ['127.0.0.1', 'localhost', 'mysql'], true) || !db() || !function_exists('curl_init')) {
    echo "SKIP: 로컬 테스트 DB(*_test)·curl 에서만 실행합니다.\n";
    ob_end_flush();
    exit(0);
}
$pdo = db();

$port = 18000 + random_int(0, 999);
$env  = ['OPENAI_API_KEY' => 'test-not-a-key'];
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'PATH'] as $k) { $env[$k] = (string) getenv($k); }
$web = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', realpath(__DIR__ . '/../public')], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp, null, $env);
register_shutdown_function(static function () use ($web) { proc_terminate($web); });
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) { break; } usleep(100000); }

$req = static function (string $method, string $path, ?array $json, array &$jar) use ($port): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $headers = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADERFUNCTION => static function ($c, $h) use (&$headers) { $headers[] = $h; return strlen($h); }]);
    if ($json !== null) {
        curl_setopt_array($ch, [CURLOPT_POSTFIELDS => json_encode($json, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    }
    if ($jar) {
        curl_setopt($ch, CURLOPT_COOKIE, implode('; ', array_map(static fn($k, $v) => "{$k}={$v}", array_keys($jar), $jar)));
    }
    $raw  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    foreach ($headers as $h) {
        if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', trim($h), $m)) {
            if ($m[2] === '' || $m[2] === 'deleted') { unset($jar[$m[1]]); } else { $jar[$m[1]] = $m[2]; }
        }
    }
    return ['code' => $code, 'json' => json_decode($raw, true), 'body' => $raw];
};

const PW = 'test-pw-1234';
$tag      = bin2hex(random_bytes(4));
$userIds  = [];
$estIds   = [];
$emailNew = "signup-{$tag}@example.test";
$userRow  = static function (string $email) use ($pdo): ?array {
    $st = $pdo->prepare('SELECT id, role, phone, address_zip, address, address_detail FROM users WHERE email = ?');
    $st->execute([$email]);
    $r = $st->fetch();
    return $r ?: null;
};

try {
    echo "[가입 API — 동의 3개 필수, 전화번호·주소 저장 안 함]\n";
    $base = ['role' => 'customer', 'name' => '[TEST] 가입', 'email' => $emailNew, 'password' => PW,
             'phone' => '010-9999-8888', 'address_zip' => '06241', 'address' => '[TEST] 주소', 'address_detail' => '[TEST] 상세'];
    $jar = [];
    foreach ([['agree_terms' => true, 'agree_privacy' => true], ['agree_terms' => true, 'age_14' => true], ['agree_privacy' => true, 'age_14' => true], []] as $i => $ag) {
        $r = $req('POST', '/api/auth/register.php', $base + $ag, $jar);
        ok("동의 빠짐 {$i}: 거절", ($r['json']['ok'] ?? null) === false && ($r['json']['error'] ?? '') === '필수 항목에 모두 동의해 주세요.', $r['json']);
    }
    $r = $req('POST', '/api/auth/register.php', $base + ['agree_terms' => 'yes', 'agree_privacy' => 1, 'age_14' => true], $jar);
    ok('동의 값이 true 가 아니면 거절', ($r['json']['ok'] ?? null) === false);
    ok('거절된 가입은 행 없음', $userRow($emailNew) === null);
    $r = $req('POST', '/api/auth/register.php', $base + ['agree_terms' => true, 'agree_privacy' => true, 'age_14' => true], $jar);
    ok('동의 3개 → 가입', ($r['json']['ok'] ?? null) === true, $r['json']);
    $u = $userRow($emailNew);
    if ($u) { $userIds[] = (int) $u['id']; }
    ok('보낸 전화번호·주소는 저장 안 함', $u && $u['phone'] === null && $u['address_zip'] === null && $u['address'] === null && $u['address_detail'] === null, $u);

    echo "[견적 연락처 → 빈 기본 연락처·배송지]\n";
    estimate_fill_member_contact((int) $u['id'], '010-1234-5678', '[TEST] 현장 1');
    $u = $userRow($emailNew);
    ok('빈 칸 채움(전화번호·기본주소)', $u['phone'] === '010-1234-5678' && $u['address'] === '[TEST] 현장 1' && $u['address_zip'] === null, $u);
    estimate_fill_member_contact((int) $u['id'], '010-5555-6666', '[TEST] 현장 2');
    $u = $userRow($emailNew);
    ok('이미 적은 값은 그대로', $u['phone'] === '010-1234-5678' && $u['address'] === '[TEST] 현장 1', $u);
    $pdo->prepare('INSERT INTO users (role, name, email, password_hash, is_active) VALUES (\'staff\', \'[TEST] 직원\', ?, ?, 1)')
        ->execute(["signup-staff-{$tag}@example.test", password_hash(PW, PASSWORD_DEFAULT)]);
    $staffId = (int) $pdo->lastInsertId();
    $userIds[] = $staffId;
    estimate_fill_member_contact($staffId, '010-1234-5678', '[TEST] 현장');
    $s = $userRow("signup-staff-{$tag}@example.test");
    ok('직원은 안 채움(고객 대신 신청)', $s['phone'] === null && $s['address'] === null, $s);

    echo "[마이페이지 2안]\n";
    $jar = [];
    $r = $req('POST', '/api/auth/login.php', ['email' => $emailNew, 'password' => PW], $jar);
    ok('로그인', ($r['json']['ok'] ?? null) === true, $r['json']);
    $h = $req('GET', '/mypage.php', null, $jar)['body'];
    ok('왼쪽 메뉴 5개(회원 탈퇴는 구분선 아래)', substr_count($h, 'class="mp-tab mp-side-btn') === 5 && strpos($h, 'mp-side-gap') < strpos($h, 'data-tab="withdraw"'));
    ok('위 탭·이름 줄 없음', strpos($h, 'mp-tabs') === false && strpos($h, 'mp-userbar') === false);
    ok('회원 구분 = 개인회원', (bool) preg_match('/id="p-role"[^>]*value="개인회원"/', $h));
    ok('칸별 안내 줄', strpos($h, '견적·주문 때 연락처 정보로 사용됩니다.') !== false && strpos($h, '견적·주문 때 배송지 정보로 사용됩니다.') !== false);
    ok('정보수정 안 탈퇴 상자 없음', strpos($h, 'wd-box') === false);
    ok('기본: 탈퇴 화면 숨김', (bool) preg_match('/id="tab-withdraw"[^>]*style="display:none"/', $h));
    $h = $req('GET', '/mypage.php?tab=withdraw', null, $jar)['body'];
    ok('?tab=withdraw → 탈퇴 화면(표·안내·동의·탈퇴하기)', !preg_match('/id="tab-withdraw"[^>]*style="display:none"/', $h)
        && strpos($h, '탈퇴 정보 입력') !== false && strpos($h, '위 안내 사항을 모두 확인했으며, 회원 탈퇴에 동의합니다.') !== false && strpos($h, '>탈퇴하기</button>') !== false);
    ok('아이디(이메일) 표시', strpos($h, $emailNew) !== false);
    ok('탈퇴 사유 7개', substr_count($h, 'name="wd-reason"') === 7);
    $h = $req('GET', '/mypage.php?tab=nope', null, $jar)['body'];
    ok('없는 화면 이름 → 정보수정', !preg_match('/id="tab-info"[^>]*style="display:none"/', $h));

    $pdo->prepare('INSERT INTO estimates (user_id, customer_name, phone, mode, status, created_at) VALUES (?, \'[TEST] 견적자\', \'010-1111-2222\', \'chat\', \'APPROVED\', NOW())')->execute([(int) $u['id']]);
    $estIds[] = (int) $pdo->lastInsertId();
    $h = $req('GET', '/mypage.php?tab=withdraw', null, $jar)['body'];
    ok('진행 중 견적 → 안내만(건수), 표·동의 없음', strpos($h, '지금은 탈퇴할 수 없습니다') !== false && strpos($h, '진행 중인 견적이 1건 있습니다.') !== false
        && strpos($h, '탈퇴 정보 입력') === false && strpos($h, 'id="wd-agree"') === false);

    $jarS = [];
    $req('POST', '/api/auth/login.php', ['email' => "signup-staff-{$tag}@example.test", 'password' => PW], $jarS);
    $h = $req('GET', '/mypage.php', null, $jarS)['body'];
    ok('직원: 탈퇴 메뉴 없음(메뉴 4개)', substr_count($h, 'class="mp-tab mp-side-btn') === 4 && strpos($h, 'tab-withdraw') === false);
} finally {
    if ($estIds) { $pdo->exec('DELETE FROM estimates WHERE id IN (' . implode(',', $estIds) . ')'); }
    if ($userIds) { $pdo->exec('DELETE FROM users WHERE id IN (' . implode(',', $userIds) . ')'); }
    $st = $pdo->prepare('DELETE FROM users WHERE email = ?');   // 중간에 멈춰 id 를 못 모은 경우
    $st->execute([$emailNew]);
}

echo "\n결과: {$pass} 통과, {$fail} 실패\n";
ob_end_flush();
exit($fail ? 1 : 0);
