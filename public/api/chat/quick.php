<?php
declare(strict_types=1);
/**
 * POST /api/chat/quick.php — 우측 하단 'AI 빠른 견적' 창(케이토목식 짧은 상담, 사용자 결정 2026-11-23 — 지금 AI 상담과 비교용)
 *   {action:'ask', sid, msg}  → {ok, sid, text, events}   (대화 저장까지 서버에서 — 페이지를 옮겨도 이어짐)
 *   {action:'new'}            → {ok, sid}                  (새 대화)
 *   {action:'to_estimate', sid} → {ok, moved, skipped, url} (창 안 목록 → 사이트 견적서, [견적 요청하기])
 *   {action:'history', sid}   → {ok, server, list:[{sid, at, first}]} (이전 대화내용 — 로그인 본인 빠른 창 대화 5개, 다른 탭·기기에서도)
 *   {action:'load', sid}      → {ok, sid, msgs}            (이전 대화 다시 열기 — 본인 대화만, 창 안 목록·지역도 되살림)
 * 담는 곳(A11, 사용자 결정 2026-11-24): 케이토목처럼 '창 안 목록'(대화마다 세션 'qc_list_<키>', app/cart.php cart_store_key)에만 담고,
 *   수량을 모르면 0(미정)으로 담아 묻는다. '견적서 만들어줘' 또는 [견적 요청하기] 때 사이트 견적서로 옮긴다(수량 0 품목은 빼고).
 *   {action:'list', sid}                     → {ok, sid, quote}  (견적 목록 탭 — 창 안 목록의 견적 표, 2026-11-25 After 시안)
 *   {action:'qty', sid, product_id, qty}     → {ok, sid, quote}  (목록에 있는 상품 수량 0~99999)
 *   {action:'remove', sid, product_id}       → {ok, sid, quote}  (목록에서 빼기)
 *   {action:'region', sid, region, via?}     → {ok, sid, quote}  (배송 지역 = 지역 키 또는 시·도, 경유지 = 지역 키, '' = 풀기)
 *   {action:'add', sid, product_id, qty}     → {ok, sid, quote}  (추천 제품 표의 [담기] — 판매 중 상품만, 수량 0~99999, 이미 있으면 그 수량으로 맞춤. 12-09)
 *   {action:'photo', sid, image, consent:true} → {ok, sid, asked, text, events, photo?(보관한 사진 주소 — 비교견적, 12-09)}
 *        견적서·자재 목록 사진(jpg·png 10MB, data URL/base64)을 OpenAI 로 품목만 읽어 그 글로 'ask' 와 같게 답한다(A10, 2026-11-24).
 *        손님 동의(consent === true — 화면은 안내를 보여 준 '사진 올리기' 창에서 사진을 고른 것을 동의로 보냄, 11-25) 없으면 받지 않음.
 *        사진은 저장·로그하지 않고 읽은 품목 글만 대화·상담 로그에 남는다.
 *        비교견적(FEATURE_AI_COMPARE_QUOTE, 마스터님 결정 2026-12-07~09)이 켜져 있으면 로그인 회원만 — CLOVA OCR(표 추출)+gpt-4o-mini 로
 *        품목·규격·수량·단가를 읽어 토목몰 회원가와 비교한 표(events compare_quote)를 돌려준다(목록에 담지 않음, app/compare_quote.php).
 *        견적서 단가의 부가세 포함 여부를 모르면 먼저 묻는다(events compare_vat_ask).
 *   {action:'compare_vat', sid, answer:'in'|'ex'} → {ok, sid, text, events}  (부가세 묻기 답 → 비교 표)
 *   {action:'cmp_add', sid, product_id, qty}       → {ok, sid, quote}         (비교 표·대안 창의 [+] — 창 안 목록에 담기)
 *
 * 인증: 기능 스위치(app/features.php FEATURE_AI_QUICK_CHAT) — 'staff' 면 관리자·직원만, 'off' 면 아무도(403).
 * 검증: msg 1~200자, sid 는 이 브라우저 세션이 발급받은 키만(rag_chat_key_allowed)·다른 회원 상담 쓰기 금지(rag_session_writable).
 * 상담 엔진·도구·가격 계산은 AI 상담(/chat.php)과 같고, 답변 방식만 짧게(rag_process style 'quick').
 * 상담 키는 'qc' 로 시작 — chat_logs 에서 빠른 견적 창 상담을 따로 볼 수 있게(비교용).
 */

require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require __DIR__ . '/../../../app/rag.php';
require __DIR__ . '/../../../app/quick_photo.php';
require __DIR__ . '/../../../app/compare_quote.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const QUICK_CHAT_MAX_LEN = 200;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only']);
    exit;
}
$user = current_user();
if (!ai_quick_chat_visible($user)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '사용할 수 없는 기능입니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/** 빠른 견적 창 상담 키 발급('qc' + 30자리) — 이 브라우저 세션에 허용 등록 */
function quick_chat_key_issue(): string
{
    $key = 'qc' . bin2hex(random_bytes(15));
    rag_chat_key_allow($key);
    return $key;
}

/**
 * 견적 표 품목에 케이토목 1분 자동견적처럼 상품 사진·상품목록(분류)·도면자료(규격 이미지) 연결을 붙인다 — 화면 표시용 읽기만(A11).
 * 가격·수량 값은 건드리지 않는다. 조회가 안 되면 그대로 돌려준다.
 */
function quick_chat_quote_media(array $events): array
{
    $ids = [];
    foreach ($events as $e) {
        if (($e['type'] ?? '') !== 'quote_draft') { continue; }
        foreach ((array) ($e['items'] ?? []) as $it) { $ids[] = (int) ($it['product_id'] ?? 0); }
    }
    $ids = array_values(array_unique(array_filter($ids)));
    $pdo = $ids ? db() : null;
    if (!$pdo) {
        return $events;
    }
    $ph   = implode(',', array_fill(0, count($ids), '?'));
    $cols = $pdo->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN);
    $sel  = ['id', 'category_id', 'image_url', 'spec'];
    foreach (['image_thumb_url', 'image_spec_url'] as $c) { if (in_array($c, $cols, true)) { $sel[] = $c; } }
    $st = $pdo->prepare('SELECT ' . implode(', ', $sel) . " FROM products WHERE id IN ({$ph})");
    $st->execute($ids);
    $media = [];
    foreach ($st->fetchAll() as $r) {
        $media[(int) $r['id']] = [
            'image'       => quick_chat_big_image($img = (string) (($r['image_url'] ?? '') ?: ($r['image_thumb_url'] ?? ''))),   // 케이토목처럼 큰 사진: 상세, 없으면 썸네일(S18), 40×40 → 450×450
            'image_small' => $img,   // 큰 사진이 없으면 화면이 이 주소로 되돌림
            'category_id' => (int) ($r['category_id'] ?? 0),
            'spec_image'  => (string) ($r['image_spec_url'] ?? ''),
            'unit'        => unit_display_label(parse_spec_field((string) ($r['spec'] ?? ''))['unit']),   // 견적 목록 '1,100원/개' 표시용
        ];
    }
    foreach ($events as &$e) {
        if (($e['type'] ?? '') !== 'quote_draft') { continue; }
        foreach ($e['items'] as &$it) {
            $it += $media[(int) ($it['product_id'] ?? 0)] ?? [];
        }
        unset($it);
    }
    unset($e);
    return $events;
}

/** '견적서 만들어줘' 류 짧은 말인지(창 안 목록 → 견적서). 다른 요청과 섞인 긴 말은 상담으로 */
function quick_chat_wants_estimate(string $msg): bool
{
    return mb_strlen($msg) <= 25
        && (bool) preg_match('/견적서\s*(를|좀)?\s*(만들|작성|뽑|내\s*줘|내주|발행|보내)|견적\s*요청\s*(해|할|하)/u', $msg);
}

/**
 * 창 안 목록 → 사이트 견적서. 같은 상품은 목록 수량으로 맞춤(cart_merge_quick_list), 수량 0 품목은 빼고 이름을 돌려준다.
 * @return array{moved:int, skipped:list<string>, empty:bool}
 */
function quick_chat_list_to_estimate(string $sid): array
{
    $listKey = 'qc_list_' . $sid;
    cart_store_key($listKey);
    $list = cart_session_read();
    cart_store_key('cart');
    $merged = cart_merge_quick_list(cart_session_read(), $list);
    if ($merged['moved']) {
        $qr = $_SESSION['qc_region_' . $sid] ?? null;   // 이 대화에서 고른 배송 지역·경유지 → 견적 요청 화면이 미리 고르게(공통 칸, 12-10 시·군·구까지)
        if (quote_region_valid($qr)) { $_SESSION['quote_region'] = $qr; }
        $qv = $_SESSION['qc_via_' . $sid] ?? null;
        if (is_string($qv) && quote_region_valid($qv) && str_contains($qv, ' ')) { $_SESSION['quote_via'] = $qv; } else { unset($_SESSION['quote_via']); }
        cart_session_write($merged['cart']);
    } elseif (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    cart_store_key($listKey);
    $skipped = [];
    if ($merged['skipped']) {
        foreach (cart_fetch_items(array_fill_keys($merged['skipped'], 0)) as $it) {
            $skipped[] = trim($it['name'] . ' ' . parse_spec_field((string) $it['spec'])['spec']);
        }
    }
    return ['moved' => count($merged['moved']), 'skipped' => $skipped, 'empty' => !$list];
}

/** 저장된 질문 글 → 창의 '나' 말풍선 글(사진은 '견적서 사진 — 읽은 품목') */
function quick_chat_user_text(string $content): string
{
    $c = trim($content);
    if (str_starts_with($c, CMP_PREFIX)) { return '견적서 사진 1장'; }
    return str_starts_with($c, QUICK_PHOTO_PREFIX) ? "견적서 사진 — 읽은 품목\n" . trim(substr($c, strlen(QUICK_PHOTO_PREFIX))) : $c;
}

/**
 * 이전 대화내용 목록 — 본인의 빠른 창 대화 최근 5개(지금 대화 제외). 질문이 없는 대화는 뺀다.
 * 회원 = user_id, 비회원($uid 0) = 이 기기 쿠키 토큰 해시(guest_hash, A12)
 * @return list<array{sid:string, at:int, first:string}>
 */
function quick_chat_history(int $uid, string $current, ?string $guestHash = null): array
{
    $own = $uid > 0 ? 'user_id = :own' : 'user_id IS NULL AND guest_hash = :own';
    $st = db()->prepare("SELECT session_key, updated_at, messages FROM ai_sessions
                          WHERE $own AND session_key LIKE 'qc%' AND session_key <> :cur
                          ORDER BY updated_at DESC LIMIT 10");
    $st->execute(['own' => $uid > 0 ? $uid : (string) $guestHash, 'cur' => $current]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $first = '';
        foreach ((array) json_decode((string) $r['messages'], true) as $m) {
            if (is_array($m) && ($m['role'] ?? '') === 'user' && is_string($m['content'] ?? null) && trim($m['content']) !== '') {
                $first = strtok(quick_chat_user_text($m['content']), "\n") ?: '';
                break;
            }
        }
        if ($first === '') { continue; }
        $ts = strtotime((string) $r['updated_at']);
        $out[] = ['sid' => (string) $r['session_key'], 'at' => $ts ? $ts * 1000 : 0, 'first' => mb_substr($first, 0, 60)];
        if (count($out) >= 5) { break; }
    }
    return $out;
}

/**
 * 이전 대화 다시 열기 — 본인 대화만(rag_load_owned_session — 비회원($uid 0)은 이 기기 쿠키 토큰으로 확인). 답마다 그때의 견적 표·추천 제품(chat_logs)을 붙이고,
 * 이 브라우저 세션에 창 안 목록·배송 지역이 없으면(다른 기기) 마지막 견적 표의 품목·지역으로 되살린다. 가격·수량 계산은 그대로.
 * @return list<array{role:string, text:string, img?:string, events:list<array>}>|null
 */
function quick_chat_load(string $sid, int $uid): ?array
{
    $messages = rag_load_owned_session($sid, $uid);
    if ($messages === null) { return null; }
    $turnEvents = rag_load_turn_events($sid, $uid, $messages);
    $msgs = [];
    $lastQuote = null;
    foreach ($messages as $i => $m) {
        $role = is_array($m) ? ($m['role'] ?? '') : '';
        $text = is_string($m['content'] ?? null) ? $m['content'] : '';
        if ($role === 'user') {
            if (trim($text) !== '') { $msgs[] = ['role' => 'user', 'text' => quick_chat_user_text($text), 'events' => []]; }
            continue;
        }
        if ($role !== 'assistant') { continue; }
        foreach ($turnEvents[$i] ?? [] as $e) {   // 보관한 견적서 사진(12-09) → 바로 앞 '나' 말풍선에 사진
            $pk = (string) ($e['key'] ?? '');
            if (($e['type'] ?? '') === 'photo_ref' && chat_photo_key_ok($pk, $sid) && is_file(chat_photo_path($pk)) && $msgs && $msgs[count($msgs) - 1]['role'] === 'user') {
                $msgs[count($msgs) - 1]['img'] = quick_photo_url($sid, $pk);
            }
        }
        $ev = array_values(array_filter($turnEvents[$i] ?? [], static fn($e) =>
            in_array($e['type'] ?? '', ['quote_draft', 'product_cards', 'estimate_moved', 'compare_quote', 'compare_vat_ask', 'weak_match'], true)));
        foreach ($ev as $e) { if (($e['type'] ?? '') === 'quote_draft') { $lastQuote = $e; } }
        if (trim($text) === '' && !$ev) { continue; }
        $msgs[] = ['role' => 'ai', 'text' => $text, 'events' => $ev];
    }
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    rag_chat_key_allow($sid);
    if (!isset($_SESSION['qc_list_' . $sid]) && $lastQuote) {
        $list = [];
        foreach ((array) ($lastQuote['items'] ?? []) as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            if ($pid > 0) { $list[$pid] = max(0, min(99999, (int) ($it['quantity'] ?? 0))); }
        }
        $_SESSION['qc_list_' . $sid] = $list;
    }
    $reg = (string) ($lastQuote['region'] ?? '');
    if (!isset($_SESSION['qc_region_' . $sid]) && quote_region_valid($reg)) { $_SESSION['qc_region_' . $sid] = $reg; }
    $rv = (string) ($lastQuote['via'] ?? '');
    if (!isset($_SESSION['qc_via_' . $sid]) && $rv !== '' && quote_region_valid($rv)) { $_SESSION['qc_via_' . $sid] = $rv; }
    session_write_close();
    foreach ($msgs as &$mm) {
        if ($mm['events']) {
            try { $mm['events'] = quick_chat_quote_media($mm['events']); } catch (Throwable $e) { error_log('quick chat media: ' . $e->getMessage()); }
        }
    }
    unset($mm);
    return $msgs;
}

/** 견적 목록 탭에 보낼 지금 창 안 목록의 견적 표(서버 계산 그대로 + 사진·단위) — cart_store_key 가 'qc_list_<키>' 인 상태에서 */
function quick_chat_list_quote(): array
{
    $q = quote_draft_current(quote_region_get());
    try {
        $q = quick_chat_quote_media([$q])[0];
    } catch (Throwable $e) {
        error_log('quick chat media: ' . $e->getMessage());
    }
    return $q;
}

/** 옮긴 결과 → 안내 글 */
function quick_chat_estimate_text(array $m): string
{
    if ($m['empty']) {
        return '아직 이 창에 담긴 제품이 없습니다. 자재·규격·수량을 먼저 알려 주세요.';
    }
    $skip = $m['skipped'] ? '수량이 정해지지 않아 옮기지 않은 품목: ' . implode(', ', $m['skipped']) . ' — 필요하신 수량을 알려 주세요.' : '';
    if ($m['moved'] === 0) {
        return "수량이 정해지지 않은 품목만 있어 견적서로 옮기지 못했습니다.\n" . $skip;
    }
    return "담아 두신 {$m['moved']}개 품목을 견적서로 옮겼습니다. [견적 요청하기]에서 현장 지역·연락처를 확인해 보내 주시면 담당자가 최종 견적을 드립니다."
        . ($skip !== '' ? "\n" . $skip : '');
}

/**
 * 비교견적 결과를 대화에 남기고 응답한다 — 표(compare_quote)는 창에 그대로, 상담 로그에는 너무 크면(events_json TEXT) 대안을 빼고 남긴다.
 * 가격은 읽기만(app/pricing.php effective_unit_price — 이 회원 등급).
 */
function quick_cmp_reply(string $sid, ?int $uid, string $userMsg, array $parsed, string $vatMode, string $vatBasis, ?string $photoKey = null): void
{
    $tier = price_tier() === 'customer' ? 'customer' : 'corporate';   // 로그인 회원만 오므로 guest 없음, internal 은 기업가
    $ev   = cmp_build($parsed, $vatMode, $tier, 'quick_match_find', 'cmp_find_candidates', 'cmp_price_of');
    $text = cmp_summary($ev, $vatBasis);
    $history   = rag_load_session($sid);
    $history[] = ['role' => 'user',      'content' => $userMsg];
    $history[] = ['role' => 'assistant', 'content' => $text];
    rag_save_session($sid, array_slice($history, -40));
    $logEv = $ev;
    if (strlen((string) json_encode($logEv, JSON_UNESCAPED_UNICODE)) > 60000) {
        foreach (['rows', 'miss'] as $k) { foreach ($logEv[$k] as &$r) { $r['alt_n'] = count($r['alts'] ?? []); $r['alts'] = []; } unset($r); }   // 대안 수는 점검 화면용으로 남김
    }
    rag_log_chat($sid, $userMsg, $text, quick_photo_ref_events([$logEv], $photoKey), '', $uid);
    echo json_encode(['ok' => true, 'sid' => $sid, 'asked' => $userMsg, 'text' => $text, 'events' => [$ev]] + quick_photo_url_field($sid, $photoKey), JSON_UNESCAPED_UNICODE);
}

/** 보관한 견적서 사진 키(12-09) → 상담 로그 이벤트에 붙임(이전 대화에서 사진을 찾는 표시, 사진 자체는 파일) */
function quick_photo_ref_events(array $events, ?string $photoKey): array
{
    if ($photoKey !== null) { $events[] = ['type' => 'photo_ref', 'key' => $photoKey]; }
    return $events;
}

/** 보관한 견적서 사진을 보는 주소(본인 확인은 /api/chat/photo.php) */
function quick_photo_url(string $sid, string $key): string
{
    return '/api/chat/photo.php?sid=' . rawurlencode($sid) . '&k=' . rawurlencode($key);
}

function quick_photo_url_field(string $sid, ?string $photoKey): array
{
    return $photoKey !== null ? ['photo' => quick_photo_url($sid, $photoKey)] : [];
}

$body   = json_decode((string) file_get_contents('php://input'), true);
$body   = is_array($body) ? $body : [];
$action = (string) ($body['action'] ?? '');

if ($action === 'new') {
    echo json_encode(['ok' => true, 'sid' => quick_chat_key_issue()]);
    exit;
}
// 이전 대화내용: 본인의 빠른 창 대화(상담 키 'qc…')만 — 회원은 계정, 비회원은 이 기기 쿠키 토큰(A12).
// 비회원인데 토큰·DB 칸이 없으면 server:false(창이 이 탭 기록을 씀 — 칸 반영 전과 같은 동작)
if ($action === 'history' || $action === 'load') {
    $uid = isset($user['id']) ? (int) $user['id'] : 0;
    $req = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($body['sid'] ?? '')) ?? '';
    $gh  = ($uid <= 0 && db()) ? chat_guest_hash() : null;
    if (($uid <= 0 && $gh === null) || !db()) {
        echo json_encode(['ok' => true, 'server' => false, 'list' => []]);
        exit;
    }
    if ($action === 'history') {
        echo json_encode(['ok' => true, 'server' => true, 'guest' => $uid <= 0, 'list' => quick_chat_history($uid, $req, $gh)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $loaded = str_starts_with($req, 'qc') ? quick_chat_load($req, $uid) : null;
    echo json_encode($loaded === null ? ['ok' => false, 'error' => '대화를 찾을 수 없습니다.'] : ['ok' => true, 'sid' => $req, 'msgs' => $loaded], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!in_array($action, ['ask', 'photo', 'compare_vat', 'cmp_add', 'to_estimate', 'list', 'qty', 'remove', 'region', 'add'], true)) {
    echo json_encode(['ok' => false, 'error' => '잘못된 요청입니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$uid = isset($user['id']) ? (int) $user['id'] : null;
$sid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($body['sid'] ?? '')) ?? '';
if (!str_starts_with($sid, 'qc') || !rag_chat_key_allowed($sid) || !rag_session_writable($sid, $uid)) {
    $sid = quick_chat_key_issue();   // 없거나 이 세션 것이 아니면 새 대화
}
cart_store_key('qc_list_' . $sid);   // 이 창의 담기·빼기·수량은 창 안 목록에만(사이트 견적서는 옮길 때만)

// 비회원은 견적 요청 불가(2026-12-02 사용자 결정) — 사이트 견적서로 옮기지 않는다(화면은 로그인 창, quick-chat.js)
$quickGuest = !$user;
if ($action === 'to_estimate' && $quickGuest) {
    echo json_encode(['ok' => false, 'sid' => $sid, 'login_required' => true, 'error' => '견적·주문은 로그인 후 이용 가능합니다'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'to_estimate') {
    $m = quick_chat_list_to_estimate($sid);
    echo json_encode($m['moved'] > 0
        ? ['ok' => true, 'sid' => $sid, 'moved' => $m['moved'], 'skipped' => $m['skipped'], 'url' => '/estimate.php']
        : ['ok' => false, 'sid' => $sid, 'error' => quick_chat_estimate_text($m)], JSON_UNESCAPED_UNICODE);
    exit;
}

// 견적 목록 탭(After 시안, 2026-11-25): 목록·수량·빼기·배송 지역 — 창 안 목록만 바꾸고 금액은 서버 계산 그대로(가격 값은 건드리지 않음)
if ($action === 'list') {
    echo json_encode(['ok' => true, 'sid' => $sid, 'quote' => quick_chat_list_quote()], JSON_UNESCAPED_UNICODE);
    exit;
}
// 추천 제품 표의 [담기](마스터님 요청 2026-12-09 — AI 가 바로 담지 않고 고객이 고름): 판매 중 상품만 창 안 목록에. 가격 값은 보지도 바꾸지도 않음
if ($action === 'add') {
    $pid = (int) ($body['product_id'] ?? 0);
    $qty = (int) ($body['qty'] ?? 0);
    $st  = $pid > 0 && db() ? db()->prepare('SELECT id FROM products WHERE id = ? AND is_active = 1') : null;
    if ($st) { $st->execute([$pid]); }
    if (!ai_quick_pick_table_enabled() || !$st || !$st->fetchColumn() || $qty < 0 || $qty > 99999) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '지금은 담을 수 없는 제품입니다.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $list = cart_session_read();
    $list[$pid] = $qty > 0 ? $qty : ($list[$pid] ?? 0);   // 이미 담긴 제품은 더하지 않고 그 수량으로(수량 미정이면 그대로)
    cart_session_write($list);
    echo json_encode(['ok' => true, 'sid' => $sid, 'quote' => quick_chat_list_quote()], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($action === 'qty' || $action === 'remove') {
    $pid = (int) ($body['product_id'] ?? 0);
    $qty = $action === 'qty' ? (int) ($body['qty'] ?? -1) : null;
    if ($action === 'qty' && ($qty < 0 || $qty > 99999)) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '수량은 0~99,999 사이로 적어 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $list = cart_quick_list_edit(cart_session_read(), $pid, $qty);
    if ($list === null) {
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '견적 목록에 없는 제품입니다.', 'quote' => quick_chat_list_quote()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    cart_session_write($list);
    echo json_encode(['ok' => true, 'sid' => $sid, 'quote' => quick_chat_list_quote()], JSON_UNESCAPED_UNICODE);
    exit;
}
// 배송 지역(도착지)·경유지(12-10 시안 QuickListFreightAfter): 지역 키('경기 수원') 또는 시·도, '' = 풀기. via 가 없으면 경유지는 그대로
if ($action === 'region') {
    $region = (string) ($body['region'] ?? '');
    $hasVia = array_key_exists('via', $body);
    $via    = (string) ($body['via'] ?? '');
    if (($region !== '' && !quote_region_valid($region)) || ($via !== '' && !(quote_region_valid($via) && str_contains($via, ' ')))) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '배송 지역을 목록에서 골라 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    if ($region === '') { unset($_SESSION[quote_region_key()]); } else { $_SESSION[quote_region_key()] = $region; }
    if ($hasVia) {
        if ($via === '') { unset($_SESSION[quote_via_key()]); } else { $_SESSION[quote_via_key()] = $via; }
    }
    session_write_close();
    echo json_encode(['ok' => true, 'sid' => $sid, 'quote' => quick_chat_list_quote()], JSON_UNESCAPED_UNICODE);
    exit;
}

// 비교견적(마스터님 결정 2026-12-07~09): 로그인 회원만 — 비회원은 화면에서 '회원 전용 기능입니다' 창, 서버도 막는다
$compareOn = ai_quick_photo_enabled() && ai_compare_quote_enabled();
if ($compareOn && in_array($action, ['photo', 'compare_vat', 'cmp_add'], true) && $quickGuest) {
    echo json_encode(['ok' => false, 'sid' => $sid, 'login_required' => true, 'error' => '회원 전용 기능입니다. 회원가입이나 로그인을 해주세요.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!$compareOn && in_array($action, ['compare_vat', 'cmp_add'], true)) {
    echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '사진 비교견적은 지금 사용할 수 없습니다.'], JSON_UNESCAPED_UNICODE);
    exit;
}
// 비교 표·대안 창의 [+]: 판매 중 상품만, 견적서 수량(올림)으로 창 안 목록에 담는다(이미 있으면 그 수량으로, 수량 모르면 0 = 미정)
if ($action === 'cmp_add') {
    $pid = (int) ($body['product_id'] ?? 0);
    $qty = max(0, min(99999, (int) ceil((float) ($body['qty'] ?? 0))));
    if ($pid <= 0 || !cart_fetch_items([$pid => 1])) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '지금은 담을 수 없는 상품입니다.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $list = cart_session_read();
    $list[$pid] = $qty > 0 ? $qty : ($list[$pid] ?? 0);
    cart_session_write($list);
    echo json_encode(['ok' => true, 'sid' => $sid, 'quote' => quick_chat_list_quote()], JSON_UNESCAPED_UNICODE);
    exit;
}
// 부가세 묻기 답: 이 대화에 남겨 둔 읽은 품목(세션 — 사진·OCR 글은 없음)으로 비교 표
if ($action === 'compare_vat') {
    $ans = (string) ($body['answer'] ?? '');
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    $parsed = $_SESSION['qc_cmp_' . $sid] ?? null;
    unset($_SESSION['qc_cmp_' . $sid]);
    session_write_close();
    if (!in_array($ans, ['in', 'ex'], true) || !is_array($parsed)) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '비교할 견적서를 찾지 못했습니다. 사진을 다시 올려 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    set_time_limit(60);
    quick_cmp_reply($sid, $uid, $ans === 'in' ? '네, 부가세 포함 금액이에요' : '아니요, 부가세 별도 금액이에요', $parsed, $ans, 'answer');
    exit;
}
// 견적서 사진 → CLOVA OCR(표 추출) → gpt-4o-mini 1회 → 부가세 판단 → 비교 표(또는 부가세 묻기). OCR 글은 이 요청 메모리에서만,
// 사진은 품목을 읽으면 표 부분만 작게 보관(회원, 12-09 — app/chat_photo.php)
if ($action === 'photo' && $compareOn) {
    $img = quick_photo_decode((string) ($body['image'] ?? ''));
    unset($body);
    if (!$img['ok']) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => $img['error']], JSON_UNESCAPED_UNICODE);
        exit;
    }
    set_time_limit(150);
    $readFail = '사진을 읽지 못했습니다. 잠시 뒤 다시 올려 주세요.';
    $fail = null;
    $raw  = cmp_clova_read($img['bytes'], $img['mime'], $fail);
    $photoBytes = $raw === null ? '' : $img['bytes'];   // 표 부분 보관용(12-09) — 품목을 읽은 경우만 저장
    unset($img);
    $ocr  = $raw === null ? null : cmp_clova_text($raw);
    $photoBox = $raw === null ? null : chat_photo_table_box($raw);
    $photoMask = $raw === null ? [] : chat_photo_mask_boxes($raw);
    unset($raw);
    $json = null;
    if ($ocr !== null && trim($ocr['text']) !== '') {
        $json = cmp_llm_items($ocr, $fail);
    } elseif ($ocr !== null) {
        $fail = null;   // 글이 없는 사진 — 오류 아님
    }
    $parsed = $json === null ? null : cmp_parse($json);
    if ($parsed !== null) {   // 견적서에 없는 부가세 문구·합계(AI 가 지어내거나 계산한 값)는 버림 — ×1.1 계산·묻기로
        $parsed = cmp_keep_seen($parsed, $ocr['text'] . "\n" . implode("\n", $ocr['tables']));
    }
    unset($ocr);
    if ($parsed === null) {
        $msg = $fail ? $readFail : '견적서에서 품목을 찾지 못했습니다. 품목이 잘 보이게 다시 찍어 올려 주세요.';
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => $msg], JSON_UNESCAPED_UNICODE);
        if ($fail) {   // 원인은 로그 파일에만(사진·읽은 글은 남기지 않음)
            $pf = rag_fail($fail[0], '비교견적 사진 읽기 — ' . $fail[1], false, $fail[2]);
            $pf['error'] = $readFail;
            rag_log_fail($sid, '[비교견적 사진 올리기]', $pf, $uid);
        }
        exit;
    }
    if (!$parsed['items']) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '견적서에서 품목을 찾지 못했습니다. 품목이 잘 보이게 다시 찍어 올려 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $userMsg = cmp_user_text($parsed);
    $photoKey = ($uid ?? 0) > 0 ? chat_photo_save($photoBytes, $photoBox, $sid, null, $photoMask) : null;   // 로그인 회원만(비교견적은 회원 전용)
    unset($photoBytes);
    if (($uid ?? 0) > 0 && $photoKey === null) {   // 사진을 보관하지 못한 까닭은 실패 기록 파일에만(12-10 — 화면은 그대로 진행)
        rag_log_fail($sid, '[비교견적 사진 보관]', ['fail' => ['type' => 'photo_store', 'reason' => chat_photo_why(), 'at' => date('Y-m-d H:i:s')]], $uid);
    }
    $vat = cmp_vat_decide($parsed);
    if ($vat['mode'] === 'ask') {
        if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
        $_SESSION['qc_cmp_' . $sid] = $parsed;   // 읽은 품목만(사진·OCR 글 없음) — 답을 받으면 지움
        session_write_close();
        $text = '견적서에서 품목 ' . count($parsed['items']) . '개를 읽었습니다. 견적서 단가가 부가세가 포함된 금액인가요?';
        $ev   = ['type' => 'compare_vat_ask', 'options' => [['answer' => 'in', 'label' => '네, 부가세 포함 금액이에요'], ['answer' => 'ex', 'label' => '아니요, 부가세 별도 금액이에요']]];
        $history   = rag_load_session($sid);
        $history[] = ['role' => 'user',      'content' => $userMsg];
        $history[] = ['role' => 'assistant', 'content' => $text];
        rag_save_session($sid, array_slice($history, -40));
        rag_log_chat($sid, $userMsg, $text, quick_photo_ref_events([$ev], $photoKey), '', $uid);
        echo json_encode(['ok' => true, 'sid' => $sid, 'asked' => $userMsg, 'text' => $text, 'events' => [$ev]] + quick_photo_url_field($sid, $photoKey), JSON_UNESCAPED_UNICODE);
        exit;
    }
    quick_cmp_reply($sid, $uid, $userMsg, $parsed, $vat['mode'] === 'none' ? 'ex' : $vat['mode'], $vat['basis'], $photoKey);
    exit;
}

if ($action === 'photo') {
    // 견적서 사진 → 품목 글(사진은 이 요청 메모리에서만 쓰고 버림 — 저장·로그 없음)
    if (!ai_quick_photo_enabled()) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '사진 첨부는 지금 사용할 수 없습니다.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (($body['consent'] ?? null) !== true) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '안내를 확인하고 동의에 체크해 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $img = quick_photo_decode((string) ($body['image'] ?? ''));
    unset($body);
    if (!$img['ok']) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => $img['error']], JSON_UNESCAPED_UNICODE);
        exit;
    }
    set_time_limit(150);
    $photoFail = null;
    $read = quick_photo_read($img['bytes'], $img['mime'], $photoFail);
    unset($img);
    if ($read === null) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '사진을 읽지 못했습니다. 잠시 뒤 다시 올려 주세요.'], JSON_UNESCAPED_UNICODE);
        if ($photoFail) {   // 원인은 로그 파일에만(사진·읽은 글은 남기지 않음)
            $pf = rag_fail($photoFail[0], '견적서 사진 읽기 — ' . $photoFail[1], false, $photoFail[2]);
            $pf['error'] = '사진을 읽지 못했습니다. 잠시 뒤 다시 올려 주세요.';
            rag_log_fail($sid, '[견적서 사진 올리기]', $pf, $uid);
        }
        exit;
    }
    $items = quick_photo_items_text($read);
    if (!$items['ok']) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => $items['error']], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $userMsg    = $items['text'];
    $photoItems = $items['items'];
} else {
    $userMsg = trim((string) ($body['msg'] ?? ''));
    if ($userMsg === '' || mb_strlen($userMsg) > QUICK_CHAT_MAX_LEN) {
        echo json_encode(['ok' => false, 'sid' => $sid, 'error' => '질문은 1~' . QUICK_CHAT_MAX_LEN . '자로 적어 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    set_time_limit(90);
}

$history  = rag_load_session($sid);

// 견적서 사진 — 케이토목처럼 읽은 품목을 바로 목록에 담는다(GPT 없이: 품명+규격이 같은 상품, 사진 수량, 못 찾은 줄은 '확인 필요')
if ($action === 'photo') {
    $pm   = quick_photo_match($photoItems, 'quick_match_find');
    $list = cart_session_read();
    foreach ($pm['add'] as $pid => $q) {
        $list[$pid] = $q > 0 ? $q : ($list[$pid] ?? 0);   // 이미 담긴 상품은 사진 수량으로 맞춤(수량 모름이면 그대로)
    }
    if ($pm['add']) { cart_session_write($list); }
    $region = quote_region_get();
    $text   = quick_photo_reply_text(count($photoItems), count($pm['add']), $pm['missing'], $region !== null);
    $events = $list ? [quote_draft_current($region)] : [];
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    $history[] = ['role' => 'user',      'content' => $userMsg];
    $history[] = ['role' => 'assistant', 'content' => $text];
    rag_save_session($sid, array_slice($history, -40));
    rag_log_chat($sid, $userMsg, $text, $events, '', $uid);
    try { $events = quick_chat_quote_media($events); } catch (Throwable $e) { error_log('quick chat media: ' . $e->getMessage()); }
    echo json_encode(['ok' => true, 'sid' => $sid, 'asked' => $userMsg, 'text' => $text, 'events' => $events], JSON_UNESCAPED_UNICODE);
    exit;
}

// '견적서 만들어줘' — 케이토목처럼 모아 둔 목록으로 견적서를 만든다(GPT 없이 바로: 사이트 견적서로 옮기고 견적 표·버튼)
if ($action === 'ask' && quick_chat_wants_estimate($userMsg)) {
    $m    = $quickGuest ? ['moved' => 0, 'skipped' => [], 'empty' => true] : quick_chat_list_to_estimate($sid);
    $text = $quickGuest ? '견적·주문은 로그인 후 이용 가능합니다. 로그인하시면 담아 두신 목록으로 견적을 요청하실 수 있습니다.' : quick_chat_estimate_text($m);
    $events = [];
    if (!$m['empty']) {
        $events[] = quote_draft_current(quote_region_get());   // 창 안 목록 기준 표(수량 미정 품목 포함)
        if ($m['moved'] > 0) {
            cart_store_key('cart');
            [$cnt, $tot] = cart_summary(cart_session_read());
            if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
            cart_store_key('qc_list_' . $sid);
            $events[] = ['type' => 'cart_update', 'count' => $cnt, 'total' => $tot];   // 화면의 견적서 표시 갱신
            $events[] = ['type' => 'estimate_moved', 'moved' => $m['moved'], 'url' => '/estimate.php'];
        }
    }
    $history[] = ['role' => 'user',      'content' => $userMsg];
    $history[] = ['role' => 'assistant', 'content' => $text];
    rag_save_session($sid, array_slice($history, -40));
    rag_log_chat($sid, $userMsg, $text, $events, '', $uid);
    try { $events = quick_chat_quote_media($events); } catch (Throwable $e) { error_log('quick chat media: ' . $e->getMessage()); }
    echo json_encode(['ok' => true, 'sid' => $sid, 'text' => $text, 'events' => $events], JSON_UNESCAPED_UNICODE);
    exit;
}

$messages = array_values(array_filter($history, static fn($m) =>
    !(is_array($m) && ($m['role'] ?? '') === 'assistant' && trim((string) ($m['content'] ?? '')) === '')));
if (count($messages) > 20) {
    $messages = array_slice($messages, -20);
}
$messages[] = ['role' => 'user', 'content' => $userMsg];

$result = rag_process($messages, $sid, 'quick');
if (!($result['ok'] ?? false)) {
    // 고객에게는 rag_process 의 고객 문구만, 원인·상세는 로그 파일(app/logs/ai-fail.log)에만(사용자 요청 2026-11-30)
    echo json_encode(['ok' => false, 'sid' => $sid, 'error' => $result['error'] ?? rag_customer_error_text(consult_cta_visible($user))], JSON_UNESCAPED_UNICODE);
    rag_log_fail($sid, $userMsg, $result, $uid);
    exit;
}

// 대화 저장(창은 페이지마다 다시 열리므로 서버에 남김) + 상담 로그 — /chat.php 와 같은 표
$history[] = ['role' => 'user',      'content' => $userMsg];
$history[] = ['role' => 'assistant', 'content' => (string) ($result['text'] ?? '')];
if (count($history) > 40) {
    $history = array_slice($history, -40);
}
rag_save_session($sid, $history);
rag_log_chat($sid, $userMsg, (string) ($result['text'] ?? ''), $result['events'] ?? [], (string) ($result['category'] ?? ''), $uid);

// 창에 쓰는 이벤트만(견적 표·추천 제품 이름). 담기는 창 안 목록이라 사이트 견적서 갱신(cart_update)은 보내지 않음
$events = array_values(array_filter($result['events'] ?? [], static fn($e) =>
    in_array($e['type'] ?? '', ['quote_draft', 'product_cards', 'weak_match'], true)));
try {
    $events = quick_chat_quote_media($events);
} catch (Throwable $e) {
    error_log('quick chat media: ' . $e->getMessage());   // 사진·연결이 없어도 견적 표는 그대로
}
$out = ['ok' => true, 'sid' => $sid, 'text' => (string) ($result['text'] ?? ''), 'events' => $events];
if ($action === 'photo') {
    $out['asked'] = $userMsg;   // 창의 '나' 말풍선에 사진에서 읽은 품목을 보여 줌
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
