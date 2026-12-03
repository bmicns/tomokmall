<?php
declare(strict_types=1);
/**
 * 결제 흐름 통합 테스트 — 로컬 테스트 DB(.env.local, 127.0.0.1 만) + 가짜 포트원 서버(tests/fixtures/fake_portone.php).
 * 실행: php tests/payment_flow.test.php   (로컬 DB 가 없거나 orders.estimate_id 칸이 없으면 건너뜀)
 * 데이터: '[TEST]' 표시 회원·분류·상품·견적을 만들고 끝나면 지운다(운영 DB 에는 절대 붙지 않음 — 호스트 확인).
 * 확인: 결제 준비(본인·SENT·금액 = 회원가 + 운임 − 할인 + 부가세), 결제 완료 반영·견적 완료, 다시 불러도 한 번, 금액 불일치 자동 취소,
 *       가상계좌 발급 → 입금 대기 → 웹훅 입금 완료(서명 확인), 다시 시도 시 이전 결제 확인, 관리자 취소.
 */
error_reporting(E_ALL);
$_SERVER['HTTP_HOST'] = 'localhost:8080';

$port   = 18091;
$webPort = 18092;
$state  = sys_get_temp_dir() . '/fakepg_' . getmypid() . '.json';
$whKey  = random_bytes(24);
putenv('PORTONE_STORE_ID=store-test');
putenv('PORTONE_CHANNEL_KEY=channel-key-test');
putenv('PORTONE_API_SECRET=test-secret');
putenv('PORTONE_WEBHOOK_SECRET=whsec_' . base64_encode($whKey));
putenv('PAYMENT_MODE=test');
putenv("PORTONE_API_BASE=http://127.0.0.1:{$port}");
putenv("FAKEPG_STATE={$state}");

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/payment.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; } else { $fail++; echo "  ✗ {$name}\n"; }
}
function eq(string $name, $a, $b): void { ok($name . '  =>  ' . json_encode($a, JSON_UNESCAPED_UNICODE), $a === $b); }

$host = (string) getenv('DB_HOST');
if (!in_array($host, ['127.0.0.1', 'localhost'], true) || !db()) {
    echo "건너뜀: 로컬 테스트 DB 없음(DB_HOST={$host})\n"; exit(0);
}
payment_schema_ready(null);
if (!payment_schema_ready()) { echo "건너뜀: orders.estimate_id 칸 없음(database/20261202_orders_link_columns.sql)\n"; exit(0); }
$pdo = db();

// 가짜 포트원 + 웹훅 받을 로컬 웹 서버
$env = "PORTONE_STORE_ID=store-test PORTONE_CHANNEL_KEY=channel-key-test PORTONE_API_SECRET=test-secret "
     . "PORTONE_WEBHOOK_SECRET=" . escapeshellarg('whsec_' . base64_encode($whKey)) . " PAYMENT_MODE=test "
     . "PORTONE_API_BASE=http://127.0.0.1:{$port} FAKEPG_STATE=" . escapeshellarg($state);
$pg  = proc_open("exec env {$env} php -S 127.0.0.1:{$port} " . escapeshellarg(__DIR__ . '/fixtures/fake_portone.php'), [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p1);
$web = proc_open("exec env {$env} php -S 127.0.0.1:{$webPort} -t " . escapeshellarg(__DIR__ . '/../public'), [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p2);
usleep(600000);
register_shutdown_function(function () use ($pg, $web, $state) { proc_terminate($pg); proc_terminate($web); @unlink($state); });

function pg_state(): array { return json_decode((string) @file_get_contents(getenv('FAKEPG_STATE')), true) ?: []; }
function pg_set(string $id, array $patch): void {
    $s = pg_state(); $s[$id] = array_replace_recursive($s[$id] ?? [], $patch);
    file_put_contents(getenv('FAKEPG_STATE'), json_encode($s));
}
function pay_row(string $pid): array {
    $st = db()->prepare('SELECT p.status, p.amount, p.raw_response, o.status AS order_status, o.estimate_id, o.user_id, o.id AS order_id FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.pg_order_id = :p');
    $st->execute(['p' => $pid]);
    return $st->fetch() ?: [];
}
function est_status(int $id): string { $s = db()->prepare('SELECT status FROM estimates WHERE id=:i'); $s->execute(['i' => $id]); return (string) $s->fetchColumn(); }

// ── [TEST] 데이터 ──
$ids = ['users' => [], 'categories' => [], 'products' => [], 'estimates' => []];
$mk = function (string $sql, array $p, string $t) use ($pdo, &$ids): int { $pdo->prepare($sql)->execute($p); $id = (int) $pdo->lastInsertId(); $ids[$t][] = $id; return $id; };
$cust  = $mk("INSERT INTO users (role, name, email, password_hash, is_active, created_at) VALUES ('customer','[TEST] 개인','paytest-c@example.invalid','x',1,NOW())", [], 'users');
$corp  = $mk("INSERT INTO users (role, name, email, password_hash, is_active, created_at) VALUES ('corporate','[TEST] 기업','paytest-b@example.invalid','x',1,NOW())", [], 'users');
$other = $mk("INSERT INTO users (role, name, email, password_hash, is_active, created_at) VALUES ('customer','[TEST] 남','paytest-o@example.invalid','x',1,NOW())", [], 'users');
$cat   = $mk("INSERT INTO categories (name, slug, is_active, discount_customer, discount_corporate) VALUES ('[TEST] 결제', :s, 1, 20, 10)", ['s' => 'paytest-' . getmypid()], 'categories');
$prod  = $mk("INSERT INTO products (category_id, name, spec, price_b2c, price_b2b, cost_price, is_active) VALUES (:c,'[TEST] 측구','300', 13000, 0, 10000, 1)", ['c' => $cat], 'products');
$newEst = function (int $uid, int $ship = 50000, int $disc = 4000, ?int $adj = null) use ($mk, $pdo, $prod): int {
    $e = $mk("INSERT INTO estimates (user_id, customer_name, phone, email, status, created_at, shipping_fee, discount_amt) VALUES (:u,'[TEST] 고객','010-0000-0000','paytest@example.invalid','SENT',NOW(),:s,:d)", ['u' => $uid, 's' => $ship, 'd' => $disc], 'estimates');
    $pdo->prepare('INSERT INTO estimate_items (estimate_id, product_id, quantity, unit_price, adjusted_price) VALUES (:e,:p,3,13000,:a)')->execute(['e' => $e, 'p' => $prod, 'a' => $adj]);
    return $e;
};
$cleanup = function () use ($pdo, &$ids) {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($ids['estimates'] as $e) {
        foreach ($pdo->query('SELECT id FROM orders WHERE estimate_id=' . (int) $e)->fetchAll() as $o) {
            $pdo->exec('DELETE FROM payments WHERE order_id=' . (int) $o['id']);
            $pdo->exec('DELETE FROM order_items WHERE order_id=' . (int) $o['id']);
            $pdo->exec('DELETE FROM orders WHERE id=' . (int) $o['id']);
        }
        $pdo->exec('DELETE FROM estimate_items WHERE estimate_id=' . (int) $e);
        $pdo->exec('DELETE FROM estimates WHERE id=' . (int) $e);
    }
    foreach (['products', 'categories', 'users'] as $t) {
        foreach ($ids[$t] as $i) { $pdo->exec("DELETE FROM {$t} WHERE id=" . (int) $i); }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
};
register_shutdown_function($cleanup);

payment_feature_allows(null, 'all');
$U  = ['id' => $cust, 'role' => 'customer', 'name' => '[TEST]', 'email' => 'paytest-c@example.invalid'];
$UB = ['id' => $corp, 'role' => 'corporate', 'name' => '[TEST]', 'email' => 'paytest-b@example.invalid'];
$UO = ['id' => $other, 'role' => 'customer', 'name' => '[TEST]', 'email' => 'paytest-o@example.invalid'];

echo "■ 금액 (개인회원가 12,000×3 + 운임 50,000 − 할인 4,000 → 부가세)\n";
$e1 = $newEst($cust);
$d  = payment_load_estimate($e1);
eq('개인 최종', $d['amount']['final'], (36000 + 50000 - 4000) * 11 / 10);
$e2 = $newEst($corp, 0, 0);
eq('기업 최종(11,000×3 + 부가세)', payment_load_estimate($e2)['amount']['final'], 36300);
$e3 = $newEst($cust, 0, 0, 9000);
eq('직원 조정 단가 우선', payment_load_estimate($e3)['amount']['final'], 29700);

echo "■ 결제 준비\n";
eq('남의 견적', payment_prepare($e1, $UO, 'CARD')['code'] ?? '', 'not_found');
eq('잘못된 수단', payment_prepare($e1, $U, 'BITCOIN')['code'] ?? '', 'method');
$r = payment_prepare($e1, $U, 'CARD');
ok('준비 성공', $r['ok']);
$pid = $r['request']['paymentId'] ?? '';
eq('결제창 금액', $r['request']['totalAmount'] ?? 0, 90200);
eq('채널 키', $r['request']['channelKey'] ?? '', 'channel-key-test');
eq('포트원 사전 등록 금액', pg_state()[$pid]['amount']['total'] ?? 0, 90200);
$row = pay_row($pid);
eq('주문 대기', $row['order_status'] ?? '', 'PENDING');
eq('주문 회원 연결', (int) ($row['user_id'] ?? 0), $cust);
$oi = $pdo->query('SELECT unit_price FROM order_items WHERE order_id=' . (int) $row['order_id'])->fetchColumn();
eq('주문 품목 단가 = 회원가', (int) $oi, 12000);

echo "■ 다시 시도(같은 금액) → 같은 주문, 새 결제 번호\n";
$r2 = payment_prepare($e1, $U, 'CARD');
$pid2 = $r2['request']['paymentId'] ?? '';
ok('새 결제 번호', $r2['ok'] && $pid2 !== $pid);
eq('같은 주문', (int) (pay_row($pid2)['order_id'] ?? 0), (int) $row['order_id']);
eq('지난 번호로 확인 → 없음', payment_sync($pid, 'client', $cust)['code'] ?? '', 'not_found');

echo "■ 결제 완료 반영\n";
eq('남이 확인 요청', payment_sync($pid2, 'client', $other)['code'] ?? '', 'not_found');
pg_set($pid2, ['status' => 'PAID', 'transactionId' => 'tx-1', 'method' => ['type' => 'PaymentMethodCard', 'card' => ['issuer' => 'SHINHAN'], 'approvalNumber' => '0001']]);
$s = payment_sync($pid2, 'client', $cust);
ok('확인 성공', $s['ok'] && $s['status'] === 'PAID');
$row = pay_row($pid2);
eq('결제 DONE', $row['status'], 'DONE');
eq('주문 PAID', $row['order_status'], 'PAID');
eq('견적 완료', est_status($e1), 'APPROVED');
payment_sync($pid2, 'webhook');
eq('다시 불러도 그대로', pay_row($pid2)['status'], 'DONE');
eq('완료 뒤 준비 → 결제 불가', payment_prepare($e1, $U, 'CARD')['code'] ?? '', 'status');

echo "■ 금액 불일치 → 자동 취소\n";
$r = payment_prepare($e2, $UB, 'CARD');
$p3 = $r['request']['paymentId'];
pg_set($p3, ['status' => 'PAID', 'amount' => ['total' => 100]]);
$s = payment_sync($p3, 'client', $corp);
eq('불일치', $s['code'] ?? '', 'mismatch');
eq('포트원 취소됨', pg_state()[$p3]['status'], 'CANCELLED');
eq('결제 CANCELED', pay_row($p3)['status'], 'CANCELED');
eq('주문 CANCELED', pay_row($p3)['order_status'], 'CANCELED');
eq('견적은 발송됨 그대로', est_status($e2), 'SENT');

echo "■ 가상계좌 → 웹훅 입금\n";
$r = payment_prepare($e2, $UB, 'VIRTUAL_ACCOUNT');
$p4 = $r['request']['paymentId'];
eq('입금 기한 72시간', $r['request']['virtualAccount']['accountExpiry']['validHours'] ?? 0, 72);
ok('취소된 주문 대신 새 주문', (int) pay_row($p4)['order_id'] !== (int) pay_row($p3)['order_id']);
pg_set($p4, ['status' => 'VIRTUAL_ACCOUNT_ISSUED', 'method' => ['type' => 'PaymentMethodVirtualAccount', 'bank' => 'HANA', 'accountNumber' => '000111222333', 'expiredAt' => '2026-12-05T09:00:00Z']]);
payment_sync($p4, 'client', $corp);
$raw = json_decode(pay_row($p4)['raw_response'], true);
eq('입금 대기', [pay_row($p4)['status'], $raw['status']], ['READY', 'VIRTUAL_ACCOUNT_ISSUED']);
eq('계좌 안내 저장', $raw['virtualAccount']['accountNumber'] ?? '', '000111222333');
eq('입금 대기 중 다시 결제 → 막음', payment_prepare($e2, $UB, 'CARD')['code'] ?? '', 'vbank_waiting');
pg_set($p4, ['status' => 'PAID']);
$hook = function (string $body, bool $good = true) use ($whKey, $webPort): int {
    $id = 'msg_' . bin2hex(random_bytes(4)); $ts = (string) time();
    $sig = base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$body}", $good ? $whKey : 'wrong', true));
    $ch = curl_init("http://127.0.0.1:{$webPort}/api/payment/webhook.php");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "webhook-id: {$id}", "webhook-timestamp: {$ts}", "webhook-signature: v1,{$sig}"]]);
    curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return $code;
};
$body = json_encode(['type' => 'Transaction.Paid', 'timestamp' => date('c'), 'data' => ['paymentId' => $p4, 'storeId' => 'store-test']]);
eq('틀린 서명 → 401', $hook($body, false), 401);
eq('틀린 서명은 반영 안 함', pay_row($p4)['status'], 'READY');
eq('웹훅 → 200', $hook($body), 200);
eq('입금 완료 반영', [pay_row($p4)['status'], pay_row($p4)['order_status'], est_status($e2)], ['DONE', 'PAID', 'APPROVED']);
eq('같은 웹훅 다시 → 200', $hook($body), 200);
eq('관계없는 알림 → 200', $hook('{"type":"BillingKey.Issued","data":{}}'), 200);

echo "■ 다시 시도 전 이전 결제 확인(결제창은 끝났는데 확인 전 새로 준비)\n";
$r = payment_prepare($e3, $U, 'CARD');
$p5 = $r['request']['paymentId'];
pg_set($p5, ['status' => 'PAID']);
eq('새 준비 대신 새로고침 안내', payment_prepare($e3, $U, 'CARD')['code'] ?? '', 'reload');
eq('이전 결제가 반영됨', pay_row($p5)['order_status'], 'PAID');

echo "■ 관리자 취소\n";
eq('사유 없음', payment_admin_cancel($p5, '', ['id' => 1])['ok'], false);
ok('취소 성공', payment_admin_cancel($p5, '[TEST] 고객 요청', ['id' => 1])['ok']);
eq('취소 반영', [pay_row($p5)['status'], pay_row($p5)['order_status']], ['CANCELED', 'CANCELED']);
eq('견적도 취소', db()->query('SELECT status FROM estimates WHERE id = ' . (int) $e3)->fetchColumn(), 'CANCELED');

echo "■ 지난 번호로 늦게 결제됨(웹훅) → 자동 취소\n";
$e4 = $newEst($cust);
$r = payment_prepare($e4, $U, 'CARD'); $p6 = $r['request']['paymentId'];
$r = payment_prepare($e4, $U, 'CARD'); $p7 = $r['request']['paymentId'];
pg_set($p6, ['status' => 'PAID']);
eq('웹훅 200', $hook(json_encode(['type' => 'Transaction.Paid', 'data' => ['paymentId' => $p6]])), 200);
eq('지난 번호 결제는 취소', pg_state()[$p6]['status'], 'CANCELLED');
eq('지금 주문은 대기 그대로', pay_row($p7)['order_status'], 'PENDING');

echo "\n결과: {$pass} 통과, {$fail} 실패\n";
exit($fail > 0 ? 1 : 0);
