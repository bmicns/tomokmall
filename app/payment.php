<?php
declare(strict_types=1);
/**
 * 결제 (포트원 V2 · KG이니시스) — 확정 견적서 결제. 설계: Claude Doc '토목몰 결제 연동 설계안'(2026-12-02),
 * 사용자 결정 2026-12-02: 금액 = 회원 등급 단가(직원 조정 단가 우선) + 운임 − 할인 + 부가세 10%,
 * 직원이 발송한 견적(SENT)에서 결제 → 결제 완료 시 견적 완료(APPROVED), orders 에 user_id·estimate_id 칸 추가, 가상계좌 기한 3일.
 *
 * 원칙
 *  - 결제 금액은 서버가 견적서로 계산한다(화면·브라우저 값을 믿지 않음). 결제창을 열기 전에 포트원에 '사전 등록'해 금액을 고정한다.
 *  - 결제 결과는 포트원 API 재조회로만 확정한다(결제창 결과·웹훅 본문은 신호일 뿐). 금액·채널이 다르면 자동 취소.
 *  - 결제창 결과·웹훅이 여러 번 와도 결과는 한 번(payment_sync — 트랜잭션 + 줄 잠금, 같은 상태면 넘어감).
 *  - 키는 getenv 로만(PORTONE_STORE_ID·PORTONE_CHANNEL_KEY·PORTONE_API_SECRET·PORTONE_WEBHOOK_SECRET·PAYMENT_MODE).
 *    테스트 → 실결제 전환 = /app/.env 값만 교체(코드 변경 없음).
 *  - 카드번호·개인정보는 저장·로그하지 않는다. raw_response 에는 결제 수단·승인·가상계좌 안내에 필요한 값만.
 * 금지: 가격 계산식 변경(app/pricing.php 는 price_bundle 을 부르기만), 가격 표 구조 변경(ENUM·UNIQUE 그대로).
 */

require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/features.php';

const PAYMENT_METHODS        = ['CARD' => '신용카드', 'TRANSFER' => '실시간 계좌이체', 'VIRTUAL_ACCOUNT' => '가상계좌'];
const PAYMENT_VBANK_HOURS    = 72;          // 가상계좌 입금 기한 3일(사용자 결정 2026-12-02)
const PAYMENT_CURRENCY_SDK   = 'CURRENCY_KRW';
const PAYMENT_WEBHOOK_SKEW   = 300;         // 웹훅 보낸 시각 허용 오차(초)
const PAYMENT_LOG_FILE       = __DIR__ . '/logs/payment.log';
const PAYMENT_ERR_GENERIC    = '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.';

// ── 설정 ──────────────────────────────────────────────────────────────────────

/**
 * @return array{store_id:string, channel_key:string, api_secret:string, webhook_secret:string, mode:string, api_base:string}
 */
function payment_config(): array
{
    $mode = strtolower(trim((string) getenv('PAYMENT_MODE')));
    return [
        'store_id'       => trim((string) getenv('PORTONE_STORE_ID')),
        'channel_key'    => trim((string) getenv('PORTONE_CHANNEL_KEY')),
        'api_secret'     => trim((string) getenv('PORTONE_API_SECRET')),
        'webhook_secret' => trim((string) getenv('PORTONE_WEBHOOK_SECRET')),
        'mode'           => $mode === 'live' ? 'live' : 'test',   // 값이 없거나 잘못되면 테스트로(실결제로 잘못 가지 않게)
        'api_base'       => rtrim((string) (getenv('PORTONE_API_BASE') ?: 'https://api.portone.io'), '/'),
    ];
}

function payment_configured(): bool
{
    $c = payment_config();
    return $c['store_id'] !== '' && $c['channel_key'] !== '' && $c['api_secret'] !== '';
}

/**
 * 이 사용자에게 [결제하기]를 보여 줄지 — 기능 스위치 + 키 설정 + DB 칸(orders.estimate_id) 준비.
 */
function payment_visible(?array $user): bool
{
    if ($user === null || !payment_feature_allows($user) || !payment_configured()) {
        return false;
    }
    return payment_schema_ready();
}

/**
 * orders.user_id·estimate_id 칸이 있는지(마이그레이션 20261202 반영 전이면 결제 기능을 숨김).
 */
function payment_schema_ready(?bool $set = null): bool
{
    static $ready = null;
    if ($set !== null) { $ready = $set; }
    if ($ready !== null) { return $ready; }
    $pdo = db();
    if (!$pdo) { return $ready = false; }
    try {
        $st = $pdo->query("SHOW COLUMNS FROM orders LIKE 'estimate_id'");
        $ready = $st !== false && $st->fetch() !== false;
    } catch (\Throwable $e) {
        $ready = false;
    }
    return $ready;
}

// ── 금액 (순수 함수 — tests/payment.test.php) ──────────────────────────────────

/**
 * 견적 주인의 회원 등급 단가 — 고객 화면 표시 단가(display_unit_price)와 같은 규칙을 세션이 아닌 회원 역할로.
 * 개인(customer) = 개인회원가(없으면 판매가), 기업·직원·관리자 = 기업회원가, 판매가보다 비싸면 판매가, 판매가 0 = 0(가격 문의).
 */
function payment_member_unit_price(array $product, string $role): int
{
    $b    = price_bundle($product);
    $list = (int) $b['list'];
    if ($list <= 0) {
        return 0;
    }
    $tier = in_array($role, ['corporate', 'staff', 'admin'], true)
        ? (int) $b['corporate']
        : ((int) $b['customer'] > 0 ? (int) $b['customer'] : $list);
    return min($tier, $list);
}

/**
 * 결제 금액 계산. 품목 단가 = 직원 조정 단가(adjusted_price)가 있으면 그 값, 없으면 회원 등급 단가.
 * 공급가액 = 상품 합계 + 운임 − 할인(0 미만이면 0), 부가세 = 공급가액 × 10%(원 단위 반올림, estimate_amount_summary 와 같은 정수식).
 *
 * @param  list<array{quantity:int, adjusted_price:?int, member_price:int}> $items
 * @return array{ok:bool, error?:string, lines:list<array{unit:int, subtotal:int}>, goods:int, shipping:int, discount:int, taxable:int, vat:int, final:int}
 */
function payment_calc_amount(array $items, int $shippingFee, int $discount): array
{
    $lines = [];
    $goods = 0;
    $missing = false;
    foreach ($items as $it) {
        $qty  = max(0, (int) $it['quantity']);
        $adj  = $it['adjusted_price'];
        $unit = ($adj !== null && $adj !== '') ? max(0, (int) $adj) : max(0, (int) $it['member_price']);
        if ($unit <= 0 || $qty <= 0) {
            $missing = true;
        }
        $lines[] = ['unit' => $unit, 'subtotal' => $unit * $qty];
        $goods  += $unit * $qty;
    }
    $shipping = max(0, $shippingFee);
    $discount = max(0, $discount);
    $taxable  = max(0, $goods + $shipping - $discount);
    $vat      = intdiv($taxable + 5, 10);
    $out = [
        'ok' => true, 'lines' => $lines, 'goods' => $goods, 'shipping' => $shipping, 'discount' => $discount,
        'taxable' => $taxable, 'vat' => $vat, 'final' => $taxable + $vat,
    ];
    if (!$items) {
        $out['ok'] = false; $out['error'] = 'empty';
    } elseif ($missing) {
        $out['ok'] = false; $out['error'] = 'price_missing';   // 가격 문의(0원)·수량 0 품목 — 직원이 단가를 정해야 결제 가능
    } elseif ($out['final'] <= 0) {
        $out['ok'] = false; $out['error'] = 'zero_amount';
    }
    return $out;
}

/**
 * 포트원 결제 상태 → payments.status(기존 ENUM 그대로)·orders.status.
 * 가상계좌 발급(VIRTUAL_ACCOUNT_ISSUED)은 READY(입금 대기) — 구분은 raw_response.status.
 *
 * @return array{payment:string, order:?string}  order null = 주문 상태 그대로
 */
function payment_status_map(string $portoneStatus): array
{
    return match ($portoneStatus) {
        'PAID'                   => ['payment' => 'DONE',             'order' => 'PAID'],
        'VIRTUAL_ACCOUNT_ISSUED' => ['payment' => 'READY',            'order' => 'PENDING'],
        'CANCELLED'              => ['payment' => 'CANCELED',         'order' => 'CANCELED'],
        'PARTIAL_CANCELLED'      => ['payment' => 'PARTIAL_CANCELED', 'order' => null],
        'FAILED'                 => ['payment' => 'ABORTED',          'order' => null],
        default                  => ['payment' => 'READY',            'order' => null],   // READY·PAY_PENDING 등
    };
}

/**
 * 포트원 응답에서 저장할 값만 남김(개인정보·카드번호 없음).
 */
function payment_raw_subset(array $p): array
{
    $m  = is_array($p['method'] ?? null) ? $p['method'] : [];
    $va = [];
    if (($m['type'] ?? '') === 'PaymentMethodVirtualAccount') {
        $va = [
            'bank'          => (string) ($m['bank'] ?? ''),
            'accountNumber' => (string) ($m['accountNumber'] ?? ''),
            'remitteeName'  => (string) ($m['remitteeName'] ?? ''),
            'expiredAt'     => (string) ($m['expiredAt'] ?? ''),
        ];
    }
    $card = [];
    if (($m['type'] ?? '') === 'PaymentMethodCard') {
        $card = [
            'issuer'         => (string) ($m['card']['issuer'] ?? ''),
            'name'           => (string) ($m['card']['name'] ?? ''),
            'approvalNumber' => (string) ($m['approvalNumber'] ?? ''),
            'installmentMonth' => (int) ($m['installment']['month'] ?? 0),
        ];
    }
    return array_filter([
        'status'        => (string) ($p['status'] ?? ''),
        'method'        => (string) ($m['type'] ?? ''),
        'card'          => $card ?: null,
        'virtualAccount'=> $va ?: null,
        'bank'          => ($m['type'] ?? '') === 'PaymentMethodTransfer' ? (string) ($m['bank'] ?? '') : null,
        'transactionId' => (string) ($p['transactionId'] ?? ''),
        'pgTxId'        => (string) ($p['pgTxId'] ?? ''),
        'channelType'   => (string) ($p['channel']['type'] ?? ''),
        'total'         => (int) ($p['amount']['total'] ?? 0),
        'cancelled'     => (int) ($p['amount']['cancelled'] ?? 0),
        'paidAt'        => (string) ($p['paidAt'] ?? ''),
        'cancelledAt'   => (string) ($p['cancelledAt'] ?? ''),
        'receiptUrl'    => (string) ($p['receiptUrl'] ?? ''),
        'syncedAt'      => date('c'),
    ], static fn($v) => $v !== null && $v !== '');
}

/**
 * 포트원 응답이 이 결제와 맞는지 — 금액·통화·상점·채널(테스트/실연동). 어긋나면 이유 문자열, 맞으면 null.
 */
function payment_mismatch(array $remote, int $expectedAmount, array $cfg): ?string
{
    if ((int) ($remote['amount']['total'] ?? -1) !== $expectedAmount) {
        return 'amount';
    }
    $cur = (string) ($remote['currency'] ?? 'KRW');
    if ($cur !== 'KRW' && $cur !== 'CURRENCY_KRW') {
        return 'currency';
    }
    if (isset($remote['storeId']) && $cfg['store_id'] !== '' && $remote['storeId'] !== $cfg['store_id']) {
        return 'store';
    }
    $ch = strtoupper((string) ($remote['channel']['type'] ?? ''));
    if ($ch !== '' && $ch !== ($cfg['mode'] === 'live' ? 'LIVE' : 'TEST')) {
        return 'channel';
    }
    return null;
}

// ── 웹훅 서명 (Standard Webhooks — 순수 함수) ─────────────────────────────────

/**
 * 포트원 V2 웹훅 서명 확인. 서명 = base64(HMAC-SHA256(key, "{id}.{timestamp}.{body}")), 헤더 webhook-signature 에 'v1,<서명>' 여러 개.
 * 시크릿이 'whsec_' 로 시작하면 그 뒤를 base64 로 풀어 키로 쓴다.
 */
function payment_webhook_verify(string $secret, string $id, string $timestamp, string $signatureHeader, string $body, ?int $now = null): bool
{
    if ($secret === '' || $id === '' || !ctype_digit($timestamp) || $signatureHeader === '') {
        return false;
    }
    $now ??= time();
    if (abs($now - (int) $timestamp) > PAYMENT_WEBHOOK_SKEW) {
        return false;
    }
    $key = $secret;
    if (str_starts_with($secret, 'whsec_')) {
        $dec = base64_decode(substr($secret, 6), true);
        if ($dec === false) {
            return false;
        }
        $key = $dec;
    }
    $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
    foreach (preg_split('/\s+/', trim($signatureHeader)) ?: [] as $part) {
        [$ver, $sig] = array_pad(explode(',', $part, 2), 2, '');
        if ($ver === 'v1' && hash_equals($expected, $sig)) {
            return true;
        }
    }
    return false;
}

// ── 포트원 API ─────────────────────────────────────────────────────────────────

/**
 * @return array{ok:bool, status:int, body:array}
 */
function portone_api(string $method, string $path, ?array $json = null): array
{
    $cfg = payment_config();
    $headers = ['Authorization: PortOne ' . $cfg['api_secret'], 'Accept: application/json'];
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 15,
        // 운영(닷홈)에서 주소 찾기(DNS)가 간혹 5초 넘게 멈춤(12-03 결제창 열기 실패가 번갈아 남) — IPv4 주소만 찾게 해 지연을 줄임
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
    ];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;

    // 연결 전 실패(요청이 포트원에 가지 않음)는 한 번 다시 시도한다. 요청이 간 뒤의 실패는 다시 보내지 않음(취소 등 중복 방지)
    for ($try = 1; ; $try++) {
        $ch = curl_init($cfg['api_base'] . $path);
        curl_setopt_array($ch, $opts);
        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = curl_errno($ch);
        $sent   = (int) curl_getinfo($ch, CURLINFO_REQUEST_SIZE) > 0;
        $dns    = round((float) curl_getinfo($ch, CURLINFO_NAMELOOKUP_TIME), 2);
        curl_close($ch);
        if ($err !== 0 && $status === 0 && !$sent && $try < 2) {
            payment_log('api_retry', ['path' => preg_replace('~/payments/[^/]+~', '/payments/*', $path), 'curl' => $err, 'dns' => $dns]);
            continue;
        }
        break;
    }
    $body = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    if ($err !== 0 || $status < 200 || $status >= 300) {
        payment_log('api_error', ['path' => preg_replace('~/payments/[^/]+~', '/payments/*', $path), 'status' => $status, 'curl' => $err, 'type' => (string) ($body['type'] ?? ''), 'dns' => $dns, 'try' => $try]);
        return ['ok' => false, 'status' => $status, 'body' => $body];
    }
    return ['ok' => true, 'status' => $status, 'body' => $body];
}

function portone_get_payment(string $paymentId): ?array
{
    // 하위 상점(토목몰)의 결제는 storeId 를 붙여야 찾는다 — 없으면 결제가 있어도 404(12-03 테스트 결제로 확인)
    $r = portone_api('GET', '/payments/' . rawurlencode($paymentId) . '?storeId=' . rawurlencode(payment_config()['store_id']));
    return $r['ok'] ? $r['body'] : null;
}

// ── 기록 ───────────────────────────────────────────────────────────────────────

/** 결제 번호·상태만(개인정보·키 없음). 실패해도 결제 흐름은 계속. */
function payment_log(string $event, array $ctx = []): void
{
    $line = date('c') . ' ' . $event . ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE) . "\n";
    try {
        @is_dir(dirname(PAYMENT_LOG_FILE)) || @mkdir(dirname(PAYMENT_LOG_FILE), 0755, true);
        @file_put_contents(PAYMENT_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
    } catch (\Throwable $e) {
        // 기록 실패는 무시(결제 처리와 무관)
    }
}

// ── 견적 읽기 ──────────────────────────────────────────────────────────────────

/**
 * 견적 + 품목 + 결제 금액. 없으면 null.
 *
 * @return array{estimate:array, owner_role:string, items:list<array>, amount:array}|null
 */
function payment_load_estimate(int $estimateId, ?PDO $pdo = null, bool $forUpdate = false): ?array
{
    $pdo ??= db();
    if (!$pdo || $estimateId <= 0) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM estimates WHERE id = :id' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute(['id' => $estimateId]);
    $est = $st->fetch();
    if (!$est) {
        return null;
    }
    $role = 'customer';
    if (!empty($est['user_id'])) {
        $u = $pdo->prepare('SELECT role FROM users WHERE id = :id');
        $u->execute(['id' => (int) $est['user_id']]);
        $role = (string) ($u->fetchColumn() ?: 'customer');
    }
    $it = $pdo->prepare(
        'SELECT ei.id, ei.product_id, ei.quantity, ei.unit_price, ei.adjusted_price,
                p.name, p.spec, p.category_id, p.price_b2c, p.price_b2b, p.cost_price, p.is_active
         FROM estimate_items ei LEFT JOIN products p ON p.id = ei.product_id
         WHERE ei.estimate_id = :eid ORDER BY ei.id'
    );
    $it->execute(['eid' => $estimateId]);
    $items = [];
    foreach ($it->fetchAll() as $r) {
        $member = $r['price_b2c'] !== null ? payment_member_unit_price($r, $role) : (int) $r['unit_price'];
        $r['adjusted_price'] = $r['adjusted_price'] !== null ? (int) $r['adjusted_price'] : null;
        $r['member_price']   = $member;
        $items[] = $r;
    }
    $amount = payment_calc_amount(
        array_map(static fn(array $r): array => [
            'quantity' => (int) $r['quantity'], 'adjusted_price' => $r['adjusted_price'], 'member_price' => (int) $r['member_price'],
        ], $items),
        (int) ($est['shipping_fee'] ?? 0),
        (int) ($est['discount_amt'] ?? 0)
    );
    foreach ($amount['lines'] as $i => $ln) {
        $items[$i]['pay_unit']     = $ln['unit'];
        $items[$i]['pay_subtotal'] = $ln['subtotal'];
    }
    return ['estimate' => $est, 'owner_role' => $role, 'items' => $items, 'amount' => $amount];
}

/**
 * 이 견적의 최근 주문·결제(취소 포함 최신 1건). 없으면 null.
 */
function payment_latest_for_estimate(int $estimateId, ?PDO $pdo = null): ?array
{
    $pdo ??= db();
    if (!$pdo || !payment_schema_ready()) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT o.id AS order_id, o.status AS order_status, o.total_amount, o.user_id, o.estimate_id,
                p.id AS payment_row_id, p.pg_order_id AS payment_id, p.status AS payment_status, p.amount,
                p.paid_at, p.raw_response, p.created_at
         FROM orders o LEFT JOIN payments p ON p.order_id = o.id
         WHERE o.estimate_id = :eid ORDER BY o.id DESC LIMIT 1'
    );
    $st->execute(['eid' => $estimateId]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $row['raw'] = is_string($row['raw_response'] ?? null) ? (json_decode($row['raw_response'], true) ?: []) : [];
    return $row;
}

// ── 결제 준비 ──────────────────────────────────────────────────────────────────

function payment_new_id(int $orderId): string
{
    return 'tm' . date('ymd') . '-' . $orderId . '-' . bin2hex(random_bytes(4));
}

function payment_order_name(array $items, int $estimateId): string
{
    $first = trim((string) ($items[0]['name'] ?? '건축자재'));
    $name  = mb_strimwidth($first, 0, 40, '…', 'UTF-8');
    $more  = count($items) - 1;
    return $more > 0 ? "{$name} 외 {$more}건" : $name;
}

function payment_site_url(): string
{
    $env = rtrim((string) getenv('PAYMENT_SITE_URL'), '/');
    if ($env !== '') {
        return $env;
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'tomokmall.dothome.co.kr');
    $local = str_starts_with($host, 'localhost') || str_starts_with($host, '127.0.0.1');
    return ($local ? 'http://' : 'https://') . $host;
}

/**
 * 결제창을 열기 위한 준비. 성공하면 브라우저 SDK 에 넘길 값.
 *
 * @return array{ok:bool, error?:string, code?:string, request?:array}
 */
function payment_prepare(int $estimateId, array $user, string $method): array
{
    if (!isset(PAYMENT_METHODS[$method])) {
        return ['ok' => false, 'code' => 'method', 'error' => '결제 수단을 선택해 주세요.'];
    }
    if (!payment_visible($user)) {
        return ['ok' => false, 'code' => 'unavailable', 'error' => '지금은 온라인 결제를 이용할 수 없습니다.'];
    }
    $pdo = db();
    $cfg = payment_config();

    // 이전 시도 결제 번호가 그사이 실제로 결제·계좌 발급됐는지 먼저 확인(결제 번호를 새로 바꾸면 그 결제를 놓치므로)
    $before = payment_latest_for_estimate($estimateId, $pdo);
    if ($before && $before['order_status'] === 'PENDING' && (int) $before['user_id'] === (int) $user['id']
        && !empty($before['payment_id']) && $before['payment_status'] === 'READY'
        && ($before['raw']['status'] ?? '') !== 'VIRTUAL_ACCOUNT_ISSUED') {   // 입금 대기는 아래에서 안내
        $old = portone_get_payment((string) $before['payment_id']);
        if ($old !== null && in_array($old['status'] ?? '', ['PAID', 'VIRTUAL_ACCOUNT_ISSUED'], true)) {
            payment_sync((string) $before['payment_id'], 'prepare_check', (int) $user['id']);
            return ['ok' => false, 'code' => 'reload', 'error' => '이미 진행된 결제가 있습니다. 화면을 새로고침해 주세요.'];
        }
    }

    try {
        $pdo->beginTransaction();
        $data = payment_load_estimate($estimateId, $pdo, true);   // 견적 줄 잠금 — 같은 견적 동시 결제 준비 막기
        if (!$data || (int) ($data['estimate']['user_id'] ?? 0) !== (int) $user['id']) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'not_found', 'error' => '견적을 찾을 수 없습니다.'];
        }
        $est = $data['estimate'];
        $direct = payment_review_user($user) && (string) $est['status'] === 'REQUESTED';   // 심사용 계정은 발송 전 견적도 바로 결제
        if ((string) $est['status'] !== 'SENT' && !$direct) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'status', 'error' => '담당자가 확정한 견적만 결제할 수 있습니다.'];
        }
        $amount = $data['amount'];
        if (!$amount['ok']) {
            $pdo->rollBack();
            return ['ok' => false, 'code' => $amount['error'] ?? 'amount', 'error' => '가격 문의 품목이 있어 결제할 수 없습니다. 담당자에게 문의해 주세요.'];
        }

        // 이미 진행 중이거나 끝난 결제
        $prev = payment_latest_for_estimate($estimateId, $pdo);
        $orderId = 0;
        if ($prev && $prev['order_status'] !== 'CANCELED') {
            if ($prev['order_status'] !== 'PENDING' || $prev['payment_status'] === 'DONE') {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 'paid', 'error' => '이미 결제가 완료된 견적입니다.'];
            }
            if (($prev['raw']['status'] ?? '') === 'VIRTUAL_ACCOUNT_ISSUED') {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 'vbank_waiting', 'error' => '발급된 가상계좌로 입금해 주세요. 입금 기한이 지나면 다시 결제할 수 있습니다.'];
            }
            if ((int) $prev['amount'] === (int) $amount['final']) {
                $orderId = (int) $prev['order_id'];      // 같은 금액 — 이 주문을 다시 씀(새 결제 번호)
            } else {
                // 금액이 달라졌으면(직원이 견적을 고침 등) 이전 대기 주문을 취소하고 새로 만든다(행은 지우지 않음)
                $pdo->prepare("UPDATE orders SET status = 'CANCELED' WHERE id = :id AND status = 'PENDING'")
                    ->execute(['id' => (int) $prev['order_id']]);
                $pdo->prepare("UPDATE payments SET status = 'ABORTED' WHERE order_id = :id AND status = 'READY'")
                    ->execute(['id' => (int) $prev['order_id']]);
            }
        }

        if ($orderId === 0) {
            $pdo->prepare(
                "INSERT INTO orders (user_id, estimate_id, session_key, customer_name, phone, email, status, total_amount)
                 VALUES (:uid, :eid, :sk, :name, :phone, :email, 'PENDING', :total)"
            )->execute([
                'uid'   => (int) $user['id'],
                'eid'   => $estimateId,
                'sk'    => 'est-' . $estimateId,
                'name'  => (string) $est['customer_name'],
                'phone' => (string) $est['phone'],
                'email' => $est['email'] ?: ($user['email'] ?? null),
                'total' => (int) $amount['final'],
            ]);
            $orderId = (int) $pdo->lastInsertId();
            $oi = $pdo->prepare('INSERT INTO order_items (order_id, product_id, quantity, unit_price) VALUES (:oid, :pid, :qty, :price)');
            foreach ($data['items'] as $it) {
                $oi->execute(['oid' => $orderId, 'pid' => (int) $it['product_id'], 'qty' => (int) $it['quantity'], 'price' => (int) $it['pay_unit']]);
            }
        }

        $paymentId = payment_new_id($orderId);
        // payments 는 주문당 1줄(order_id UNIQUE) — 다시 시도하면 결제 번호만 새로
        $pdo->prepare(
            "INSERT INTO payments (order_id, pg_provider, pg_order_id, amount, status, raw_response)
             VALUES (:oid, 'INICIS', :pid, :amt, 'READY', :raw)
             ON DUPLICATE KEY UPDATE pg_order_id = VALUES(pg_order_id), pg_payment_key = NULL, status = 'READY', paid_at = NULL, raw_response = VALUES(raw_response)"
        )->execute([
            'oid' => $orderId, 'pid' => $paymentId, 'amt' => (int) $amount['final'],
            'raw' => json_encode(['status' => 'PREPARED', 'method' => $method, 'mode' => $cfg['mode']], JSON_UNESCAPED_UNICODE),
        ]);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        payment_log('prepare_error', ['estimate' => $estimateId, 'err' => get_class($e)]);
        return ['ok' => false, 'code' => 'server', 'error' => PAYMENT_ERR_GENERIC];
    }

    // 사전 등록: 이 결제 번호는 이 금액으로만 결제되도록 포트원에 먼저 알림
    $pre = portone_api('POST', '/payments/' . rawurlencode($paymentId) . '/pre-register', [
        'storeId' => $cfg['store_id'], 'totalAmount' => (int) $amount['final'], 'currency' => 'KRW',
    ]);
    if (!$pre['ok']) {
        return ['ok' => false, 'code' => 'pre_register', 'error' => PAYMENT_ERR_GENERIC];
    }
    payment_log('prepared', ['payment' => $paymentId, 'order' => $orderId, 'method' => $method, 'amount' => (int) $amount['final']]);

    $req = [
        'storeId'     => $cfg['store_id'],
        'channelKey'  => $cfg['channel_key'],
        'paymentId'   => $paymentId,
        'orderName'   => payment_order_name($data['items'], $estimateId),
        'totalAmount' => (int) $amount['final'],
        'currency'    => PAYMENT_CURRENCY_SDK,
        'payMethod'   => $method,
        'customer'    => array_filter([
            'fullName'    => (string) $est['customer_name'],
            'phoneNumber' => preg_replace('/\D/', '', (string) $est['phone']),
            'email'       => (string) ($est['email'] ?: ($user['email'] ?? '')),
        ]),
        'redirectUrl' => payment_site_url() . '/payment-result.php',
    ];
    if ($method === 'VIRTUAL_ACCOUNT') {
        $req['virtualAccount'] = ['accountExpiry' => ['validHours' => PAYMENT_VBANK_HOURS]];
    }
    return ['ok' => true, 'request' => $req, 'test' => $cfg['mode'] === 'test'];
}

// ── 결제 상태 반영 (결제창 결과·모바일 돌아옴·웹훅 공통) ─────────────────────────

/**
 * 포트원에 다시 물어 이 결제의 상태를 반영한다. 여러 번 불려도 결과는 한 번.
 * $ownerId 가 있으면 그 회원의 주문인지도 확인(결제창 결과 경로). 웹훅은 null.
 *
 * @return array{ok:bool, error?:string, code?:string, status?:string, estimate_id?:int}
 */
function payment_sync(string $paymentId, string $source, ?int $ownerId = null): array
{
    $pdo = db();
    if (!$pdo || $paymentId === '' || strlen($paymentId) > 64) {
        return ['ok' => false, 'code' => 'bad_request', 'error' => '결제 정보를 찾을 수 없습니다.'];
    }
    $st = $pdo->prepare('SELECT p.order_id, o.user_id, o.estimate_id FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.pg_order_id = :pid');
    $st->execute(['pid' => $paymentId]);
    $ref = $st->fetch();
    if (!$ref && $ownerId === null && preg_match('/^tm\d{6}-\d+-[0-9a-f]{8}$/', $paymentId)) {
        payment_cancel_orphan($paymentId, $source);   // 지난 시도 번호로 들어온 결제 — 연결된 주문이 없으니 돌려줌
    }
    if (!$ref || ($ownerId !== null && (int) $ref['user_id'] !== $ownerId)) {
        return ['ok' => false, 'code' => 'not_found', 'error' => '결제 정보를 찾을 수 없습니다.'];
    }

    $remote = portone_get_payment($paymentId);
    if ($remote === null) {
        return ['ok' => false, 'code' => 'remote', 'error' => PAYMENT_ERR_GENERIC];
    }
    $cfg    = payment_config();
    $rs     = (string) ($remote['status'] ?? '');
    $map    = payment_status_map($rs);
    $cancel = null;

    try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare(
            'SELECT p.id, p.order_id, p.pg_order_id, p.amount, p.status, p.raw_response, o.status AS order_status, o.estimate_id
             FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.pg_order_id = :pid FOR UPDATE'
        );
        $lk->execute(['pid' => $paymentId]);
        $row = $lk->fetch();
        if (!$row) {   // 그사이 새 결제 번호로 다시 시도함 — 이 번호는 지난 시도
            $pdo->rollBack();
            return ['ok' => false, 'code' => 'superseded', 'error' => '결제 정보를 찾을 수 없습니다.'];
        }
        $prevRaw = is_string($row['raw_response']) ? (json_decode($row['raw_response'], true) ?: []) : [];

        if (in_array($rs, ['PAID', 'VIRTUAL_ACCOUNT_ISSUED'], true)) {
            $bad = payment_mismatch($remote, (int) $row['amount'], $cfg);
            if ($bad !== null) {
                $cancel = $bad;
            }
        }

        $raw = payment_raw_subset($remote);
        if ($cancel === null) {
            $same = $row['status'] === $map['payment'] && ($prevRaw['status'] ?? '') === $rs;
            if (!$same) {
                $pdo->prepare(
                    'UPDATE payments SET status = :st, pg_payment_key = :key, raw_response = :raw,
                            paid_at = CASE WHEN :paid = 1 THEN COALESCE(paid_at, NOW()) ELSE paid_at END
                     WHERE id = :id'
                )->execute([
                    'st' => $map['payment'], 'key' => (string) ($remote['transactionId'] ?? '') ?: null,
                    'raw' => json_encode($raw, JSON_UNESCAPED_UNICODE), 'paid' => $rs === 'PAID' ? 1 : 0, 'id' => (int) $row['id'],
                ]);
                if ($map['order'] !== null && $row['order_status'] !== $map['order']
                    && !($map['order'] === 'PENDING' && $row['order_status'] !== 'PENDING')) {
                    $pdo->prepare('UPDATE orders SET status = :st WHERE id = :id')
                        ->execute(['st' => $map['order'], 'id' => (int) $row['order_id']]);
                }
                if ($rs === 'PAID' && !empty($row['estimate_id'])) {   // 결제 완료 → 견적 완료(SENT, 심사용 계정의 바로 결제는 REQUESTED)
                    $pdo->prepare("UPDATE estimates SET status = 'APPROVED' WHERE id = :id AND status IN ('SENT', 'REQUESTED', 'EXPIRED')")
                        ->execute(['id' => (int) $row['estimate_id']]);
                }
            }
            // 전액 취소 → 견적도 취소(결제로 완료된 견적만, 12-03 마스터님 요청). 이미 취소가 반영된 결제를 다시 맞출 때도 적용
            if ($rs === 'CANCELLED' && !empty($row['estimate_id'])) {
                $pdo->prepare("UPDATE estimates SET status = 'CANCELED' WHERE id = :id AND status = 'APPROVED'")
                    ->execute(['id' => (int) $row['estimate_id']]);
            }
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        payment_log('sync_error', ['payment' => $paymentId, 'source' => $source, 'err' => get_class($e)]);
        return ['ok' => false, 'code' => 'server', 'error' => PAYMENT_ERR_GENERIC];
    }

    if ($cancel !== null) {
        payment_log('mismatch_cancel', ['payment' => $paymentId, 'reason' => $cancel, 'source' => $source]);
        portone_api('POST', '/payments/' . rawurlencode($paymentId) . '/cancel', ['reason' => '결제 정보 불일치 자동 취소', 'storeId' => payment_config()['store_id']]);
        // 취소 결과는 다시 조회해 반영(재귀 1회 — 취소 뒤에는 CANCELLED 라 더 취소하지 않음)
        $again = portone_get_payment($paymentId);
        if ($again !== null && ($again['status'] ?? '') === 'CANCELLED') {
            payment_sync($paymentId, $source . '+cancel', $ownerId);
        }
        return ['ok' => false, 'code' => 'mismatch', 'error' => '결제 정보가 맞지 않아 결제가 취소되었습니다. 다시 시도해 주세요.', 'estimate_id' => (int) $ref['estimate_id']];
    }
    payment_log('synced', ['payment' => $paymentId, 'source' => $source, 'status' => $rs]);
    return ['ok' => true, 'status' => $rs, 'estimate_id' => (int) $ref['estimate_id']];
}

/**
 * 주문과 연결되지 않은 결제(지난 시도 결제 번호로 늦게 결제·계좌 발급됨)는 고객 돈을 놓치지 않게 바로 취소한다.
 * 웹훅 경로에서만 부른다(포트원에 다시 물어 PAID·VIRTUAL_ACCOUNT_ISSUED 일 때만).
 */
function payment_cancel_orphan(string $paymentId, string $source): void
{
    $remote = portone_get_payment($paymentId);
    if ($remote === null || !in_array($remote['status'] ?? '', ['PAID', 'VIRTUAL_ACCOUNT_ISSUED'], true)) {
        return;
    }
    if (($remote['method']['type'] ?? '') === 'PaymentMethodVirtualAccount' && ($remote['status'] ?? '') === 'PAID') {
        payment_log('orphan_vbank_paid', ['payment' => $paymentId, 'source' => $source]);   // 환불 계좌 필요 — 포트원 콘솔에서 확인
        return;
    }
    $r = portone_api('POST', '/payments/' . rawurlencode($paymentId) . '/cancel', ['reason' => '이전 결제 시도 자동 취소', 'storeId' => payment_config()['store_id']]);
    payment_log('orphan_cancel', ['payment' => $paymentId, 'source' => $source, 'ok' => $r['ok']]);
}

/**
 * 관리자 결제 취소(전액). 가상계좌 입금 후 환불은 환불 계좌가 필요해 여기서는 막고 포트원 콘솔에서.
 *
 * @return array{ok:bool, error?:string}
 */
function payment_admin_cancel(string $paymentId, string $reason, array $admin): array
{
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 200) {
        return ['ok' => false, 'error' => '취소 사유를 200자 이내로 적어 주세요.'];
    }
    $remote = portone_get_payment($paymentId);
    if ($remote === null) {
        return ['ok' => false, 'error' => PAYMENT_ERR_GENERIC];
    }
    $isVbank = (($remote['method']['type'] ?? '') === 'PaymentMethodVirtualAccount');
    if ($isVbank && ($remote['status'] ?? '') === 'PAID') {
        return ['ok' => false, 'error' => '가상계좌 입금 후 환불은 환불 계좌가 필요해 포트원 관리자 콘솔에서 처리해 주세요.'];
    }
    if (!in_array($remote['status'] ?? '', ['PAID', 'VIRTUAL_ACCOUNT_ISSUED'], true)) {
        return ['ok' => false, 'error' => '취소할 수 있는 결제 상태가 아닙니다.'];
    }
    $r = portone_api('POST', '/payments/' . rawurlencode($paymentId) . '/cancel', ['reason' => $reason, 'storeId' => payment_config()['store_id']]);
    payment_log('admin_cancel', ['payment' => $paymentId, 'admin' => (int) $admin['id'], 'ok' => $r['ok']]);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => '결제사에서 취소하지 못했습니다. 잠시 후 다시 시도해 주세요.'];
    }
    payment_sync($paymentId, 'admin_cancel');
    return ['ok' => true];
}

/** 화면 표시용 은행 이름(포트원 은행 코드 → 한글, 모르는 코드는 그대로) */
function payment_bank_label(string $code): string
{
    return [
        'KOOKMIN' => 'KB국민은행', 'SHINHAN' => '신한은행', 'WOORI' => '우리은행', 'HANA' => '하나은행',
        'NONGHYUP' => 'NH농협은행', 'LOCAL_NONGHYUP' => '지역농축협', 'INDUSTRIAL' => 'IBK기업은행',
        'KAKAO' => '카카오뱅크', 'TOSS' => '토스뱅크', 'K_BANK' => '케이뱅크', 'SC_FIRST' => 'SC제일은행',
        'CITI' => '한국씨티은행', 'POST' => '우체국', 'SAEMAUL' => '새마을금고', 'SHINHYUP' => '신협',
        'SUHYUP' => 'Sh수협은행', 'BUSAN' => '부산은행', 'DAEGU' => 'iM뱅크', 'GWANGJU' => '광주은행',
        'JEONBUK' => '전북은행', 'KYONGNAM' => '경남은행', 'JEJU' => '제주은행', 'KOREA_DEVELOPMENT' => 'KDB산업은행',
    ][$code] ?? $code;
}

/** 화면 표시용 결제 수단 이름(raw.method 또는 준비 때 고른 수단) */
function payment_method_label(array $raw): string
{
    return match ($raw['method'] ?? '') {
        'PaymentMethodCard', 'CARD' => '신용카드',
        'PaymentMethodTransfer', 'TRANSFER' => '실시간 계좌이체',
        'PaymentMethodVirtualAccount', 'VIRTUAL_ACCOUNT' => '가상계좌',
        default => '',
    };
}
