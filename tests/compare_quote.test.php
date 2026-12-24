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
$row = static fn(int $id, string $name, string $spec, int $price, string $vendor = '케이토목', string $unit = '개') => ['id' => $id, 'name' => $name, 'spec' => $spec, 'price' => $price, 'vendor_names' => $vendor, 'unit' => $unit];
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
$blkAlts = cmp_alts_matched(['name' => '사각보도블록', 'spec' => '300*300*80'] + $item, $row(51, '사각보도블록', '300*300*80', 2000), [$blk], 2500, $priceOf);
ok("블록은 '하중 등급 낮음'이 아니라 '두께가 얇은 상품'으로(12-10)", array_column($blkAlts, 'kind') === ['thin'] && !in_array('grade', array_column($blkAlts, 'kind'), true), $blkAlts);

echo "[판매 단위(12-10) — 세는 방법이 같은 단위끼리 비교, 다르면 맞출 수 있을 때만 맞춤]\n";
ok('단위 묶음: m2·m²·㎡·m 2 = 면적, 개·EA·장·본·조 = 낱개, M = 길이, 빈 글자 = 모름',
    cmp_unit_class('m 2') === 'm2' && cmp_unit_class('M²') === 'm2' && cmp_unit_class('㎡') === 'm2' && cmp_unit_class('헤베') === 'm2'
    && cmp_unit_class('EA') === 'ea' && cmp_unit_class('장') === 'ea' && cmp_unit_class('본') === 'ea' && cmp_unit_class('조') === 'ea'
    && cmp_unit_class('M') === 'm' && cmp_unit_class('롤') === 'roll' && cmp_unit_class('') === '' && cmp_unit_class('박스') === '박스');
ok('상품 단위: 단위 칸, 없으면 규격 글의 단위', cmp_row_unit(['unit' => 'm²', 'spec' => '']) === 'm²' && cmp_row_unit(['unit' => null, 'spec' => '규격: 230*114*60T | 중량: 3kg | 단위: m 2']) === 'm 2');
ok('같은지: 같음 true · 다름 false · 상품 단위 모름 false · 견적서 단위 모름 null',
    cmp_unit_same('m2', ['unit' => '㎡']) === true && cmp_unit_same('m2', ['unit' => '개']) === false && cmp_unit_same('m2', ['spec' => '230*114*60T']) === false && cmp_unit_same('', ['unit' => '개']) === null);
$sameU = cmp_alts_matched($item, $mine, [$mine, $row(2, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 61000, '동아산업', 'm2'), $row(8, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 60000, '업체C', 'EA')], 62000, $priceOf);
ok('같은 규격 다른 업체: 단위를 맞출 수 없는 상품(그레이팅 m²)은 빼고 같은 묶음(EA)은 남김', array_column($sameU, 'product_id') === [8], $sameU);
$noUnit = cmp_alts_matched(['unit' => ''] + $item, $mine, [$mine, $row(2, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 61000, '동아산업', 'm2'), $row(8, '안전중하중그레이팅 맨홀(집수정)용', '500*500*50', 60000, '업체C')], 62000, $priceOf);
ok('견적서 단위를 못 읽었으면 같은 우리 상품의 단위(개)가 기준', array_column($noUnit, 'product_id') === [8], $noUnit);

echo "[보도블록 — 두께가 얇은 상품(12-10 결정)]\n";
$bk = static fn(int $id, string $name, string $spec, int $price, string $opt = '', string $unit = 'm2', string $vendor = '케이토목', ?string $cat = '인터로킹U형블럭')
    => ['id' => $id, 'name' => $name, 'spec' => "규격: {$spec} | 단위: {$unit}", 'spec_option' => $opt, 'price' => $price, 'vendor_names' => $vendor, 'unit' => $unit, 'category_name' => $cat, 'category_id' => 7];
ok('포장 블록만: 인터로킹·인조화강·점토·잔디·보도블록(분류 이름으로도), 점자·경계·보강토·그레이팅은 아님',
    cmp_is_paving(['name' => '인터로킹U형블럭']) && cmp_is_paving(['name' => 'U-블록', 'category_name' => '인터로킹U형블럭']) && cmp_is_paving(['name' => '점토블록 유니핑크'])
    && !cmp_is_paving(['name' => '장애인사각블럭(점자블럭)']) && !cmp_is_paving(['name' => '녹지경계블록']) && !cmp_is_paving(['name' => '보강토블록(민무늬)']) && !cmp_is_paving(['name' => '그레이팅 수로용']));
ok('두께: 두께 칸 → 60T 표기 → 숫자 3개의 세 번째, 모르면 null',
    cmp_block_thickness(['dim_t' => '76.0', 'spec' => '230*114*60T']) === 76.0 && cmp_block_thickness(['spec' => '규격: 멀티*150*80T | 단위: m²']) === 80.0
    && cmp_block_thickness(['spec' => '248*248*80']) === 80.0 && cmp_block_thickness(['spec' => '1200*900']) === null);
ok('가로세로: 두께를 뺀 숫자', cmp_block_plan(['spec' => '200*200*80T'], 80.0) === [200.0, 200.0] && cmp_block_plan(['spec' => '멀티*150*80T'], 80.0) === [150.0] && cmp_block_plan(['spec' => '80*80*80T'], 80.0) === [80.0, 80.0]);
ok('용도 표기: 규격·옵션의 보도용·차도용·(보도)·(차도)·보행로용·소형차로용·중형차로용만(품목 이름의 보도는 아님)',
    cmp_block_use(['spec' => '1200*900*80_컬러(차도)']) === ['use' => 'car', 'label' => '차도용']
    && cmp_block_use(['spec' => '1200*900*60_컬러(보도)']) === ['use' => 'pedestrian', 'label' => '보도용']
    && cmp_block_use(['spec' => '200*200*80T', 'spec_option' => '투수, 차도용']) === ['use' => 'car', 'label' => '차도용']
    && cmp_block_use(['spec' => '230*114*60T', 'spec_option' => '보행로용·소형차로용']) === ['use' => 'car', 'label' => '보행로용, 소형차로용']
    && cmp_block_use(['spec' => '230*114*75T', 'spec_option' => '중형차로용'])['use'] === 'car'
    && cmp_block_use(['spec' => '230*114*50T', 'spec_option' => '보행로용'])['use'] === 'pedestrian'
    && cmp_block_use(['spec' => '300*300*60', 'spec_option' => '컬러_보도'])['use'] === 'pedestrian'
    && cmp_block_use(['name' => '사각보도블록', 'spec' => '보도블록 300*300*60T']) === ['use' => '', 'label' => '']
    && cmp_block_use(['spec' => '200*200*60T', 'description' => '보도·차도·광장·주차장 포장']) === ['use' => '', 'label' => '']);
ok('사용 장소 판정: 보행자 = 표기 있거나 60mm 이상, 승용차 = 차량 표기만(두께로 정하지 않음), 화물차·중장비 = 확인 안 됨',
    cmp_block_place('', 80.0) === ['pedestrian' => 'ok', 'car' => 'unknown', 'truck' => 'unknown']
    && cmp_block_place('car', 60.0) === ['pedestrian' => 'ok', 'car' => 'ok', 'truck' => 'unknown']
    && cmp_block_place('pedestrian', 50.0) === ['pedestrian' => 'ok', 'car' => 'no', 'truck' => 'no']
    && cmp_block_place('', 50.0)['pedestrian'] === 'unknown');
$b80 = $bk(60, '인터로킹U형블럭', '220*110*80T_회색', 9600);
$bc = [
    $b80,
    $bk(61, '인터로킹U형블럭', '220*110*60T_회색', 8500),
    $bk(62, '인터로킹U형블럭', '220*110*60T_적색', 9100),
    $bk(63, '인터로킹U형블럭', '220*110*60T_칼라', 9800),                      // 견적서 단가보다 비쌈
    $bk(64, '인터로킹U형블럭', '199*99*60T_회색', 8000),                        // 가로세로 다름
    $bk(65, '소형고압블록 U형(인터로킹)', '220*110*60T', 7000, '불투수, 보도용', '개', '상용콘크리트'),   // 단위 다름
    $bk(66, '소형고압블록 U형(인터로킹)', '220*110*60T', 8900, '불투수, 보도용', 'm²', '상용콘크리트'),
    $bk(67, '장애인사각블럭(점자블럭)', '220*110*60T', 2000, '', 'm2', '케이토목', '장애인사각블럭(점자블럭)'),
    $bk(68, '인터로킹U형블럭', '220*110*100T_회색', 9000),                      // 더 두꺼움
];
$bItem = ['name' => '인터로킹U형블럭', 'spec' => '220×110×80T', 'qty' => 120.0, 'unit' => 'm2', 'price' => 9700, 'unclear' => false];
$thin = array_values(array_filter(cmp_alts_matched($bItem, $b80, $bc, 9700, $priceOf), static fn($a) => $a['kind'] === 'thin'));
ok('같은 가로세로·같은 단위·견적서 단가보다 싼 얇은 블록만(색이 같은 것 먼저, 업체명 붙임)', array_column($thin, 'product_id') === [61, 66, 62] && str_contains($thin[1]['spec'], '상용콘크리트'), $thin);
ok('안내: 두께 차이 줄 + 용도 표기 줄(없으면 별도 확인 필요)', ($thin[0]['thin']['notes'] ?? []) === ['견적서 상품보다 두께가 20mm 얇습니다.', '사용 장소에 적합한지 별도 확인이 필요합니다.']
    && ($thin[1]['thin']['notes'][1] ?? '') === '보도용 상품입니다.' && $thin[0]['tip'] === CMP_TIP_THIN && $thin[0]['thin']['mm'] === 20.0, $thin[0] ?? null);
ok('사용 장소 판정을 함께 보냄(표기 없음 = 승용차 확인 안 됨, 보도용 = 승용차 불가)', $thin[0]['thin']['place']['car'] === 'unknown' && $thin[1]['thin']['place']['car'] === 'no' && $thin[1]['thin']['place']['pedestrian'] === 'ok');
$r80 = $bk(73, '다칼라블랜딩블록(불투수)', '1200*900*80_컬러(차도)', 13800, '', 'm2', '케이토목', '다칼라블랜딩블록(불투수)');
$sameTag = cmp_alts_matched(['name' => '다칼라블랜딩블록(불투수)', 'spec' => '1200*900*80 차도'] + $bItem, $r80, [$r80,
    $bk(74, '다칼라블랜딩블록(불투수)', '1200*900*80_컬러(보도)', 13000, '', 'm2', '업체A', '다칼라블랜딩블록(불투수)'),
    $bk(75, '다칼라블랜딩블록(불투수)', '1200*900*80_컬러(차도)', 13500, '', 'm2', '업체B', '다칼라블랜딩블록(불투수)')], 14000, $priceOf);
ok("용도 표기가 다른 상품(차도 ↔ 보도)은 '동일 규격' 대안이 아님", array_column($sameTag, 'product_id') === [75], $sameTag);
ok('견적서 단가가 없으면 얇은 대안 없음', cmp_alts_thin($b80, $bc, null, 'm2', $priceOf) === []);
ok('견적서 단위를 모르면(같은 상품도 없으면) 얇은 대안 없음', cmp_alts_thin(['name' => '인터로킹U형블럭', 'spec' => '220*110*80T'], $bc, 9700, '', $priceOf) === []);
ok('투수 ↔ 불투수는 서로 대안이 아님', cmp_alts_thin($bk(70, '인조화강블록(투수)', '200*200*80T(투수)', 11000), [$bk(71, '인조화강블록(불투수)', '200*200*60T(불투수)', 9900), $bk(72, '인조화강블록(투수)', '200*200*60T(투수)', 9900)], 12000, 'm2', $priceOf)[0]['product_id'] === 72);
ok('분류가 다른 블록은 대안이 아님', cmp_alts_thin(['category_id' => 9] + $b80, $bc, 9700, 'm2', $priceOf) === []);
ok('60T 줄에는 더 얇은 블록(50T)이 있을 때만', array_column(cmp_alts_thin($bk(80, '점토블록 유니핑크', '230*114*60T', 31400, '보행로용·소형차로용', 'm²', '상용콘크리트', '점토블럭'),
    [$bk(81, '점토블록 유니핑크', '230*114*50T', 25700, '보행로용', 'm²', '상용콘크리트', '점토블럭'), $bk(82, '점토블럭', '230*114*60T_레드', 720, '', '개', '케이토목', '점토블럭')], 32000, 'm2', $priceOf), 'product_id') === [81]);
// 일치 상품이 없는 줄(100T — 우리 상품에 없음): 얇은 블록은 '가장 가까운 규격'이 아니라 '두께가 얇은 상품'으로만
$m100 = ['name' => '인터로킹U형블럭', 'spec' => '220×110×100T', 'qty' => 50.0, 'unit' => 'm2', 'price' => 12000, 'unclear' => false];
$ma100 = cmp_alts_missing($m100, array_slice($bc, 0, 7), $priceOf, 12000);
ok("일치 없는 100T 줄: 얇은 블록이 '가장 가까운 규격'으로 나오지 않음", !array_filter($ma100, static fn($a) => $a['kind'] === 'near' && in_array($a['product_id'], [60, 61, 62, 63, 66], true)), $ma100);
ok('일치 없는 100T 줄: 두꺼운 것부터 2개(80T → 60T), 안내 줄 포함', array_column(array_values(array_filter($ma100, static fn($a) => $a['kind'] === 'thin')), 'product_id') === [60, 61]
    && array_values(array_filter($ma100, static fn($a) => $a['kind'] === 'thin'))[1]['thin']['notes'][0] === '견적서 상품보다 두께가 40mm 얇습니다.', $ma100);
ok('일치 없는 줄: 견적서 단가를 모르면 얇은 대안 없음', !array_filter(cmp_alts_missing($m100, $bc, $priceOf), static fn($a) => $a['kind'] === 'thin'));
ok('일치 없는 줄: 더 두꺼운 블록은 지금처럼 가장 가까운 규격', in_array(68, array_column(array_filter(cmp_alts_missing(['spec' => '220×110×90T'] + $m100, $bc, $priceOf, 12000), static fn($a) => $a['kind'] === 'near'), 'product_id'), true));
ok("일치 없는 줄: 단위가 다른 상품(개)은 견적서 단가를 그 단위로 맞춰 비교 — 맞춘 단가(290원)보다 비싸면 얇은 대안 아님", !in_array(65, array_column($ma100, 'product_id'), true));
$bcEa = [$bk(69, '인터로킹U형블럭', '220*110*60T', 200, '불투수, 보도용', '개', '상용콘크리트')];
$thinEa = cmp_alts_missing($m100, $bcEa, $priceOf, 12000);
ok('일치 없는 줄: 낱개로 파는 얇은 블록 — 견적서 m² 단가 12,000원 → 개당 290원, 수량 50m² → 2,067개(올림)로 맞춤(conv)',
    array_column($thinEa, 'product_id') === [69] && ($thinEa[0]['conv'] ?? null) === ['unit' => '개', 'theirs' => 290, 'qty' => 2067.0], $thinEa);

// 두께 1mm 차이(75T·76T)는 같은 두께(12-11 마스터님): 얇은 대안이 아니라 같은 분류면 이름이 달라도 '동일 규격의 타사 상품'
$c76 = $bk(84, '점토블럭', '230*114*76T_아이보리', 52000, '', 'm2', '케이토목', '점토블럭');
$c75 = $bk(85, '점토블록 유니그레이(UNI-GRAY)', '230*114*75T', 42100, '중형차로용', 'm2', '상용콘크리트', '점토블럭');
$c60 = $bk(86, '점토블럭', '230*114*60T_레드', 30000, '', 'm2', '케이토목', '점토블럭');
$a76 = cmp_alts_matched(['name' => '점토블럭', 'spec' => '230×114×76T', 'qty' => 10.0, 'unit' => 'm2'], $c76, [$c76, $c75, $c60], 53000, $priceOf);
ok('75T·76T 는 같은 두께: 75T 는 동일 규격(타사), 60T 만 두께가 얇은 상품', array_map(static fn($a) => [$a['product_id'], $a['kind']], $a76) === [[85, 'same'], [86, 'thin']], $a76);
ok('같은 크기 판정: 가로세로 같고 두께 1mm 이하 차이만', cmp_same_block_size($c76, $c75) && !cmp_same_block_size($c76, $c60) && !cmp_same_block_size($c76, $bk(87, '점토블럭', '200*100*76T', 1)));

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
$noU = cmp_alts_missing(['unit' => ''] + $missItem, $mc, $priceOf, 45000);
ok('일치 없는 줄: 견적서 단위를 못 읽었으면 대안은 보여 주되 가격 차이는 비교하지 않음(cmp=false)', $noU && !array_filter($noU, static fn($a) => ($a['cmp'] ?? true) !== false), $noU);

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
ok('안내 글(톤 가이드 5-2, 12-17): 일부 일치·제외·단가 없음·부가세·10개 넘음(회원 등급 이름 없음 — 12-10)', str_starts_with($sum, '견적서에서 확인한 4개 품목 중 2개 품목과 일치하는 상품을 찾아 금액을 비교했습니다.')
    && !str_contains($sum, '회원가')
    && str_contains($sum, '일치하는 상품이 없는 2개 품목은 금액 비교에서 제외했습니다.') && str_contains($sum, '견적서에 단가가 기재되지 않은 1개 품목은 구매 단가만 표시하고 금액 비교에서 제외했습니다.')
    && str_contains($sum, '견적서에 부가세 포함 금액으로 표기되어 있어 부가세를 제외한 금액으로 비교했습니다.') && str_contains($sum, '사진 한 장당 최대 10개 품목까지 확인할 수 있습니다. 나머지 품목은 나누어 촬영한 후 다시 첨부해 주세요.'), $sum);
ok('안내 글: 전체 일치·일치 없음·가격 비교 불가(톤 가이드 5-2)',
    str_starts_with(cmp_summary(['miss' => [], 'no_price' => 0] + $b, ''), '견적서의 ' . count($b['rows']) . '개 품목과 일치하는 상품을 모두 찾아 금액을 비교했습니다.')
    && cmp_summary(['rows' => [], 'no_price' => 0, 'unit_diff' => 0, 'more' => false] + $b, '') === '견적서에서 확인한 ' . count($b['miss']) . '개 품목과 일치하는 상품이 없습니다.'
    && str_starts_with(cmp_summary(['miss' => [], 'no_price' => count($b['rows']), 'more' => false] + $b, ''), '일치하는 상품은 있으나 가격 정보가 없어 금액 비교가 어렵습니다. 견적서에 상품별 단가를 기재한 후 다시 첨부해 주세요.'));
ok('안내 글: 고객이 답한 부가세', str_contains(cmp_summary($b, 'answer'), '말씀하신 대로 부가세를 제외한 금액으로 비교했습니다.')
    && str_contains(cmp_summary(['vat' => 'ex'] + $b, 'answer'), '부가세를 제외한 금액을 기준으로 비교했습니다.') && !str_contains(cmp_summary(['tier' => 'corporate'] + $b, ''), '회원가'));
ok('단위 표기: m2·M2·㎡ → m², m3·㎥ → m³, 그 밖은 그대로', cmp_unit_text('m2') === 'm²' && cmp_unit_text(' M2 ') === 'm²' && cmp_unit_text('㎡') === 'm²'
    && cmp_unit_text('m^2') === 'm²' && cmp_unit_text('m3') === 'm³' && cmp_unit_text('㎥') === 'm³' && cmp_unit_text('m') === 'm' && cmp_unit_text('개') === '개' && cmp_unit_text('m²') === 'm²');
ok("안내 글에 ' · ' 묶음 없음", !str_contains($sum, ' · '));
// 판매 단위: 견적서 m² ↔ 우리 상품 '개' → 같은 규격의 m² 상품으로 바꿈, 없으면 견적서 단가·수량을 우리 단위로 맞춤, 맞출 수 없으면 금액 비교에서 뺌
$clayEa = $row(90, '점토블럭', '230*114*60T_레드', 720, '케이토목', '개');
$clayM2 = $row(91, '점토블럭', '230*114*60T', 31400, '상용콘크리트', 'm²');
$pu = ['items' => [['name' => '점토블럭', 'spec' => '230×114×60T', 'qty' => 100.0, 'unit' => 'M2', 'price' => 33000, 'unclear' => false]], 'vat' => '', 'supply' => null, 'tax' => null, 'grand' => null, 'more' => false];
$bu = cmp_build($pu, 'ex', 'customer', static fn() => $clayEa, static fn() => [$clayEa, $clayM2], $priceOf);
ok('단위가 다른 상품이 잡히면 같은 규격의 단위가 같은 상품으로', ($bu['rows'][0]['product_id'] ?? 0) === 91 && empty($bu['rows'][0]['unit_diff']) && empty($bu['rows'][0]['quote_orig']) && $bu['totals']['our'] === 3140000 && $bu['unit_diff'] === 0 && $bu['unit_conv'] === 0, $bu['rows'][0] ?? null);
ok('같은 단위 상품 줄의 대안: 낱개로 파는 같은 규격 상품은 개당 단가로 맞춰 비교(865원보다 싼 720원)', array_column($bu['rows'][0]['alts'], 'product_id') === [90]
    && $bu['rows'][0]['alts'][0]['conv'] === ['unit' => '개', 'theirs' => 865, 'qty' => 3814.0], $bu['rows'][0]['alts'] ?? null);
$bu2 = cmp_build($pu, 'ex', 'customer', static fn() => $clayEa, static fn() => [$clayEa], $priceOf);
$r2 = $bu2['rows'][0] ?? [];
ok('단위가 같은 상품이 없으면 견적서 쪽을 우리 판매 단위로 맞춤: 100m² × 33,000원 → 3,814개(올림) × 865원',
    empty($r2['unit_diff']) && $r2['unit'] === '개' && $r2['qty'] === 3814.0 && $r2['theirs'] === 865 && $r2['quote_orig'] === ['unit' => '㎡', 'qty' => 100.0, 'theirs' => 33000] && $bu2['unit_conv'] === 1 && $bu2['unit_diff'] === 0, $r2);
ok('맞춘 줄의 합계: 견적서 금액은 적힌 그대로(3,300,000), 우리 금액은 우리 단가 × 맞춘 수량(720 × 3,814)', $bu2['totals']['their'] === 3300000 && $bu2['totals']['our'] === (int) round(720 * 3814), $bu2['totals']);
ok('안내 글: 판매 단위를 바꿔 비교한 품목은 쓰지 않음(12-11)', !str_contains(cmp_summary($bu2, ''), '판매 단위') && !str_contains(cmp_summary($bu, ''), '판매 단위'));
$puRoll = ['items' => [['unit' => '롤'] + $pu['items'][0]]] + $pu;
$bu3 = cmp_build($puRoll, 'ex', 'customer', static fn() => $clayEa, static fn() => [$clayEa], $priceOf);
ok('맞출 수 없는 단위(롤 ↔ 개)는 그 줄만 금액 비교에서 뺌(합계 0, 우리 단위 표시)', !empty($bu3['rows'][0]['unit_diff']) && $bu3['rows'][0]['our_unit'] === '개' && $bu3['totals']['their'] === 0 && $bu3['unit_diff'] === 1 && $bu3['unit_conv'] === 0
    && str_contains(cmp_summary($bu3, ''), '판매 단위가 달라 직접 비교할 수 없는 1개 품목은 금액 비교에서 제외했습니다.'), $bu3['rows'][0] ?? null);
// 배수: 낱개 ↔ m²(블록 한 장 넓이), 낱개 ↔ m(한 개 길이)만
$clayItem = ['name' => '점토블럭', 'spec' => '230×114×60T'];
ok('배수 낱개 → m²: 한 장 넓이(230×114 = 0.02622m²), m² → 낱개는 그 역수', abs(cmp_unit_factor('ea', 'm2', $clayM2, $clayItem) - 0.02622) < 1e-9 && abs(cmp_unit_factor('m2', 'ea', $clayEa, $clayItem) - 1 / 0.02622) < 1e-6);
ok('넓이를 짐작하지 않는 것: 깔기 무늬 치수(1200*900)·블록류가 아닌 품목·옹벽 블록·두께를 모르는 규격',
    cmp_piece_area(['name' => '다칼라블랜딩블록(투수)', 'spec' => '규격: 1200*900*80_컬러(차도)']) === null && cmp_piece_area(['name' => '그레이팅 수로용', 'spec' => '300*1000*32']) === null
    && cmp_piece_area(['name' => '중력식옹벽블록', 'spec' => '400*200*300']) === null && cmp_piece_area(['name' => '점토블럭', 'spec' => '230*114']) === null
    && cmp_piece_area(['name' => '장애인사각블럭(점자블럭)', 'spec' => '300*300*60T']) === 0.09);
$pipeEa = ['id' => 95, 'name' => '파형강관', 'spec' => '규격: D200*6000*1.6T | 단위: 본', 'unit' => '본', 'dim_l' => '6000.0', 'price' => 60000];
$pipeM  = ['id' => 96, 'name' => '파형강관', 'spec' => '규격: D200*1.6T | 단위: m', 'unit' => 'm', 'price' => 11000];
ok('배수 m → 낱개: 우리 상품 길이 칸(6000mm = 6m)의 역수, 길이 칸이 없으면 못 바꿈', abs(cmp_unit_factor('m', 'ea', $pipeEa, ['name' => '파형강관', 'spec' => 'D200']) - 1 / 6) < 1e-9
    && cmp_unit_factor('m', 'ea', ['dim_l' => null] + $pipeEa, ['name' => '파형강관', 'spec' => 'D200']) === null);
ok("배수 낱개 → m: 견적서 규격의 '6M' 또는 우리 규격에 없는 긴 숫자 하나(6000), 정해지지 않으면 못 바꿈",
    cmp_unit_factor('ea', 'm', $pipeM, ['name' => '파형강관', 'spec' => 'D200×6M']) === 6.0 && cmp_unit_factor('ea', 'm', $pipeM, ['name' => '파형강관', 'spec' => 'D200*6000*1.6T']) === 6.0
    && cmp_unit_factor('ea', 'm', $pipeM, ['name' => '파형강관', 'spec' => 'D200']) === null && cmp_unit_factor('ea', 'm', $pipeM, ['name' => '파형강관', 'spec' => 'D1200*6000*2500']) === null);
ok('배수 m → 낱개: 길이 995mm 상품은 1m 로(마스터님 12-24)', cmp_unit_factor('m', 'ea', ['name' => '중하중 그레이팅', 'category_name' => '중하중 그레이팅', 'spec' => '규격: 295*995*50H | 단위: 개', 'dim_l' => 995.0], ['name' => '그레이팅', 'spec' => '300']) === 1.0);
ok('배수 m → 낱개: NS-03 0.5M(등록 498mm)는 0.5m 로(마스터님 12-24)', cmp_unit_factor('m', 'ea', ['name' => '원형수로관', 'category_name' => '돌무늬원형사각수로관NS-03', 'spec' => '규격: D150*0.5M (260*290*498) (NS-03) | 단위: 본', 'dim_l' => 498.0], ['name' => '원형수로관', 'spec' => 'D150']) === 2.0);
ok('바꿀 수 없는 짝·모르는 단위는 null, 같은 단위는 1', cmp_unit_factor('roll', 'ea', $clayEa, $clayItem) === null && cmp_unit_factor('', 'ea', $clayEa, $clayItem) === null && cmp_unit_factor('m2', 'm', $pipeM, $clayItem) === null && cmp_unit_factor('ea', 'ea', $clayEa, $clayItem) === 1.0);
$quPipe = cmp_quote_in_unit(['name' => '파형강관', 'spec' => 'D200', 'qty' => 30.0], 11500, 'm', $pipeEa);
ok('견적서 m 단가 11,500원 × 30m → 본(6m) 단가 69,000원 × 5본', $quPipe !== null && $quPipe['quote'] === 69000 && $quPipe['conv'] === ['unit' => '본', 'theirs' => 69000, 'qty' => 5.0], $quPipe);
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
    ok('안내 글: 시안 문장', str_contains((string) ($d['text'] ?? ''), '견적서에서 확인한 2개 품목 중 1개 품목과 일치하는 상품을 찾아 금액을 비교했습니다.'), $d['text'] ?? '');
    $r1 = json_decode((string) @file_get_contents("{$tmp}/req-1.json"), true);
    $h1 = json_decode((string) @file_get_contents("{$tmp}/hdr-1.json"), true);
    ok('CLOVA 요청: V2·표 추출·사진 base64·비밀키 머리글', ($r1['version'] ?? '') === 'V2' && ($r1['enableTableDetection'] ?? false) === true
        && ($r1['images'][0]['format'] ?? '') === 'png' && ($r1['images'][0]['data'] ?? '') !== '' && ($h1['X-OCR-SECRET'] ?? $h1['X-Ocr-Secret'] ?? '') === 'test-not-a-secret');
    $r2 = json_decode((string) @file_get_contents("{$tmp}/req-2.json"), true);
    ok('AI 요청: gpt-6-luna(추론 none) 1회·글만(사진 없음)·전화번호 지움', ($r2['model'] ?? '') === 'gpt-6-luna' && ($r2['reasoning_effort'] ?? '') === 'none' && isset($r2['max_completion_tokens']) && !isset($r2['max_tokens']) && !is_file("{$tmp}/req-3.json")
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
        && ($ev['rows'][0]['theirs'] ?? 0) === 909090 && str_contains((string) $d['text'], '말씀하신 대로 부가세를 제외한 금액으로 비교했습니다.') && !is_file("{$tmp}/n"), $d);
    ok('세션의 읽은 품목은 지움', !isset($sess()['qc_cmp_' . $vsid]));
    $d = $post(['action' => 'compare_vat', 'sid' => $vsid, 'answer' => 'ex'], $cookie);
    ok('두 번 답하면 안내(다시 올려 주세요)', ($d['ok'] ?? null) === false && str_contains((string) ($d['error'] ?? ''), '다시 올려'), $d);

    echo "[API — 읽기 실패]\n";
    $mockSeq([json_encode(['images' => [['inferResult' => 'FAILURE']]])]);
    $d = $post(['action' => 'photo', 'sid' => $sid, 'image' => $png, 'consent' => true], $cookie);
    ok('글을 못 읽은 사진 → 인식 실패 고정 문장(톤 가이드 5-2)', ($d['ok'] ?? null) === false && ($d['error'] ?? '') === QUICK_PHOTO_UNREADABLE, $d);

    $del = $pdo->prepare("DELETE FROM chat_logs WHERE session_key IN (?, ?, ?)");
    $del->execute([$sid, $vsid, $gsid]);
    $del = $pdo->prepare("DELETE FROM ai_sessions WHERE session_key IN (?, ?, ?)");
    $del->execute([$sid, $vsid, $gsid]);
    array_map('unlink', glob("{$tmp}/*") ?: []);
    @rmdir($tmp);
}


echo "\n결과: {$pass} 통과 / {$fail} 실패\n";
ob_end_flush();
exit($fail ? 1 : 0);
