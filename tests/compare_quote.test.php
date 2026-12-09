<?php
declare(strict_types=1);
/**
 * 비교견적(app/compare_quote.php, 마스터님 결정 2026-12-07~09) 테스트.
 *
 * 순수 함수(DB·외부 호출 없음):
 *  - CLOVA 응답 → 줄 글·표(개인정보 모양 지움), AI 답 JSON → 품목(10개까지, 쉼표 숫자, 개인정보 지움)
 *  - 부가세 판단: 견적서 글자 → ×1.1 계산 → 모르면 묻기, 단가 없으면 묻지 않음 / 부가세 포함 단가 → 별도 단가
 *  - 대안: 같은 제품이 있는 줄 = 견적서 단가보다 싼 것만(같은 규격 다른 업체 → 하중 등급 낮음, 그레이팅만, 등급 문구),
 *          없는 줄 = 싼 것으로 거르지 않음(가장 가까운 규격 → 높은 등급 → 낮은 등급)
 *  - 비교 결과·안내 글(시안 문장)·대화에 남길 글
 * API(로컬 테스트 DB(*_test)·curl 이 있을 때만 — 목업 CLOVA·OpenAI 127.0.0.1, 실제 외부 호출 없음):
 *  - 비회원 거부(회원 전용), 사진 → 비교 표, 부가세 묻기 → 칩 답 → 비교 표, [+] 담기(창 안 목록), 사진·전화번호는 대화·로그에 없음
 * 테스트가 만든 행: 로컬 테스트 DB 의 ai_sessions·chat_logs(상담 키 'qc…') — 끝에 지운다.
 * 실행: php tests/compare_quote.test.php
 */
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED & ~E_NOTICE);
$_SERVER['HTTPS'] = $_SERVER['HTTPS'] ?? '';
ob_start();
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/rag.php';
require_once __DIR__ . '/../app/compare_quote.php';

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond, $detail = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; }
    else       { $fail++; echo "  ✗ {$name}" . ($detail !== null ? '  — ' . mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 400) : '') . "\n"; }
}

/** CLOVA 응답 모양(fields + tables) */
function clova_json(array $lines, array $table): string
{
    $fields = [];
    foreach ($lines as $ln) {
        $ws = explode(' ', $ln);
        foreach ($ws as $i => $w) { $fields[] = ['inferText' => $w, 'lineBreak' => $i === count($ws) - 1]; }
    }
    $cells = [];
    foreach ($table as $r => $row) {
        foreach ($row as $c => $txt) {
            $cells[] = ['rowIndex' => $r, 'columnIndex' => $c, 'cellTextLines' => [['cellWords' => array_map(static fn($w) => ['inferText' => $w], explode(' ', $txt))]]];
        }
    }
    return json_encode(['version' => 'V2', 'images' => [['inferResult' => 'SUCCESS', 'fields' => $fields, 'tables' => [['cells' => $cells]]]]], JSON_UNESCAPED_UNICODE);
}

echo "[사진 읽기 — CLOVA 글·표, AI 답 정리]\n";
$cj = clova_json(['견 적 서', '담당 홍길동 010-1234-5678', '합계 1,100,000'], [['품명', '규격', '수량', '단가'], ['경계석', '180×200×1000', '30', '9,500'], ['전화', '031-123-4567', '', '']]);
$ot = cmp_clova_text($cj);
ok('줄 글: 줄바꿈 단위로 이어 붙임', $ot !== null && str_contains($ot['text'], '견 적 서') && str_contains($ot['text'], '합계 1,100,000'), $ot);
ok('표: 행마다 | 칸 |', $ot !== null && str_contains($ot['tables'][0], '| 경계석 | 180×200×1000 | 30 | 9,500 |'), $ot);
ok('전화번호 모양은 글·표 모두 지움', $ot !== null && !str_contains($ot['text'] . implode('', $ot['tables']), '1234-5678') && !str_contains(implode('', $ot['tables']), '123-4567'));
ok('실패 응답·JSON 아님 → null', cmp_clova_text('{"images":[{"inferResult":"FAILURE"}]}') === null && cmp_clova_text('nope') === null);

$pj = json_encode(['items' => [
    ['name' => '배수(빗물받이)경계석', 'spec' => '180×200×1000', 'qty' => 30, 'unit' => '개', 'unit_price' => '9,500'],
    ['name' => '홍길동 010-9876-5432', 'spec' => '', 'qty' => null, 'unit' => '', 'unit_price' => null],
    ['name' => '', 'spec' => 'x'],
    ['name' => '흄관 B형', 'spec' => 'D300×2500', 'qty' => '8', 'unit' => '본', 'unit_price' => 31000, 'unclear' => true],
], 'vat_phrase' => 'VAT 포함', 'supply_total' => '1,000,000', 'tax_total' => null, 'grand_total' => 1100000], JSON_UNESCAPED_UNICODE);
$pp = cmp_parse($pj);
ok('품목: 이름 없는 줄 빼고, 쉼표 숫자 → 정수, 수량 글 → 숫자', $pp !== null && count($pp['items']) === 3 && $pp['items'][0]['price'] === 9500
    && $pp['items'][2]['qty'] === 8.0 && $pp['items'][2]['unclear'] === true, $pp);
ok('개인정보 모양 지움(이름 칸의 전화번호)', $pp !== null && !str_contains(json_encode($pp, JSON_UNESCAPED_UNICODE), '9876'));
ok('부가세 문구·합계 읽음(VAT 포함 → included)', $pp !== null && $pp['vat'] === 'included' && $pp['supply'] === 1000000 && $pp['grand'] === 1100000 && $pp['tax'] === null);
$many = cmp_parse(json_encode(['items' => array_fill(0, 13, ['name' => '블록', 'qty' => 1, 'unit_price' => 100])]));
ok('10개까지만 + 더 있음 표시', $many !== null && count($many['items']) === CMP_MAX_ITEMS && $many['more'] === true);
ok('JSON 아님 → null', cmp_parse('not json') === null && cmp_parse('{"x":1}') === null);
ok('잘못 읽은 표기 바로잡기(12-09): 벤체종 → 벤치종·벤치l종 → 벤치1종, 규격 0600·$600·ø600 → Ø600, 바꾸기 전 글 남김',
    cmp_read_fix('U형 플륨관 (벤체종)', '310*275*2000') === ['U형 플륨관 (벤치종)', '310*275*2000', 'U형 플륨관 (벤체종) | 310*275*2000']
    && cmp_read_fix('U형플륨관(벤치l종)', '')[0] === 'U형플륨관(벤치1종)'
    && cmp_read_fix('주철 맨홀뚜껑', '0600 차도용')[1] === 'Ø600 차도용' && cmp_read_fix('주철 맨홀뚜껑', '$600')[1] === 'Ø600'
    && cmp_read_fix('주철 맨홀뚜껑', 'ø600*h80')[1] === 'Ø600*h80');
ok('바로잡지 않음: 0.5·10600·D300·300*0600 아닌 보통 규격', cmp_read_fix('흄관', 'D300*2500')[2] === '' && cmp_read_fix('부직포', '0.5T')[2] === ''
    && cmp_read_fix('관', '10600')[2] === '' && cmp_read_fix('그레이팅', '300*1000*50')[2] === '');
$fx = cmp_parse(json_encode(['items' => [['name' => 'U형 플륨관 (벤체종)', 'spec' => '310*275*2000', 'qty' => 10, 'unit_price' => 36000]]], JSON_UNESCAPED_UNICODE));
ok('cmp_parse 가 바로잡은 품명·읽은 글(read)을 줌', $fx !== null && $fx['items'][0]['name'] === 'U형 플륨관 (벤치종)' && $fx['items'][0]['read'] !== '', $fx);
ok('cmp_num: 0·음수·빈 값 → null', cmp_num(0) === null && cmp_num('') === null && cmp_num(-5) === null && cmp_num('12,000원') === 12000);

echo "[부가세 판단(12-09 결정)]\n";
ok('문구 → 포함/별도(AI 값 대신 문구로 판단)', cmp_vat_from_phrase('부가세 포함') === 'included' && cmp_vat_from_phrase('(VAT별도)') === 'excluded'
    && cmp_vat_from_phrase('부가세 미포함') === 'excluded' && cmp_vat_from_phrase('부가세 219,400') === '' && cmp_vat_from_phrase('운반비 포함') === '' && cmp_vat_from_phrase('') === '');
ok('합계 숫자가 OCR 글에 있어야 인정(쉼표 무시, 더 긴 숫자 안은 아님)', cmp_number_seen(2194000, '공급가액 2,194,000') && !cmp_number_seen(194000, '공급가액 2,194,000') && !cmp_number_seen(null, 'x'));
$kept = cmp_keep_seen(['vat' => 'included', 'vat_phrase' => '부가세 포함', 'supply' => 1000, 'tax' => 100, 'grand' => 1100, 'items' => []], '공급가액 1,000 세액 100');
ok('견적서에 없는 문구·합계는 버림(계산한 총액 1,100)', $kept['vat'] === '' && $kept['supply'] === 1000 && $kept['tax'] === 100 && $kept['grand'] === null, $kept);
ok('문구가 OCR 글에 있어야 인정(공백 무시)', cmp_vat_phrase_seen('VAT 별도', "단가는 VAT별도 입니다") && !cmp_vat_phrase_seen('부가세 포함', '공급가액 1,000 부가세 100'));
$it = static fn(array $prices, $qty = 1) => array_map(static fn($p) => ['name' => 'a', 'spec' => '', 'qty' => (float) $qty, 'unit' => '', 'price' => $p, 'unclear' => false], $prices);
$P = static fn(array $items, string $vat = '', ?int $s = null, ?int $t = null, ?int $g = null) => ['items' => $items, 'vat' => $vat, 'supply' => $s, 'tax' => $t, 'grand' => $g, 'more' => false];
ok('① 견적서 글자 포함 → in(text)', cmp_vat_decide($P($it([1000]), 'included')) === ['mode' => 'in', 'basis' => 'text']);
ok('① 견적서 글자 별도 → ex(text)', cmp_vat_decide($P($it([1000]), 'excluded')) === ['mode' => 'ex', 'basis' => 'text']);
ok('② 품목 합계 = 공급가액 → ex(calc)', cmp_vat_decide($P($it([1000, 2000], 2), '', 6000, 600, 6600)) === ['mode' => 'ex', 'basis' => 'calc']);
ok('② 품목 합계 = 총액 = 공급가액×1.1 → in(calc)', cmp_vat_decide($P($it([1100, 2200], 2), '', 6000, 600, 6600)) === ['mode' => 'in', 'basis' => 'calc']);
ok('② 총액만, 총액 = 합계×1.1 → ex(calc)', cmp_vat_decide($P($it([1000]), '', null, null, 1100)) === ['mode' => 'ex', 'basis' => 'calc']);
ok('② 반올림 차이(1%) 안은 같다고 봄', cmp_vat_decide($P($it([3333], 3), '', 10000)) === ['mode' => 'ex', 'basis' => 'calc']);
ok('③ 합계 정보 없음 → ask', cmp_vat_decide($P($it([1000, 2000]))) === ['mode' => 'ask', 'basis' => '']);
ok('③ 총액 = 합계인데 공급가액·세액 없음 → ask(포함인지 모름)', cmp_vat_decide($P($it([1000]), '', null, null, 1000))['mode'] === 'ask');
ok('단가가 하나도 없으면 묻지 않음(none)', cmp_vat_decide($P($it([null, null])))['mode'] === 'none');
ok('부가세 포함 → 별도: ÷1.1 반올림', cmp_ex_vat(11000, 'in') === 10000 && cmp_ex_vat(1595, 'in') === 1450 && cmp_ex_vat(9500, 'ex') === 9500 && cmp_ex_vat(null, 'in') === null);

echo "[대안 — 같은 제품이 있는 줄(견적서 단가보다 싼 것만, 낮은 등급은 그레이팅만)]\n";
$row = static fn(int $id, string $name, string $spec, int $price, string $vendor = '케이토목') => ['id' => $id, 'name' => $name, 'spec' => $spec, 'price' => $price, 'vendor_names' => $vendor];
$priceOf = static fn(array $r) => (int) $r['price'];
$mine = $row(1, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 70000);
$cands = [
    $mine,
    $row(2, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 61000, '동아산업'),
    $row(3, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 65000, '상용콘크리트'),
    $row(4, '중하중그레이팅 맨홀(집수정)용', '500*500*50', 58000),
    $row(5, '그레이팅 맨홀(집수정)용', '500*500*32', 41000),
    $row(6, '그레이팅 맨홀(집수정)용', '600*600*32', 30000),
    $row(7, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 0, '업체A'),
];
$item = ['name' => '안전중하중그레이팅 맨홀(집수정)용', 'spec' => '500×500×50', 'qty' => 4.0, 'unit' => '개', 'price' => 62000, 'unclear' => false];
$alts = cmp_alts_matched($item, $mine, $cands, 62000, $priceOf);
ok('같은 규격 다른 업체: 견적서 단가(62,000)보다 싼 것만(65,000·0원 제외), 업체명 붙임', ($alts[0]['product_id'] ?? 0) === 2 && $alts[0]['kind'] === 'same'
    && str_contains($alts[0]['spec'], '동아산업') && !in_array(3, array_column($alts, 'product_id'), true) && !in_array(7, array_column($alts, 'product_id'), true), $alts);
ok('하중 등급 낮음: 한 단계 낮은 등급 먼저(중하중 → 보행자용), 폭·길이 같은 것만(600 제외)', array_column($alts, 'product_id') === [2, 4, 5], array_column($alts, 'product_id'));
ok('등급별 사용 장소 문구(중하중 = 승용차, 표기 없음 = 보행자용)', ($alts[1]['tip'] ?? '') === CMP_TIP['car'] && ($alts[2]['tip'] ?? '') === CMP_TIP['pedestrian'] && $alts[0]['tip'] === '');
ok('견적서 단가가 없으면 대안 없음(싼지 알 수 없음)', cmp_alts_matched($item, $mine, $cands, null, $priceOf) === []);
$curb = $row(10, '배수(빗물받이)경계석', '180*200*1000', 9200);
$curbAlts = cmp_alts_matched(['name' => '배수(빗물받이)경계석', 'spec' => '180*200*1000'] + $item, $curb,
    [$curb, $row(11, '배수(빗물받이)경계석', '180*200*1000', 8800, '동아산업'), $row(12, '경계석', '180*200*1000', 5000)], 9500, $priceOf);
ok('그레이팅이 아니면 낮은 등급 대안 없음(같은 규격 다른 업체만)', array_column($curbAlts, 'product_id') === [11], $curbAlts);

$cv = static fn(int $id, string $spec, int $price, string $vendor = '케이토목') => $row($id, '주철뚜껑(우수/오수/전기/통신)', $spec, $price, $vendor);
$road = $cv(40, '600Ø*h70_B.S_차도용_오수', 90000);
$coverAlts = cmp_alts_matched(['name' => '주철뚜껑', 'spec' => '600*h70 차도용'] + $item, $road, [
    $road,
    $cv(41, '600Ø*h70_B.S_차도용_오수', 85000, '동아산업'),
    $cv(42, '600Ø*h70_B.S_보도용_오수', 70000),
    $cv(43, '600Ø*h70_B.S_보도용_우수', 60000),
    $cv(44, '600Ø*h70_B.S_보도용_오수', 65000, '업체B'),
], 95000, $priceOf);
ok('덮개류(주철뚜껑 차도용): 같은 규격 다른 업체 → 보도용(같은 쓰임 오수만, 우수 제외)·보도용은 같은 상품으로 보지 않음',
    array_column($coverAlts, 'product_id') === [41, 44, 42] && array_column($coverAlts, 'kind') === ['same', 'grade', 'grade'], $coverAlts);
ok('보도용 대안 문구 = 보행자용', ($coverAlts[1]['tip'] ?? '') === CMP_TIP['pedestrian']);
$blk = $row(50, '사각보도블록', '300*300*60', 1500);
ok('블록 등 다른 품목은 낮은 등급 대안 없음', cmp_alts_matched(['name' => '사각보도블록', 'spec' => '300*300*80'] + $item, $row(51, '사각보도블록', '300*300*80', 2000), [$blk], 2500, $priceOf) === []);

echo "[대안 — 같은 제품이 없는 줄(싼 것으로 거르지 않음)]\n";
$missItem = ['name' => '중하중그레이팅 수로용', 'spec' => '300×1000×40', 'qty' => 10.0, 'unit' => '개', 'price' => 45000, 'unclear' => false];
$mc = [
    $row(20, '중하중그레이팅 수로용', '300*1000*38', 47000),
    $row(21, '중하중그레이팅 수로용', '300*1000*44', 52000),
    $row(22, '중하중그레이팅 수로용', '300*1000*65', 60000),
    $row(23, '안전중하중그레이팅 수로용', '300*1000*50', 80000),
    $row(24, '그레이팅 수로용', '300*1000*32', 30000),
    $row(25, '경계석', '300*1000*40', 1000),
];
$ma = cmp_alts_missing($missItem, $mc, $priceOf);
ok('가장 가까운 규격 2개(같은 등급) → 높은 등급 → 낮은 등급, 다른 품목 제외', array_column($ma, 'product_id') === [20, 21, 23, 24], $ma);
ok('종류: near·near·up·grade, 낮은 등급만 문구', array_column($ma, 'kind') === ['near', 'near', 'up', 'grade'] && $ma[3]['tip'] === CMP_TIP['pedestrian'] && $ma[2]['tip'] === '');
ok('비싼 것도 보여 줌(47,000·52,000·80,000 > 45,000)', in_array(80000, array_column($ma, 'price'), true));
ok('규격 숫자가 없으면 대안 없음', cmp_alts_missing(['spec' => ''] + $missItem, $mc, $priceOf) === []);

echo "[비교 결과·안내 글]\n";
$parsed = ['items' => [
    ['name' => '배수(빗물받이)경계석', 'spec' => '180×200×1000', 'qty' => 30.0, 'unit' => '개', 'price' => 10450, 'unclear' => false],
    ['name' => '중하중그레이팅 수로용', 'spec' => '300×1000×40', 'qty' => 10.0, 'unit' => '개', 'price' => 49500, 'unclear' => false],
    ['name' => '흄관 B형', 'spec' => 'D300×2500', 'qty' => 8.0, 'unit' => '본', 'price' => null, 'unclear' => false],
    ['name' => '경계석', 'spec' => '?', 'qty' => null, 'unit' => '', 'price' => 1000, 'unclear' => true],
], 'vat' => 'included', 'supply' => null, 'tax' => null, 'grand' => null, 'more' => true];
$hume = $row(30, '흄관 B형', 'D300*2500', 30400);
$find = static fn(string $n, string $s) => match ($n) { '배수(빗물받이)경계석' => $curb, '흄관 B형' => $hume, default => null };
$candsOf = static fn(string $n, string $s) => $n === '중하중그레이팅 수로용' ? $mc : [];
$b = cmp_build($parsed, 'in', 'customer', $find, $candsOf, $priceOf);
ok('같은 제품 2줄·없는 상품 2줄(읽기 애매한 줄은 찾지 않음)', count($b['rows']) === 2 && count($b['miss']) === 2 && $b['miss'][1]['name'] === '경계석', $b);
ok('부가세 포함 단가 → 별도(10,450 → 9,500)', $b['rows'][0]['theirs'] === 9500 && $b['rows'][0]['ours'] === 9200);
ok('합계: 단가 있는 같은 제품만(경계석 30개) — 없는 상품·단가 없는 줄 제외', $b['totals'] === ['their' => 285000, 'our' => 276000, 'gap' => -9000, 'pct' => 3.2] && $b['no_price'] === 1, $b['totals']);
ok('없는 상품 줄에 대안', array_column($b['miss'][0]['alts'], 'product_id') === [20, 21, 23, 24]);
$sum = cmp_summary($b, 'text');
ok('안내 글: 읽은 수·찾은 수·회원가·제외·단가 없음·부가세·10개 넘음', str_contains($sum, '품목 4개를 읽어 같은 제품 2개를 찾았습니다. 개인회원가로 비교했습니다.')
    && str_contains($sum, '일치하는 상품이 없는 2개 품목은 금액 비교에서 제외했습니다.') && str_contains($sum, '단가가 없는 1개 품목')
    && str_contains($sum, '부가세 포함 금액으로 확인되어') && str_contains($sum, '나눠 찍어'), $sum);
ok('안내 글: 고객이 답한 부가세', str_contains(cmp_summary($b, 'answer'), '부가세 포함 금액이라고 하셔서')
    && str_contains(cmp_summary(['vat' => 'ex'] + $b, 'answer'), '부가세 별도 금액으로 비교했습니다.') && str_contains(cmp_summary(['tier' => 'corporate'] + $b, ''), '기업회원가'));
ok("안내 글에 ' · ' 묶음 없음", !str_contains($sum, ' · '));
$ut = cmp_user_text(['items' => [['name' => '경계석 010-1111-2222', 'spec' => '180×200', 'qty' => 3.0, 'unit' => '개', 'price' => 1, 'unclear' => false]]] + $parsed);
ok('대화에 남길 글: 앞머리 + 품목 줄', str_starts_with($ut, CMP_PREFIX) && str_contains($ut, '1) 경계석'));

// ── API(로컬 테스트 DB 에서만) ─────────────────────────────
$dbName = (string) ($config['db']['name'] ?? '');
$dbHost = (string) ($config['db']['host'] ?? '');
if (!preg_match('/_test$/', $dbName) || !in_array($dbHost, ['127.0.0.1', 'localhost', 'mysql'], true) || !db() || !function_exists('curl_init')) {
    echo "SKIP(API): 로컬 테스트 DB(*_test)·curl 에서만 실행합니다.\n";
    echo "\n결과: {$pass} 통과 / {$fail} 실패\n";
    ob_end_flush();
    exit($fail ? 1 : 0);
}
$pdo = db();
$uidTest = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$prod = $pdo->query("SELECT id, name, spec FROM products WHERE is_active = 1 AND price_b2c > 0 AND name LIKE '%경계석%' AND spec REGEXP '[0-9]+[*][0-9]+' ORDER BY id LIMIT 1")->fetch();
if ($uidTest <= 0 || !$prod) {
    echo "SKIP(API): 테스트 계정 또는 경계석 상품이 없습니다\n";
} else {
    $tmp = sys_get_temp_dir() . '/cmp_test_' . getmypid();
    @mkdir($tmp, 0777, true);
    $mockPort = 19700 + getmypid() % 250;
    file_put_contents("{$tmp}/router.php", '<?php $d = __DIR__; $n = (int) @file_get_contents("$d/n") + 1; file_put_contents("$d/n", (string) $n);
file_put_contents("$d/req-$n.json", file_get_contents("php://input")); file_put_contents("$d/hdr-$n.json", json_encode(getallheaders()));
$r = json_decode(file_get_contents("$d/responses.json"), true); header("Content-Type: application/json"); echo $r[$n - 1] ?? end($r);');
    $mock = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$mockPort}", "{$tmp}/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p1, $tmp);
    $port = 18700 + random_int(0, 250);
    $env  = ['OPENAI_CHAT_URL' => "http://127.0.0.1:{$mockPort}/v1/chat/completions", 'OPENAI_API_KEY' => 'test-not-a-key',
             'CLOVA_OCR_URL' => "http://127.0.0.1:{$mockPort}/ocr", 'CLOVA_OCR_SECRET' => 'test-not-a-secret'];
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'PATH'] as $k) { $env[$k] = (string) getenv($k); }
    $web = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', realpath(__DIR__ . '/../public')], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p2, null, $env);
    register_shutdown_function(static function () use ($mock, $web) { proc_terminate($mock); proc_terminate($web); });
    for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port) && @fsockopen('127.0.0.1', $mockPort)) { break; } usleep(100000); }
    $post = static function (array $body, ?string $cookie) use ($port): array {
        $ch = curl_init("http://127.0.0.1:{$port}/api/chat/quick.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 60]);
        if ($cookie !== null) { curl_setopt($ch, CURLOPT_COOKIE, $cookie); }
        $raw = (string) curl_exec($ch);
        curl_close($ch);
        return json_decode($raw, true) ?? ['raw' => mb_substr($raw, 0, 300)];
    };
    $mockSeq = static function (array $responses) use ($tmp): void {
        file_put_contents("{$tmp}/responses.json", json_encode($responses, JSON_UNESCAPED_UNICODE));
        @unlink("{$tmp}/n");
        array_map('unlink', glob("{$tmp}/req-*.json") ?: []);
    };
    $say = static fn(string $t) => json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $t]]]], JSON_UNESCAPED_UNICODE);
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    $pName = (string) $prod['name'];
    $pSpec = implode('×', array_slice(quick_match_nums(quick_match_spec_text((string) $prod['spec'])), 0, 3));
    $items = static fn(string $vat) => $say(json_encode(['items' => [
        ['name' => $pName, 'spec' => $pSpec, 'qty' => 30, 'unit' => '개', 'unit_price' => 999999],
        ['name' => '없는자재테스트 홍길동 010-9876-5432', 'spec' => '123×456', 'qty' => 2, 'unit' => '개', 'unit_price' => 5000],
    ], 'vat_phrase' => $vat], JSON_UNESCAPED_UNICODE));
    $clova = clova_json(['견적서 담당 010-9876-5432', '단가는 부가세 별도'], [['품명', '단가'], [$pName, '999,999']]);

    echo "[API — 회원 전용]\n";
    $d = $post(['action' => 'new'], null);
    $gsid = (string) ($d['sid'] ?? '');
    $mockSeq([$clova, $items('부가세 별도')]);
    $d = $post(['action' => 'photo', 'sid' => $gsid, 'image' => $png, 'consent' => true], null);
    ok('비회원 사진 → 로그인 필요(외부 호출 없음)', ($d['ok'] ?? null) === false && !empty($d['login_required']) && str_contains((string) ($d['error'] ?? ''), '회원 전용') && !is_file("{$tmp}/n"), $d);
    $d = $post(['action' => 'cmp_add', 'sid' => $gsid, 'product_id' => (int) $prod['id'], 'qty' => 3], null);
    ok('비회원 [+] → 로그인 필요', !empty($d['login_required']), $d);

    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    $_SESSION = ['user' => ['id' => $uidTest, 'role' => 'customer', 'name' => '[TEST] 회원', 'email' => 'cust@test.local'], 'cart' => []];
    $cookie = session_name() . '=' . session_id();
    session_write_close();
    $sess = static function () use ($cookie): array {
        session_id(explode('=', $cookie, 2)[1]);
        session_start();
        $s = $_SESSION;
        session_write_close();
        return $s;
    };

    echo "[API — 사진 → 비교 표]\n";
    $d = $post(['action' => 'new'], $cookie);
    $sid = (string) ($d['sid'] ?? '');
    $mockSeq([$clova, $items('부가세 별도')]);
    $d = $post(['action' => 'photo', 'sid' => $sid, 'image' => $png, 'consent' => true], $cookie);
    $ev = $d['events'][0] ?? [];
    ok('비교 표(compare_quote): 같은 제품 1줄·없는 상품 1줄·개인회원가', ($d['ok'] ?? false) && ($ev['type'] ?? '') === 'compare_quote' && count($ev['rows'] ?? []) === 1
        && count($ev['miss'] ?? []) === 1 && ($ev['tier'] ?? '') === 'customer' && ($ev['rows'][0]['theirs'] ?? 0) === 999999, $d);
    ok("'나' 글은 비교견적 앞머리(화면은 '견적서 사진 1장')", str_starts_with((string) ($d['asked'] ?? ''), CMP_PREFIX));
    ok('안내 글: 시안 문장', str_contains((string) ($d['text'] ?? ''), '품목 2개를 읽어 같은 제품 1개를 찾았습니다.'), $d['text'] ?? '');
    $r1 = json_decode((string) @file_get_contents("{$tmp}/req-1.json"), true);
    $h1 = json_decode((string) @file_get_contents("{$tmp}/hdr-1.json"), true);
    ok('CLOVA 요청: V2·표 추출·사진 base64·비밀키 머리글', ($r1['version'] ?? '') === 'V2' && ($r1['enableTableDetection'] ?? false) === true
        && ($r1['images'][0]['format'] ?? '') === 'png' && ($r1['images'][0]['data'] ?? '') !== '' && ($h1['X-OCR-SECRET'] ?? $h1['X-Ocr-Secret'] ?? '') === 'test-not-a-secret');
    $r2 = json_decode((string) @file_get_contents("{$tmp}/req-2.json"), true);
    ok('AI 요청: gpt-4o-mini 1회·글만(사진 없음)·전화번호 지움', ($r2['model'] ?? '') === 'gpt-4o-mini' && !is_file("{$tmp}/req-3.json")
        && !str_contains((string) json_encode($r2), 'base64') && !str_contains((string) json_encode($r2, JSON_UNESCAPED_UNICODE), '9876'));
    $saved = $pdo->prepare('SELECT messages FROM ai_sessions WHERE session_key = ?');
    $saved->execute([$sid]);
    $ph = (string) $saved->fetchColumn();
    $lg = $pdo->prepare('SELECT CONCAT(user_msg, assistant_txt, COALESCE(events_json, "")) FROM chat_logs WHERE session_key = ?');
    $lg->execute([$sid]);
    $lgText = (string) $lg->fetchColumn();
    ok('대화·상담 로그에 사진·전화번호 없음, 비교 표는 로그에 남음(이전 대화에서 다시 보기)', $ph !== '' && !str_contains($ph, 'base64') && !str_contains($ph, '9876')
        && str_contains($lgText, 'compare_quote') && !str_contains($lgText, 'base64') && !str_contains($lgText, '9876'));
    $ld = $post(['action' => 'load', 'sid' => $sid], $cookie);
    $types = [];
    foreach ($ld['msgs'] ?? [] as $m) { foreach ($m['events'] ?? [] as $e) { $types[] = $e['type'] ?? ''; } }
    ok("다시 열기: 비교 표 그대로, '나' 글 = 견적서 사진 1장", in_array('compare_quote', $types, true) && ($ld['msgs'][0]['text'] ?? '') === '견적서 사진 1장', $ld);

    echo "[API — [+] 담기]\n";
    $d = $post(['action' => 'cmp_add', 'sid' => $sid, 'product_id' => (int) $prod['id'], 'qty' => 29.5], $cookie);
    ok('견적서 수량(올림 30)으로 이 대화의 창 안 목록에(사이트 견적서 아님)', ($d['ok'] ?? false) && ($sess()['qc_list_' . $sid][(int) $prod['id']] ?? 0) === 30
        && ($d['quote']['items'][0]['quantity'] ?? 0) === 30 && ($sess()['cart'] ?? []) === [], $d);
    $d = $post(['action' => 'cmp_add', 'sid' => $sid, 'product_id' => 0, 'qty' => 1], $cookie);
    ok('없는 상품은 담지 않음', ($d['ok'] ?? null) === false);

    echo "[API — 부가세 묻기 → 칩 답 → 비교 표]\n";
    $d = $post(['action' => 'new'], $cookie);
    $vsid = (string) ($d['sid'] ?? '');
    $mockSeq([$clova, $items('부가세 포함')]);   // 견적서에 없는 문구 → 버리고 묻기
    $d = $post(['action' => 'photo', 'sid' => $vsid, 'image' => $png, 'consent' => true], $cookie);
    $ev = $d['events'][0] ?? [];
    ok('합계 정보 없음·AI 가 지어낸 부가세 문구는 버림 → 표 대신 질문 + 칩 2개', ($d['ok'] ?? false) && ($ev['type'] ?? '') === 'compare_vat_ask' && count($ev['options'] ?? []) === 2
        && str_contains((string) $d['text'], '부가세가 포함된 금액인가요?'), $d);
    ok('세션에는 읽은 품목만(사진 없음)', is_array($sess()['qc_cmp_' . $vsid] ?? null) && !str_contains(json_encode($sess()['qc_cmp_' . $vsid]), 'base64'));
    $mockSeq([$say('{}')]);
    $d = $post(['action' => 'compare_vat', 'sid' => $vsid, 'answer' => 'in'], $cookie);
    $ev = $d['events'][0] ?? [];
    ok("답 '포함' → 부가세 뺀 단가로 비교(999,999 → 909,090)·외부 호출 없음", ($d['ok'] ?? false) && ($ev['type'] ?? '') === 'compare_quote' && ($ev['vat'] ?? '') === 'in'
        && ($ev['rows'][0]['theirs'] ?? 0) === 909090 && str_contains((string) $d['text'], '부가세 포함 금액이라고 하셔서') && !is_file("{$tmp}/n"), $d);
    ok('세션의 읽은 품목은 지움', !isset($sess()['qc_cmp_' . $vsid]));
    $d = $post(['action' => 'compare_vat', 'sid' => $vsid, 'answer' => 'ex'], $cookie);
    ok('두 번 답하면 안내(다시 올려 주세요)', ($d['ok'] ?? null) === false && str_contains((string) ($d['error'] ?? ''), '다시 올려'), $d);

    echo "[API — 읽기 실패]\n";
    $mockSeq([json_encode(['images' => [['inferResult' => 'FAILURE']]])]);
    $d = $post(['action' => 'photo', 'sid' => $sid, 'image' => $png, 'consent' => true], $cookie);
    ok('글을 못 읽은 사진 → 다시 찍어 올려 달라는 안내', ($d['ok'] ?? null) === false && str_contains((string) ($d['error'] ?? ''), '품목'), $d);

    $del = $pdo->prepare("DELETE FROM chat_logs WHERE session_key IN (?, ?, ?)");
    $del->execute([$sid, $vsid, $gsid]);
    $del = $pdo->prepare("DELETE FROM ai_sessions WHERE session_key IN (?, ?, ?)");
    $del->execute([$sid, $vsid, $gsid]);
    array_map('unlink', glob("{$tmp}/*") ?: []);
    @rmdir($tmp);
}

echo "[점검 화면 묶음(12-09)]\n";
$ev1 = ['type' => 'compare_quote', 'rows' => [
        ['name' => '칼라 맨홀뚜껑', 'spec' => 'D648 우수', 'product_id' => 7, 'our_name' => '칼라맨홀뚜껑', 'our_spec' => 'D648_우수'],              // 옛 기록(score 없음) → 다시 계산 = 3
        ['name' => 'U형 플륨관 (벤치종)', 'spec' => '310*275*2000', 'read' => 'U형 플륨관 (벤체종) | 310*275*2000', 'product_id' => 9, 'our_name' => 'U형플륨관(벤치1종)', 'our_spec' => '310*275*2000*32T', 'score' => 2],
    ], 'miss' => [
        ['name' => '배수매트', 'spec' => '1m*30m', 'alts' => []],
        ['name' => '배수 매트', 'spec' => '1m*20m', 'alt_n' => 2, 'unclear' => true],
    ]];
$ev2 = ['type' => 'compare_quote', 'rows' => [
        ['name' => 'U형 플륨관 (벤치종)', 'spec' => '310*275*2000', 'product_id' => 9, 'our_name' => 'U형플륨관(벤치1종)', 'our_spec' => '310*275*2000*32T', 'score' => 2],
    ], 'miss' => [['name' => '흄관 분기구', 'spec' => '흄관*PE D300']]];
$rv = cmp_review([['at' => '2026-12-09', 'ev' => $ev2], ['at' => '2026-12-08', 'ev' => $ev1], ['at' => '2026-12-08', 'ev' => ['type' => 'product_cards']]]);
ok('장·줄·찾은 줄·이름 같음 수', $rv['sheets'] === 2 && $rv['lines'] === 6 && $rv['found'] === 3 && $rv['exact'] === 1 && $rv['unclear'] === 1, $rv);
ok('못 찾은 품목: 띄어쓰기만 다른 품명은 한 묶음, 건수 많은 순, 규격 예·대안·애매 수', count($rv['missing']) === 2 && $rv['missing'][0]['count'] === 2
    && $rv['missing'][0]['examples'] === ['1m*30m', '1m*20m'] && $rv['missing'][0]['with_alts'] === 1 && $rv['missing'][0]['unclear'] === 1
    && $rv['missing'][1]['name'] === '흄관 분기구', $rv['missing']);
ok('비슷한 이름으로 찾은 줄: 같은 짝은 한 줄(2건, 최근 날짜)', count($rv['similar']) === 1 && $rv['similar'][0]['count'] === 2 && $rv['similar'][0]['last'] === '2026-12-09', $rv['similar']);
ok('바로잡은 표기: 읽은 글 → 바꾼 글', count($rv['fixed']) === 1 && $rv['fixed'][0]['now'] === 'U형 플륨관 (벤치종) | 310*275*2000', $rv['fixed']);

echo "\n결과: {$pass} 통과 / {$fail} 실패\n";
ob_end_flush();
exit($fail ? 1 : 0);
