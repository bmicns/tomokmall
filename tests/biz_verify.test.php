<?php
declare(strict_types=1);
/**
 * 기업회원 가입 사업자 확인(app/biz_verify.php — 마스터님 12-18) 테스트 — DB·네트워크 불필요.
 *
 * 확인: 체크섬·형식·개업일자·대표자명 검사, 국세청 응답 → 결과(정상·폐업·휴업·불일치·오류), 키 없을 때 오류(가입 막힘),
 *       세션 확인 값(번호 일치·30분), 요청 한도(세션 10분 10번).
 * 실행: php tests/biz_verify.test.php
 */
require __DIR__ . '/../app/biz_verify.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; } else { $fail++; echo "  ✗ {$name}\n"; }
}
$_SESSION = [];

echo "사업자등록번호 체크섬\n";
ok('220-81-11115 통과', biz_no_valid('220-81-11115'));
ok('104-81-22227 통과', biz_no_valid('1048122227'));
ok('606-88-33331 통과', biz_no_valid('606-88-33331'));
ok('314-86-11114 통과', biz_no_valid('314-86-11114'));
ok('123-45-67891 통과', biz_no_valid('123-45-67891'));
ok('사이트 사업자번호 263-87-03481 통과', biz_no_valid('263-87-03481'));
ok('끝자리 틀림 거부', !biz_no_valid('220-81-11116'));
ok('9자리 거부', !biz_no_valid('220811111'));
ok('0 열 개 거부', !biz_no_valid('0000000000'));
ok('하이픈 넣기', biz_no_format('2208111115') === '220-81-11115');

echo "입력 검사\n";
ok('정상 입력', biz_verify_input_error('220-81-11115', '홍길동', '20200101') === null);
ok('번호 틀림 = format', biz_verify_input_error('220-81-11116', '홍길동', '20200101') === 'format');
ok('대표자명 없음 = ceo', biz_verify_input_error('220-81-11115', '  ', '20200101') === 'ceo');
ok('없는 날짜 = date', biz_verify_input_error('220-81-11115', '홍길동', '20200231') === 'date');
ok('미래 날짜 = date', biz_verify_input_error('220-81-11115', '홍길동', date('Ymd', strtotime('+2 days'))) === 'date');
ok('7자리 = date', biz_open_date('2020011') === null);
ok('점 들어간 날짜', biz_open_date('2020.01.01') === '20200101');
ok('대표자명 공백 정리', biz_ceo_name("  홍   길동 ") === '홍 길동');
ok('DATE 변환', biz_open_date_sql('20200101') === '2020-01-01');

echo "국세청 응답 → 결과\n";
$resp = static fn(array $row) => json_encode(['status_code' => 'OK', 'request_cnt' => 1, 'valid_cnt' => 1, 'data' => [$row]], JSON_UNESCAPED_UNICODE);
$r = biz_verify_parse($resp(['b_no' => '2208111115', 'valid' => '01', 'status' => ['b_stt_cd' => '01', 'b_stt' => '계속사업자', 'tax_type' => '부가가치세 일반과세자']]), '2208111115');
ok('정상 = ok + 과세유형', $r['result'] === 'ok' && $r['tax_type'] === '부가가치세 일반과세자');
ok('폐업 = closed', biz_verify_parse($resp(['b_no' => '2208111115', 'valid' => '01', 'status' => ['b_stt_cd' => '03']]), '2208111115')['result'] === 'closed');
ok('폐업일자 넘김', (biz_verify_parse($resp(['b_no' => '2208111115', 'valid' => '01', 'status' => ['b_stt_cd' => '03', 'end_dt' => '20250630']]), '2208111115')['end_dt'] ?? '') === '2025-06-30');
ok('휴업 = suspended', biz_verify_parse($resp(['b_no' => '2208111115', 'valid' => '01', 'status' => ['b_stt_cd' => '02']]), '2208111115')['result'] === 'suspended');
ok('불일치(02) = mismatch', biz_verify_parse($resp(['b_no' => '2208111115', 'valid' => '02', 'valid_msg' => '확인할 수 없습니다.']), '2208111115')['result'] === 'mismatch');
ok('상태 코드 없음 = error(가입 막힘)', biz_verify_parse($resp(['b_no' => '2208111115', 'valid' => '01', 'status' => []]), '2208111115')['result'] === 'error');
ok('다른 번호 응답 = error', biz_verify_parse($resp(['b_no' => '1048122227', 'valid' => '01', 'status' => ['b_stt_cd' => '01']]), '2208111115')['result'] === 'error');
ok('JSON 아님 = error', biz_verify_parse('<html>오류</html>', '2208111115')['result'] === 'error');
ok('status_code 오류 = error', biz_verify_parse('{"status_code":"BAD_JSON_REQUEST"}', '2208111115')['result'] === 'error');

echo "키 없으면 조회 안 함 → error\n";
putenv('NTS_BIZ_API_KEY');
ok('키 없음 = error', biz_verify_call('2208111115', '홍길동', '20200101')['result'] === 'error');

echo "세션 확인 값\n";
$now = 1_800_000_000;
biz_verify_remember('2208111115', '홍길동', '20200101', '부가가치세 일반과세자', $now);
ok('같은 번호(하이픈) 찾음', biz_verify_session('220-81-11115', $now + 60)['ceo'] === '홍길동');
ok('다른 번호 없음', biz_verify_session('104-81-22227', $now + 60) === null);
ok('30분 지나면 없음', biz_verify_session('2208111115', $now + BIZ_VERIFY_TTL + 1) === null);
biz_verify_forget();
ok('지우면 없음', biz_verify_session('2208111115', $now) === null);

echo "요청 한도\n";
$dir = sys_get_temp_dir() . '/bizv-test-' . bin2hex(random_bytes(4));
$_SESSION = [];
$okN = 0;
for ($i = 0; $i < 12; $i++) { if (biz_verify_rate_ok('10.0.0.1', $now + $i, $dir)) { $okN++; } }
ok('세션 10분에 10번까지', $okN === BIZ_VERIFY_LIMIT_SESS);
$_SESSION = [];
ok('10분 지나면 다시', biz_verify_rate_ok('10.0.0.1', $now + 700, $dir));
$okIp = 0;
for ($i = 0; $i < 40; $i++) { $_SESSION = []; if (biz_verify_rate_ok('10.0.0.2', $now + $i, $dir)) { $okIp++; } }
ok('IP 1시간 30번까지(쿠키 없이 반복)', $okIp === BIZ_VERIFY_LIMIT_IP);
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
