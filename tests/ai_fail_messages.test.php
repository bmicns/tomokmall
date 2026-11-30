<?php
declare(strict_types=1);
/**
 * AI 상담 실패 문구 분리(사용자 요청 2026-11-30) — 고객에게는 기술 용어 없는 문구, 원인·상세는 관리자 기록('fail').
 * 목업 OpenAI(127.0.0.1)로 연결 실패·시간 초과·오류 응답·잘못된 응답을 만든다. DB 불필요(외부 접속 없음).
 * 실행: php tests/ai_fail_messages.test.php
 */
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED & ~E_NOTICE);
$tmp  = sys_get_temp_dir() . '/ai_fail_test_' . getmypid();
@mkdir($tmp, 0777, true);
$port = 19600 + getmypid() % 250;
putenv("OPENAI_CHAT_URL=http://127.0.0.1:{$port}/v1/chat/completions");
putenv('OPENAI_API_KEY=test-not-a-key');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=1');   // DB 없이(연결 실패 → 데모 대체)
ini_set('session.use_cookies', '0');
ini_set('error_log', $tmp . '/php-error.log');
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/rag.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; } else { $fail++; echo "  ✗ {$name}\n"; }
}
$tech = '/API|시간이 초과|timeout|curl|OpenAI|HTTP|서버|키/ui';

echo "[고객 문구]\n";
$g = rag_customer_error_text(false);
$m = rag_customer_error_text(true);
ok('비회원 문구: 기술 용어 없음', !preg_match($tech, $g));
ok('비회원 문구: 카카오톡 안내 없음(A3 비회원 제외)', !str_contains($g, '카카오톡'));
ok('로그인 문구: 기술 용어 없음', !preg_match($tech, $m));
ok('로그인 문구: 카카오톡 채널 1:1 상담 끝말(화면 안내 상자 조건)', (bool) preg_match('/카카오톡\s*채널\s*1:1\s*상담/u', $m));

echo "[관리자 상세]\n";
ok('키 모양 가림', !str_contains(rag_fail_mask('Incorrect API key provided: sk-abcd1234efgh'), 'abcd1234'));
ok('상세 300자 제한', mb_strlen(rag_fail_mask(str_repeat('가', 500))) === 300);
[$c1] = rag_fail_from_curl(['errno' => 28, 'error' => 'Operation timed out', 'timeout' => 45]);
[$c2] = rag_fail_from_curl(['errno' => 7, 'error' => 'Failed to connect']);
ok('curl 28 → timeout', $c1 === 'timeout');
ok('curl 7 → network', $c2 === 'network');
$r = rag_fail('timeout', '45초 안에 응답 없음', false, ['step' => 2, 'elapsed' => 61.3, 'seconds' => 45.0, 'timeout' => 45]);
ok('fail: ok=false·고객 문구·관리자 이벤트', $r['ok'] === false && $r['error'] === $g && ($r['fail']['type'] ?? '') === 'ai_error' && ($r['fail']['step'] ?? 0) === 2);

echo "[로그 파일 — 화면·상담 로그 표에는 안 남김]\n";
$lf = $tmp . '/logs/ai-fail.log';
rag_log_fail('qc123', '차량 통행 그레이팅 010-1234-5678 a@b.co', $r, 7, $lf);
$line = json_decode((string) @file_get_contents($lf), true);
ok('파일에 한 줄(JSON): 원인·상담 키·질문', ($line['code'] ?? '') === 'timeout' && ($line['sid'] ?? '') === 'qc123' && str_contains($line['q'] ?? '', '그레이팅'));
ok('질문의 전화·이메일은 지움', !str_contains($line['q'] ?? '', '1234') && !str_contains($line['q'] ?? '', 'a@b.co'));
rag_log_fail('qc123', 'x', ['ok' => true], null, $lf);
ok('성공 결과는 기록 안 함', count(file($lf)) === 1);

echo "[목업 AI 서버]\n";
file_put_contents("{$tmp}/router.php", '<?php $mode = trim((string) @file_get_contents(__DIR__ . "/mode"));
if ($mode === "sleep") { sleep(3); }
header("Content-Type: application/json");
if ($mode === "api_error") { http_response_code(429); echo json_encode(["error" => ["message" => "Rate limit reached for sk-proj-abcdefgh1234", "type" => "requests"]]); return; }
if ($mode === "html") { http_response_code(502); header("Content-Type: text/html"); echo "<html>Bad Gateway</html>"; return; }
echo json_encode(["choices" => [["finish_reason" => "stop", "message" => ["role" => "assistant", "content" => "ok"]]]]);');
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$tmp}/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $tmp);
usleep(500000);
$url = "http://127.0.0.1:{$port}/v1/chat/completions";

file_put_contents("{$tmp}/mode", 'sleep');
$info = [];
$raw  = rag_curl_post($url, '{}', [], $info, 1);
ok('시간 초과: false + errno 28', $raw === false && ($info['errno'] ?? 0) === 28 && rag_fail_from_curl($info)[0] === 'timeout');

$info = [];
$raw  = rag_curl_post('http://127.0.0.1:1/x', '{}', [], $info, 2);
ok('연결 실패: false + network', $raw === false && rag_fail_from_curl($info)[0] === 'network');

$turn = static fn(string $mode) => (file_put_contents("{$tmp}/mode", $mode) !== false) ? rag_process([['role' => 'user', 'content' => '차량 통행 구간 그레이팅']], 'failtest' . getmypid()) : [];

$a = $turn('api_error');
ok('오류 응답(429): 고객에게 영문 오류문 안 보임', ($a['ok'] ?? true) === false && ($a['error'] ?? '') === $g);
ok('오류 응답(429): 관리자 기록 api_error·키 가림', ($a['fail']['code'] ?? '') === 'api_error' && str_contains($a['fail']['detail'] ?? '', 'Rate limit') && !str_contains($a['fail']['detail'] ?? '', 'abcdefgh'));

$b = $turn('html');
ok('HTML 응답(502): bad_response + HTTP 502', ($b['fail']['code'] ?? '') === 'bad_response' && ($b['fail']['http'] ?? 0) === 502 && ($b['error'] ?? '') === $g);

$c = $turn('ok');
ok('정상 응답은 그대로', ($c['ok'] ?? false) === true && !isset($c['fail']));

proc_terminate($srv);
array_map('unlink', array_merge(glob("{$tmp}/logs/*") ?: [], glob("{$tmp}/*.*") ?: [], glob("{$tmp}/mode") ?: []));
@rmdir("{$tmp}/logs");
@rmdir($tmp);
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
