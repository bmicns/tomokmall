<?php
declare(strict_types=1);
/**
 * 상담 도구 반복(rag_process) 회귀 테스트 — 로컬 목업 OpenAI 서버(127.0.0.1)로 응답을 정해 두고 실행, 실제 OpenAI 호출 없음.
 *
 * 배경: 2026-10-29 실제 GPT-4o 자재 설명 시험에서 도구만 3번 부르고 반복 한도에 닿아 '오류 없이 빈 답변'(ok=true, text='')이 2건 나옴.
 * 확인: ① 도구만 부르다 한도에 닿으면 도구 없이(tool_choice=none) 최종 답을 1회 더 받아 돌려줌
 *       ② 그 요청도 빈 답이면 빈 답변 대신 오류(ok=false)로 알림 ③ 보통 답변은 추가 요청 없음
 *       ④ OPENAI_CHAT_URL 은 127.0.0.1 목업만 허용(그 밖의 주소는 무시)
 *       ⑤ 검색 약속 → 강제 검색: OpenAI 는 도구를 지정하면 finish_reason='stop'+도구 호출로 답한다 — 도구를 실행해야 함(재시험 2에서 빈 답변 원인),
 *          도구도 답도 없으면 버린 안내 문장을 돌려줌, '알려 주시면 찾아 드리겠습니다' 같은 조건부 안내는 강제 검색하지 않음
 *       ⑥ 바로 묻는 질문('흄관 300mm 있어요?') → 되묻는 답 대신 검색 먼저, 표가 비면 되물은 답으로, 스위치를 끄면 예전처럼(마스터님 결정 2026-12-22)
 * 실행: DB_HOST=127.0.0.1 DB_NAME=tomokmall_test DB_USER=… DB_PASS=… php tests/rag_process_loop.test.php
 */
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED & ~E_NOTICE);
$_SERVER['HTTPS'] = $_SERVER['HTTPS'] ?? '';
$tmp = sys_get_temp_dir() . '/rag_loop_test_' . getmypid();
@mkdir($tmp, 0777, true);
$port = 19600 + getmypid() % 300;
putenv("OPENAI_CHAT_URL=http://127.0.0.1:{$port}/v1/chat/completions");
putenv('OPENAI_API_KEY=test-not-a-key');
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/rag.php';

$dbName = (string) ($config['db']['name'] ?? '');
if (!preg_match('/_test$/', $dbName) || !db()) {
    echo "SKIP: 로컬 테스트 DB(*_test)에서만 실행합니다(프롬프트 생성에 DB 사용).\n";
    exit(0);
}
$pass = 0; $fail = 0;
function ok(string $name, bool $cond): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; }
    else       { $fail++; echo "  ✗ {$name}\n"; }
}
// 목업: 요청마다 responses.json 의 다음 응답을 돌려주고, 받은 요청 본문을 req-N.json 으로 남긴다
file_put_contents("{$tmp}/router.php", '<?php $d = __DIR__; $n = (int) @file_get_contents("$d/n") + 1; file_put_contents("$d/n", (string) $n);
file_put_contents("$d/req-$n.json", file_get_contents("php://input")); $r = json_decode(file_get_contents("$d/responses.json"), true);
header("Content-Type: application/json"); echo json_encode($r[$n - 1] ?? end($r), JSON_UNESCAPED_UNICODE);');
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$tmp}/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $tmp);
usleep(400000);
$toolCall = static fn(int $i) => ['choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null,
    'tool_calls' => [['id' => "call_{$i}", 'type' => 'function', 'function' => ['name' => 'material_info', 'arguments' => '{"topic":"[테스트]흄관"}']]]]]]];
$answer = static fn(string $t) => ['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $t]]]];
$run = static function (array $responses, string $say = '흄관은 무슨 KS 규격 제품을 쓰면 돼요?', string $style = 'consult') use ($tmp): array {
    array_map('unlink', glob("{$tmp}/req-*.json") ?: []);
    @unlink("{$tmp}/n");
    file_put_contents("{$tmp}/responses.json", json_encode($responses, JSON_UNESCAPED_UNICODE));
    $res = rag_process([['role' => 'user', 'content' => $say]], 'loop-test', $style);
    $reqs = [];
    foreach (range(1, (int) @file_get_contents("{$tmp}/n")) as $i) { $reqs[] = json_decode((string) @file_get_contents("{$tmp}/req-{$i}.json"), true); }
    return [$res, $reqs];
};
echo "[추론 모델(gpt-6-luna) 요청·응답 바꾸기 — 순수 함수 (2026-12-10)]\n";
ok('추론 모델 판정: gpt-6-luna·gpt-5.6-luna 는 맞고 gpt-4o·gpt-4o-mini 는 아님', rag_is_reasoning_model('gpt-6-luna') && rag_is_reasoning_model('gpt-5.6-luna') && !rag_is_reasoning_model('gpt-4o') && !rag_is_reasoning_model('gpt-4o-mini'));
ok('Chat Completions 추가 설정: 추론 모델만 reasoning_effort, 한도 칸 이름', rag_model_params('gpt-6-luna') === ['reasoning_effort' => 'none'] && rag_model_params('gpt-4o') === []
    && rag_max_tokens_key('gpt-6-luna') === 'max_completion_tokens' && rag_max_tokens_key('gpt-4o') === 'max_tokens');
$chatReq = ['model' => 'gpt-6-luna', 'stream' => false, 'tool_choice' => ['type' => 'function', 'function' => ['name' => 'search_products']],
    'tools' => [['type' => 'function', 'function' => ['name' => 'search_products', 'description' => '상품 검색', 'parameters' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]]]]],
    'messages' => [['role' => 'system', 'content' => 'S'], ['role' => 'user', 'content' => '[테스트] 그레이팅'],
        ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"query":"그레이팅"}']]]],
        ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"products":[]}'], ['role' => 'system', 'content' => '지금 검색한다']]];
$rp = rag_responses_payload($chatReq, 'low');
ok('Responses 요청: 추론 low·저장 안 함·도구 모양·지정 도구', $rp['model'] === 'gpt-6-luna' && $rp['reasoning'] === ['effort' => 'low'] && $rp['store'] === false
    && $rp['tools'][0]['name'] === 'search_products' && !isset($rp['tools'][0]['function']) && $rp['tool_choice'] === ['type' => 'function', 'name' => 'search_products'] && !isset($rp['messages']), $rp);
ok('Responses 요청: 도구 호출·도구 결과·중간 안내가 순서대로', array_map(static fn($i) => $i['type'] ?? $i['role'], $rp['input']) === ['system', 'user', 'function_call', 'function_call_output', 'system']
    && $rp['input'][2] === ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'search_products', 'arguments' => '{"query":"그레이팅"}']
    && $rp['input'][3] === ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '{"products":[]}'], $rp['input']);
ok("Responses 요청: tool_choice 'none' 은 그대로", rag_responses_payload(['model' => 'gpt-6-luna', 'tool_choice' => 'none', 'messages' => []], 'low')['tool_choice'] === 'none');
$rc = rag_responses_to_chat(['error' => null, 'output' => [['type' => 'reasoning', 'summary' => []],
    ['type' => 'function_call', 'call_id' => 'call_9', 'name' => 'search_products', 'arguments' => '{"query":"수로관"}']], 'usage' => ['input_tokens' => 10]]);
ok('Responses 응답(도구 호출) → Chat 모양', ($rc['choices'][0]['finish_reason'] ?? '') === 'tool_calls' && $rc['choices'][0]['message']['content'] === null
    && ($rc['choices'][0]['message']['tool_calls'][0] ?? null) === ['id' => 'call_9', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"query":"수로관"}']] && !isset($rc['error']), $rc);
$rc = rag_responses_to_chat(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '[테스트] 답입니다.']]]]]);
ok('Responses 응답(글) → Chat 모양', ($rc['choices'][0]['finish_reason'] ?? '') === 'stop' && ($rc['choices'][0]['message']['content'] ?? '') === '[테스트] 답입니다.' && !isset($rc['choices'][0]['message']['tool_calls']));
ok('Responses 오류는 오류 그대로', (rag_responses_to_chat(['error' => ['message' => 'x', 'code' => 'pc_blocked']])['error']['code'] ?? '') === 'pc_blocked');
ok("답 끝 표시 글자('[END] [PROMPT]' 뒤 다시 쓴 답) 잘라 냄, 보통 답은 그대로", rag_model_text_clean("폭을 알려 주세요. [END] [PROMPT] 폭을 알려 주세요.") === '폭을 알려 주세요.' && rag_model_text_clean("그대로입니다.\n- 제품: 1개") === "그대로입니다.\n- 제품: 1개");

try {
    ok('OPENAI_CHAT_URL: 127.0.0.1 목업만 허용', $config['openai']['chat_url'] === "http://127.0.0.1:{$port}/v1/chat/completions");

    echo "[도구만 부르다 반복 한도]\n";
    [$r1, $q1] = $run([$toolCall(1), $toolCall(2), $toolCall(3), $answer('[테스트] 최종 답변입니다.')]);
    ok('빈 답변 대신 최종 답(ok, 본문 있음)', $r1['ok'] === true && $r1['text'] === '[테스트] 최종 답변입니다.');
    ok('추가 요청은 1회, 도구 없이(tool_choice=none) + 앞선 도구 결과 포함', count($q1) === 4 && ($q1[3]['tool_choice'] ?? '') === 'none'
        && count(array_filter($q1[3]['messages'], static fn($m) => ($m['role'] ?? '') === 'tool')) === 3 && ($q1[2]['tool_choice'] ?? '') === 'auto');

    [$r2, $q2] = $run([$toolCall(1), $toolCall(2), $toolCall(3), $answer('')]);
    ok('추가 요청도 빈 답이면 빈 답변 대신 오류로 알림', $r2['ok'] === false && $r2['text'] === '' && ($r2['error'] ?? '') !== '' && count($q2) === 4);

    echo "[보통 답변]\n";
    [$r3, $q3] = $run([$toolCall(1), $answer('[테스트] 도구 결과를 보고 답합니다.')]);
    ok('도구 1회 → 답: 추가 요청 없음', $r3['ok'] === true && $r3['text'] === '[테스트] 도구 결과를 보고 답합니다.' && count($q3) === 2);
    [$r4, $q4] = $run([$answer('[테스트] 바로 답합니다.')]);
    ok('도구 없이 바로 답: 요청 1회', $r4['ok'] === true && $r4['text'] === '[테스트] 바로 답합니다.' && count($q4) === 1);

    echo "[검색 약속 → 강제 검색(OpenAI 는 도구를 지정하면 finish_reason='stop' 으로 돌려줌)]\n";
    $forced = ['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => null,
        'tool_calls' => [['id' => 'call_s', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"query":"인터로킹 블록","spec_mm":80}']]]]]]];
    [$r5, $q5] = $run([$answer('80mm 블록을 찾아 드릴게요. 잠시만 기다려 주세요.'), $forced, $answer('[테스트] 검색 결과를 안내합니다.')]);
    ok("강제 검색 응답(finish_reason='stop' + 도구 호출)도 도구를 실행하고 답함", $r5['ok'] === true && $r5['text'] === '[테스트] 검색 결과를 안내합니다.'
        && array_column($r5['tools'] ?? [], 'name') === ['search_products'] && ($q5[1]['tool_choice']['function']['name'] ?? '') === 'search_products' && count($q5) === 3);
    [$r6, $q6] = $run([$answer('80mm 블록을 찾아 드릴게요. 잠시만 기다려 주세요.'), $answer('')]);
    ok('강제 검색에도 도구·답이 없으면 버렸던 안내 문장을 돌려줌(빈 답변 아님)', $r6['ok'] === true && $r6['text'] === '80mm 블록을 찾아 드릴게요. 잠시만 기다려 주세요.' && count($q6) === 2);
    [$r7, $q7] = $run([$answer('차량이 올라가면 80mm 이상이 필요합니다. 면적을 알려 주시면 찾아 드리겠습니다.')]);
    ok('조건부 안내는 강제 검색하지 않고 그대로 답함', $r7['ok'] === true && str_contains($r7['text'], '면적을 알려 주시면') && count($q7) === 1);

    echo "[바로 묻는 질문 → 검색 먼저(마스터님 결정 2026-12-22)]\n";
    $ask = '알맞은 흄관을 고르려면 설치 장소와 설치 길이를 알려 주세요.';
    $search = static fn(string $args) => ['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => null,
        'tool_calls' => [['id' => 'call_d', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => $args]]]]]]];
    [$d1, $dq1] = $run([$answer($ask), $search('{"query":"흄관","spec_mm":300}'), $answer('[테스트] 네, 내경 300mm 흄관이 있습니다.')], '흄관 300mm 있어요? 길이는 몇 미터짜리예요?');
    ok('되묻는 답은 버리고 search_products 를 지정해 다시 요청 → 표와 답', $d1['ok'] === true && $d1['text'] === '[테스트] 네, 내경 300mm 흄관이 있습니다.'
        && ($dq1[1]['tool_choice']['function']['name'] ?? '') === 'search_products' && count($dq1) === 3
        && in_array('product_cards', array_column($d1['events'] ?? [], 'type'), true));
    [$d2, $dq2] = $run([$answer($ask), $search('{"query":"[테스트]없는품목zzz"}'), $answer('요청하신 조건과 일치하는 상품이 없습니다.')], '[테스트]없는품목 흄관 가격 알려 주세요.');
    ok('검색해도 표가 비면 일치 없음이라고 단정하지 않고 처음에 되물은 답', $d2['ok'] === true && $d2['text'] === $ask, $d2['text'] ?? '');
    ai_direct_inquiry_enabled(false);
    [$d3, $dq3] = $run([$answer($ask)], '흄관 300mm 있어요?');
    ok('스위치를 끄면 예전처럼 되묻는 답 그대로(요청 1회)', $d3['ok'] === true && $d3['text'] === $ask && count($dq3) === 1);
    ai_direct_inquiry_enabled(true);
    [$d4, $dq4] = $run([$answer('설치 면적(㎡)을 알려 주세요.')], '인도에 깔 보도블록 추천해 주세요.');
    ok("바로 묻는 질문이 아니면('추천해 주세요') 검색을 강제하지 않음", $d4['ok'] === true && count($dq4) === 1);

    echo "[도구와 함께 온 중간 글 — 2026-11-02 실제 GPT-4o: '검색해 볼게요'·'오류가 발생했습니다'·검색 전 추측성 종류 설명이 최종 답 앞에 붙음]\n";
    $withText = static fn(string $t, string $name, string $args, int $i) => ['choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => $t,
        'tool_calls' => [['id' => "call_t{$i}", 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $args]]]]]]];
    [$r8] = $run([$withText('보차도 블록: 견고하며 오염에 강합니다. 잠시만 기다려 주세요.', 'search_products', '{"queries":["인터로킹 블록"],"spec_mm":80,"spec_strict":true,"area_m2":30}', 1),
                  $answer('[테스트] 표의 80mm 제품 중에서 골라 주세요.')]);
    ok('최종 답이 있으면 도구 호출과 함께 온 글은 버림(추측성 설명·기다림 안내가 손님에게 안 보임)', $r8['ok'] === true && $r8['text'] === '[테스트] 표의 80mm 제품 중에서 골라 주세요.');
    $cards8 = array_values(array_filter($r8['events'] ?? [], static fn($e) => ($e['type'] ?? '') === 'product_cards'));
    ok("queries 1개만(query 없이) 보낸 검색도 오류 없이 상품 표(실제 GPT-4o 가 보낸 형태)", $cards8 !== [] && count($cards8[0]['products'] ?? []) > 0
        && !str_contains(json_encode($r8['tools'] ?? [], JSON_UNESCAPED_UNICODE), 'query 파라미터'));
    [$r9] = $run([$withText('[테스트] 흄관 자료를 확인해 볼게요.', 'material_info', '{"topic":"[테스트]흄관"}', 2), $toolCall(3), $toolCall(4), $answer('')]);
    ok('최종 답이 끝내 비면 중간 글을 대신 돌려줌(빈 답변 방지)', $r9['ok'] === true && $r9['text'] === '[테스트] 흄관 자료를 확인해 볼게요.');
} finally {
    proc_terminate($srv);
    exec('rm -rf ' . escapeshellarg($tmp));
}
putenv('OPENAI_CHAT_URL=https://example.com/v1/chat/completions');
$cfg = require __DIR__ . '/../app/config.php';
ok('그 밖의 주소는 무시하고 OpenAI 기본 주소', ($cfg['openai']['chat_url'] ?? '') === 'https://api.openai.com/v1/chat/completions');

echo "\n결과: {$pass} 통과 / {$fail} 실패\n";
exit($fail > 0 ? 1 : 0);
