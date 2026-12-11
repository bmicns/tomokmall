<?php
declare(strict_types=1);
/**
 * 비교견적 오류 신고(12-10) 순수 함수 테스트 — DB 불필요.  php tests/compare_report.test.php
 */
require __DIR__ . '/../app/compare_report.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond, $detail = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; }
    else       { $fail++; echo "  ✗ {$name}" . ($detail !== null ? '  — ' . mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 300) : '') . "\n"; }
}

$ev = ['type' => 'compare_quote',
    'rows' => [
        ['name' => '인조화강블록', 'spec' => '200*200*60T', 'qty' => 350.0, 'unit' => 'm²', 'theirs' => 25000, 'ours' => 22800, 'product_id' => 7, 'our_name' => '인조화강블록(투수)'],
        ['name' => '경계석', 'spec' => '150*150*120', 'qty' => 240.0, 'unit' => '개', 'theirs' => 8000, 'ours' => 7200, 'product_id' => 9, 'our_name' => '콘크리트경계석'],
    ],
    'miss' => [['name' => '배수매트', 'spec' => '1m*30m', 'qty' => 5.0, 'unit' => '롤', 'theirs' => 61818]]];

echo "[다른 점]\n";
ok('네 가지만', cmp_report_reason_ok('read') && cmp_report_reason_ok('etc') && !cmp_report_reason_ok('') && !cmp_report_reason_ok('other'));

echo "[기타 글]\n";
ok('기타가 아니면 글 안 남김', cmp_report_memo('read', '아무 글') === '');
ok('전화·이메일 모양 지움·공백 정리', cmp_report_memo('etc', "  수량이 달라요\n010-1234-5678  a@b.co ") === '수량이 달라요');
ok('200자까지', mb_strlen(cmp_report_memo('etc', str_repeat('가', 250))) === CMP_REPORT_MEMO_MAX);

echo "[고른 줄]\n";
$p = cmp_report_pick($ev, [['kind' => 'row', 'i' => 1, 'name' => '경계석'], ['kind' => 'miss', 'i' => 0, 'name' => '배수매트']]);
ok('같은 제품 줄·없는 상품 줄 — 상담 로그 값으로', $p === [
    ['kind' => 'row', 'name' => '경계석', 'spec' => '150*150*120', 'qty' => 240.0, 'unit' => '개', 'product_id' => 9, 'our_name' => '콘크리트경계석'],
    ['kind' => 'miss', 'name' => '배수매트', 'spec' => '1m*30m', 'qty' => 5.0, 'unit' => '롤', 'product_id' => null, 'our_name' => null],
], $p);
ok('가격은 담지 않음', !str_contains((string) json_encode($p), 'theirs') && !str_contains((string) json_encode($p), 'ours'));
ok('이름이 다르면(다른 비교 결과) 없음', cmp_report_pick($ev, [['kind' => 'row', 'i' => 0, 'name' => '다른 품목']]) === null);
ok('없는 줄·잘못된 번호는 없음', cmp_report_pick($ev, [['kind' => 'row', 'i' => 5, 'name' => '경계석']]) === null
    && cmp_report_pick($ev, [['kind' => 'row', 'i' => '0', 'name' => '인조화강블록']]) === null
    && cmp_report_pick($ev, [['kind' => 'x', 'i' => 0, 'name' => '인조화강블록']]) === null);
ok('같은 줄 두 번은 없음', cmp_report_pick($ev, [['kind' => 'row', 'i' => 0, 'name' => '인조화강블록'], ['kind' => 'row', 'i' => 0, 'name' => '인조화강블록']]) === null);
ok('고른 줄 없음·비교 결과 아님은 없음', cmp_report_pick($ev, []) === null && cmp_report_pick(['type' => 'quote_draft'] + $ev, [['kind' => 'row', 'i' => 0, 'name' => '인조화강블록']]) === null);

echo "\n결과: {$pass} 통과, {$fail} 실패\n";
exit($fail ? 1 : 0);
