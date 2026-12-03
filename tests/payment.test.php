<?php
declare(strict_types=1);
/**
 * 결제(app/payment.php) 순수 함수 테스트 — DB·포트원 불필요.
 * 실행: php tests/payment.test.php
 * 금액(회원 등급 단가·조정 단가 + 운임 − 할인 + 부가세), 상태 대응, 웹훅 서명, 불일치 판정, 저장 값(개인정보 없음).
 */
error_reporting(E_ALL);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/payment.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; } else { $fail++; echo "  ✗ {$name}\n"; }
}
function eq(string $name, $a, $b): void { ok($name . '  =>  ' . json_encode($a, JSON_UNESCAPED_UNICODE), $a === $b); }

echo "■ 회원 등급 단가 (price_bundle 그대로, 마진율 직접 지정)\n";
$p = ['price_b2c' => 13000, 'price_b2b' => 0, 'cost_price' => 10000, 'category_id' => 0, '_margin_customer' => 20, '_margin_corporate' => 10];
eq('개인회원 = 매입가×1.2', payment_member_unit_price($p, 'customer'), 12000);
eq('기업회원 = 매입가×1.1', payment_member_unit_price($p, 'corporate'), 11000);
eq('직원·관리자 = 기업회원가', payment_member_unit_price($p, 'admin'), 11000);
$p2 = $p; $p2['_margin_customer'] = 50;
eq('회원가가 판매가보다 비싸면 판매가', payment_member_unit_price($p2, 'customer'), 13000);
$p3 = $p; $p3['cost_price'] = 0;
eq('매입가 0 → 판매가', payment_member_unit_price($p3, 'corporate'), 13000);
$p4 = $p; $p4['price_b2c'] = 0;
eq('판매가 0 → 0(가격 문의)', payment_member_unit_price($p4, 'customer'), 0);

echo "■ 결제 금액\n";
$a = payment_calc_amount([
    ['quantity' => 3, 'adjusted_price' => null, 'member_price' => 12000],
    ['quantity' => 2, 'adjusted_price' => 9000, 'member_price' => 11000],   // 직원 조정 단가 우선
], 50000, 4000);
eq('상품 금액', $a['goods'], 36000 + 18000);
eq('공급가액 = 상품 + 운임 − 할인', $a['taxable'], 54000 + 50000 - 4000);
eq('부가세 10%', $a['vat'], 10000);
eq('최종', $a['final'], 110000);
eq('줄 단가(조정)', $a['lines'][1]['unit'], 9000);
ok('정상', $a['ok']);
$r = payment_calc_amount([['quantity' => 1, 'adjusted_price' => null, 'member_price' => 1234]], 0, 0);
eq('부가세 반올림(123.4 → 123)', $r['vat'], 123);
$r = payment_calc_amount([['quantity' => 1, 'adjusted_price' => null, 'member_price' => 1235]], 0, 0);
eq('부가세 반올림(123.5 → 124)', $r['vat'], 124);
$r = payment_calc_amount([['quantity' => 1, 'adjusted_price' => null, 'member_price' => 0]], 1000, 0);
ok('가격 문의 품목 → 결제 불가', !$r['ok'] && $r['error'] === 'price_missing');
$r = payment_calc_amount([['quantity' => 1, 'adjusted_price' => 0, 'member_price' => 5000]], 0, 0);
ok('조정 단가 0 → 결제 불가(가격 문의)', !$r['ok']);
$r = payment_calc_amount([['quantity' => 1, 'adjusted_price' => null, 'member_price' => 5000]], 0, 9000);
ok('할인이 더 크면 0원 → 결제 불가', !$r['ok'] && $r['taxable'] === 0);
ok('품목 없음 → 결제 불가', !payment_calc_amount([], 0, 0)['ok']);
$r = payment_calc_amount([['quantity' => 2, 'adjusted_price' => null, 'member_price' => 5000]], -300, -100);
eq('음수 운임·할인은 0', $r['taxable'], 10000);

echo "■ 상태 대응 (기존 ENUM 안)\n";
eq('PAID', payment_status_map('PAID'), ['payment' => 'DONE', 'order' => 'PAID']);
eq('가상계좌 발급 = 입금 대기', payment_status_map('VIRTUAL_ACCOUNT_ISSUED'), ['payment' => 'READY', 'order' => 'PENDING']);
eq('취소', payment_status_map('CANCELLED'), ['payment' => 'CANCELED', 'order' => 'CANCELED']);
eq('실패 — 주문 그대로(다시 시도)', payment_status_map('FAILED'), ['payment' => 'ABORTED', 'order' => null]);
eq('모르는 상태', payment_status_map('PAY_PENDING')['payment'], 'READY');

echo "■ 웹훅 서명 (Standard Webhooks)\n";
$key = random_bytes(24);
$secret = 'whsec_' . base64_encode($key);
$body = '{"type":"Transaction.Paid","data":{"paymentId":"tm261202-1-abcdef01"}}';
$ts = (string) time();
$sig = base64_encode(hash_hmac('sha256', "msg_1.{$ts}.{$body}", $key, true));
ok('맞는 서명', payment_webhook_verify($secret, 'msg_1', $ts, "v1,{$sig}", $body));
ok('여러 서명 중 하나', payment_webhook_verify($secret, 'msg_1', $ts, "v1,AAAA v1,{$sig}", $body));
ok('본문 바뀜 → 거절', !payment_webhook_verify($secret, 'msg_1', $ts, "v1,{$sig}", $body . ' '));
ok('id 바뀜 → 거절', !payment_webhook_verify($secret, 'msg_2', $ts, "v1,{$sig}", $body));
ok('다른 시크릿 → 거절', !payment_webhook_verify('whsec_' . base64_encode(random_bytes(24)), 'msg_1', $ts, "v1,{$sig}", $body));
$old = (string) (time() - 600);
$sigOld = base64_encode(hash_hmac('sha256', "msg_1.{$old}.{$body}", $key, true));
ok('10분 지난 요청 → 거절', !payment_webhook_verify($secret, 'msg_1', $old, "v1,{$sigOld}", $body));
ok('시크릿 없음 → 거절', !payment_webhook_verify('', 'msg_1', $ts, "v1,{$sig}", $body));
ok('서명 헤더 없음 → 거절', !payment_webhook_verify($secret, 'msg_1', $ts, '', $body));
$plain = 'plain-secret';
$sigP = base64_encode(hash_hmac('sha256', "msg_1.{$ts}.{$body}", $plain, true));
ok('whsec_ 없는 시크릿도', payment_webhook_verify($plain, 'msg_1', $ts, "v1,{$sigP}", $body));

echo "■ 불일치 판정\n";
$cfg = ['store_id' => 'store-1', 'mode' => 'test'];
$remote = ['amount' => ['total' => 110000], 'currency' => 'KRW', 'storeId' => 'store-1', 'channel' => ['type' => 'TEST']];
eq('맞음', payment_mismatch($remote, 110000, $cfg), null);
eq('금액 다름', payment_mismatch($remote, 109999, $cfg), 'amount');
eq('상점 다름', payment_mismatch(['storeId' => 'store-2'] + $remote, 110000, $cfg), 'store');
eq('실연동 채널인데 테스트 설정', payment_mismatch(['channel' => ['type' => 'LIVE']] + $remote, 110000, $cfg), 'channel');
eq('통화 다름', payment_mismatch(['currency' => 'USD'] + $remote, 110000, $cfg), 'currency');

echo "■ 저장 값(개인정보·카드번호 없음)\n";
$sub = payment_raw_subset([
    'status' => 'VIRTUAL_ACCOUNT_ISSUED', 'transactionId' => 'tx1', 'channel' => ['type' => 'TEST'],
    'amount' => ['total' => 110000, 'cancelled' => 0],
    'method' => ['type' => 'PaymentMethodVirtualAccount', 'bank' => 'HANA', 'accountNumber' => '12345678901234', 'remitteeName' => '토목몰', 'expiredAt' => '2026-12-05T09:00:00Z'],
    'customer' => ['name' => '홍길동', 'phoneNumber' => '01012345678', 'email' => 'a@b.c'],
]);
eq('가상계좌 안내 값', $sub['virtualAccount']['accountNumber'] ?? null, '12345678901234');
ok('고객 정보는 저장 안 함', !str_contains(json_encode($sub, JSON_UNESCAPED_UNICODE), '홍길동') && !isset($sub['customer']));
$card = payment_raw_subset(['status' => 'PAID', 'method' => ['type' => 'PaymentMethodCard', 'card' => ['issuer' => 'SHINHAN', 'number' => '1234-****-****-5678'], 'approvalNumber' => '0001']]);
ok('카드번호 저장 안 함', !str_contains(json_encode($card), '5678'));
eq('결제 수단 이름', payment_method_label($card), '신용카드');

echo "■ 설정 · 스위치\n";
putenv('PAYMENT_MODE=LIVE'); eq('LIVE 대소문자', payment_config()['mode'], 'live');
putenv('PAYMENT_MODE=prod'); eq('잘못된 값 → test', payment_config()['mode'], 'test');
putenv('PAYMENT_MODE');
ok('스위치 staff: 고객 안 보임', !payment_feature_allows(['role' => 'customer'], 'staff'));
ok('스위치 staff: 관리자 보임', payment_feature_allows(['role' => 'admin']));
ok('스위치 all: 기업회원 보임', payment_feature_allows(['role' => 'corporate'], 'all'));
ok('비로그인 안 보임', !payment_feature_allows(null, 'all'));
ok('스위치 off', !payment_feature_allows(['role' => 'admin'], 'off'));
payment_feature_allows(null, 'staff');
putenv('PAYMENT_EXTRA_USER_IDS=77, 88');
ok('심사용 계정(staff 단계) 보임', payment_feature_allows(['id' => 77, 'role' => 'customer']));
ok('심사용 아닌 고객 안 보임', !payment_feature_allows(['id' => 78, 'role' => 'customer']));
ok('심사용 계정도 off 면 안 보임', !payment_feature_allows(['id' => 88, 'role' => 'corporate'], 'off'));
ok('심사용 계정 판정', payment_review_user(['id' => 88]) && !payment_review_user(['id' => 8]) && !payment_review_user(null));
payment_feature_allows(null, 'staff');
putenv('PAYMENT_EXTRA_USER_IDS');
ok('목록 비면 심사용 아님', !payment_review_user(['id' => 0]));
ok('목록 비면 고객 안 보임', !payment_feature_allows(['id' => 77, 'role' => 'customer']));
ok('결제 번호 64자 이내·형식', (bool) preg_match('/^tm\d{6}-123-[0-9a-f]{8}$/', payment_new_id(123)));
eq('주문 이름', payment_order_name([['name' => 'U형측구 300'], ['name' => 'x'], ['name' => 'y']], 1), 'U형측구 300 외 2건');

echo "\n결과: {$pass} 통과, {$fail} 실패\n";
exit($fail > 0 ? 1 : 0);
