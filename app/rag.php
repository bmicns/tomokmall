<?php
declare(strict_types=1);
/**
 * RAG (Retrieval-Augmented Generation) 핸들러
 *
 * 함수 목록:
 *  rag_retrieve()              — MySQL FULLTEXT 상품 검색
 *  rag_build_context()         — 검색 결과 → Claude 컨텍스트 문자열
 *  rag_stream()                — Claude 스트리밍 (기존, Tool Use 없음)
 *  rag_stream_with_tools()     — Claude 스트리밍 + Tool Use 루프 (신규)
 *  rag_load_session()          — AI 대화 이력 DB 로드
 *  rag_save_session()          — AI 대화 이력 DB 저장
 *  rag_search_legal_documents() — 검증된 공식 법령 근거 검색(출처·조항·적용 조건 포함)
 *  rag_extract_legal_citations() — AI 답변의 [L번호] 표시 → 실제 인용한 근거만 추출
 *  rag_road_context()          — 차량 블록 시공 장소 판정(공공도로 차도/공공 보도 차량 출입부/사유지/불명확)
 *  rag_road_context_prompt()   — 판정별 별도 안내 구역(사내 80T 안내 문구는 그대로 두고 공식 기준을 맥락별로 분리)
 *  rag_drain_notice_keys()     — 배수관 설치 위치·관경 주의 상황 판정(옹벽 배수관 / 공공 도로 횡단배수관)
 *  rag_drain_notice_prompt()   — 그 상황에서만 붙는 주의 안내 구역(문구는 사용자 확정, 원문 확인한 법령·기준)
 *  rag_build_prompt()          — 상담 시스템 프롬프트·근거 묶음 생성(API 호출 없음, rag_process 가 사용)
 *  rag_traffic_context()       — 고객이 말한 통행 조건(보행자/승용차/대형차) — 그레이팅 하중 등급 검색 보완
 *  rag_traffic_info()          — 통행 조건 + 확실성(분명한 말 strong / 장소로 짐작 weak) + 마지막 말에 새로 말했는지
 *  rag_wants_alternative()     — '다른 제품'·'A 말고'·'다시 추천'·'제외해줘' 요청인지 — 직전 추천표 상품 제외 검색 보완
 *  rag_wants_cheaper()         — '좀 더 저렴한 제품' 요청인지 — 직전 표와 비교할 수 있을 때만 금액 기준(rag_cheaper_bound)
 *  rag_explicit_conditions()   — 고객이 분명히 말한 폭·제품 1개 길이·설치 총 길이(말하지 않은 조건은 만들지 않음)
 *  rag_apply_explicit()        — GPT 검색 입력의 칸 혼동(제품 길이↔설치 길이, 폭→spec_mm)·빠진 조건을 고객 말로 바로잡기
 *  rag_prepare_search_input()  — search_products 입력 준비(통행·조건 유지·제외·더 저렴한·직전 표 재확인) — 바꾼 내용은 도구 기록(fills)
 */

require_once __DIR__ . '/ai_tools.php';
require_once __DIR__ . '/consult_catalog.php';
require_once __DIR__ . '/quick_match.php';
require_once __DIR__ . '/quick_first_question.php';   // 빠른 상담 첫 질문을 기존 상담과 같은 형식으로(2026-11-26)   // 빠른 견적 창: 고객이 말한 품명+규격 상품 바로 담기(A11)

/**
 * MySQL FULLTEXT 검색으로 관련 상품 최대 $limit개 반환
 */
function rag_retrieve(string $query, int $limit = 15): array
{
    // 키워드 추출: 특수문자 제거, 공백 분리
    $keywords = preg_split('/\s+/', preg_replace('/[^\w가-힣\s]/u', ' ', $query));
    $keywords = array_values(array_filter($keywords, fn($k) => mb_strlen($k) >= 2));

    if (empty($keywords)) {
        // 키워드 없으면 최신 상품 반환
        return db()->query("SELECT p.*, c.name AS category_name
            FROM products p JOIN categories c ON c.id = p.category_id
            WHERE p.is_active = 1 ORDER BY p.id DESC LIMIT {$limit}")->fetchAll();
    }

    // 1단계: FULLTEXT AND (모든 키워드 필수)
    $ftAnd = implode(' ', array_map(fn($k) => "+{$k}", $keywords));
    try {
        $stmt = db()->prepare(
            "SELECT p.*, c.name AS category_name,
                    MATCH(p.name, p.spec, p.description) AGAINST(:ft1 IN BOOLEAN MODE) AS score
             FROM products p
             JOIN categories c ON c.id = p.category_id
             WHERE p.is_active = 1
               AND MATCH(p.name, p.spec, p.description) AGAINST(:ft2 IN BOOLEAN MODE)
             ORDER BY score DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':ft1', $ftAnd, PDO::PARAM_STR);
        $stmt->bindValue(':ft2', $ftAnd, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
    } catch (\Throwable $e) {
        $rows = [];
    }

    // 2단계: FULLTEXT OR (키워드 하나라도 포함)
    if (empty($rows)) {
        $ftOr = implode(' ', $keywords);
        try {
            $stmt = db()->prepare(
                "SELECT p.*, c.name AS category_name,
                        MATCH(p.name, p.spec, p.description) AGAINST(:ft1 IN BOOLEAN MODE) AS score
                 FROM products p
                 JOIN categories c ON c.id = p.category_id
                 WHERE p.is_active = 1
                   AND MATCH(p.name, p.spec, p.description) AGAINST(:ft2 IN BOOLEAN MODE)
                 ORDER BY score DESC
                 LIMIT :lim"
            );
            $stmt->bindValue(':ft1', $ftOr, PDO::PARAM_STR);
            $stmt->bindValue(':ft2', $ftOr, PDO::PARAM_STR);
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll();
        } catch (\Throwable $e) {
            $rows = [];
        }
    }

    // LIKE 폴백 제거: 관련도 낮은 결과 방지 — 검색 실패 시 빈 배열 반환

    return $rows;
}

/**
 * 상품 목록을 Claude 컨텍스트 문자열로 변환
 */
function rag_build_context(array $products): string
{
    if (empty($products)) {
        return '현재 데이터베이스에 관련 상품이 없습니다.';
    }

    $lines = ["[참조 가능한 상품 목록 - {$products[0]['category_name']} 등 " . count($products) . "개]"];

    foreach ($products as $i => $p) {
        $line = sprintf(
            "%d. [%s] %s | 규격: %s | 가격: %s원",
            $i + 1,
            $p['category_name'],
            $p['name'],
            $p['spec'] ?: '–',
            number_format((int) $p['price_b2c'])
        );
        if ($p['description']) {
            $line .= " | 설명: " . mb_substr($p['description'], 0, 80);
        }
        $lines[] = $line;
    }

    return implode("\n", $lines);
}

/**
 * OpenAI API 호출 (스트리밍, Tool Use 없음 — 폴백용)
 */
function rag_stream(array $messages, string $context): void
{
    global $config;
    $apiKey = $config['openai']['api_key'] ?? '';
    $model  = $config['openai']['model']   ?? 'gpt-4o-mini';
    if (!$apiKey) {
        echo "data: " . json_encode(['type' => 'error', 'message' => 'API 키가 설정되지 않았습니다.']) . "\n\n";
        return;
    }

    $system = "당신은 비엠아이 건설자재 전문 상담사입니다.\n고객이 자재를 찾을 때 설치 조건을 파악해 최적 상품을 추천합니다.\n반드시 한국어로 답변하세요.\n\n{$context}";
    $oaiMessages = array_merge(
        [['role' => 'system', 'content' => $system]],
        $messages
    );

    $body = json_encode(['model' => $model, 'stream' => true, 'messages' => $oaiMessages]);
    $ch = curl_init('https://api.openai.com/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_WRITEFUNCTION  => function ($curl, $data) {
            foreach (explode("\n", $data) as $line) {
                $line = trim($line);
                if ($line === 'data: [DONE]') { echo "data: " . json_encode(['type' => 'done']) . "\n\n"; ob_flush(); flush(); continue; }
                if (!str_starts_with($line, 'data: ')) continue;
                $json = json_decode(substr($line, 6), true);
                $text = $json['choices'][0]['delta']['content'] ?? '';
                if ($text !== '') { echo "data: " . json_encode(['type' => 'text', 'text' => $text]) . "\n\n"; ob_flush(); flush(); }
            }
            return strlen($data);
        },
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_TIMEOUT        => 60,
    ]);
    curl_exec($ch);
    if (curl_errno($ch)) { echo "data: " . json_encode(['type' => 'error', 'message' => curl_error($ch)]) . "\n\n"; ob_flush(); flush(); }
    curl_close($ch);
}

require_once __DIR__ . '/chat_guest.php';   // 비회원 상담 이전 기록(쿠키 토큰 + guest_hash, A12)
require_once __DIR__ . '/privacy.php';      // 견적 개인정보 1년 자동 정리(처리방침 제2조)

/**
 * 세션 저장/불러오기
 */
function rag_load_session(string $key): array
{
    $stmt = db()->prepare('SELECT messages FROM ai_sessions WHERE session_key = :key');
    $stmt->execute(['key' => $key]);
    $row = $stmt->fetch();
    return $row ? (json_decode($row['messages'], true) ?? []) : [];
}

/**
 * 본인의 상담만 불러오기 (이전 상담 복원용) — 회원은 user_id, 비회원($userId 0)은 이 기기 쿠키 토큰의 해시(guest_hash)로 확인
 * 반환: messages 배열, 없거나 본인 것이 아니면 null
 */
function rag_load_owned_session(string $key, int $userId): ?array
{
    $pdo = db();
    if (!$pdo || $key === '') {
        return null;
    }
    if ($userId > 0) {
        $stmt = $pdo->prepare('SELECT messages FROM ai_sessions WHERE session_key = :key AND user_id = :uid');
        $stmt->execute(['key' => $key, 'uid' => $userId]);
    } else {
        $gh = chat_guest_hash();
        if ($gh === null) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT messages FROM ai_sessions WHERE session_key = :key AND user_id IS NULL AND guest_hash = :gh');
        $stmt->execute(['key' => $key, 'gh' => $gh]);
    }
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $messages = json_decode((string) $row['messages'], true);
    return is_array($messages) ? $messages : [];
}

/**
 * 상담 키 — 상담 1건마다 새로 발급 (PHP 세션 ID와 분리해 '새 상담'이 별도 이력으로 남도록)
 * 이 브라우저 세션에서 발급·복원한 키만 대화 요청·저장에 사용할 수 있다.
 */
function rag_chat_key_issue(): string
{
    $key = bin2hex(random_bytes(16));
    rag_chat_key_allow($key);
    return $key;
}

function rag_chat_key_allow(string $key): void
{
    $keys   = array_values(array_diff($_SESSION['chat_keys'] ?? [], [$key]));
    $keys[] = $key;
    $_SESSION['chat_keys'] = array_slice($keys, -30);
}

function rag_chat_key_allowed(string $key): bool
{
    if ($key === '') {
        return false;
    }
    // 배포 전 열어 둔 화면(세션 ID를 키로 쓰던 방식)도 계속 동작
    return in_array($key, $_SESSION['chat_keys'] ?? [], true) || $key === session_id();
}

/**
 * 상담 쓰기 권한 — 새 상담, 비로그인(user_id NULL) 상담, 본인 상담만 허용
 * (다른 회원 소유 상담에 이어 쓰거나 저장하지 못하게)
 * 비회원 상담에 이 기기 표시(guest_hash)가 있으면 같은 기기(또는 그 기록을 옮겨 받을 회원)만 — 남의 비회원 상담에 끼어들지 못하게
 */
function rag_session_writable(string $key, ?int $userId): bool
{
    $pdo = db();
    if (!$pdo) {
        return true; // DB 없으면 저장 자체가 불가 — 기존 동작에 맡김
    }
    $ready = chat_guest_ready();
    $stmt = $pdo->prepare('SELECT user_id' . ($ready ? ', guest_hash' : '') . ' FROM ai_sessions WHERE session_key = :key');
    $stmt->execute(['key' => $key]);
    $row = $stmt->fetch();
    if (!$row) {
        return true;
    }
    if ($row['user_id'] === null) {
        $owner = $ready ? ($row['guest_hash'] ?? null) : null;
        return $owner === null || hash_equals((string) $owner, (string) chat_guest_hash());
    }
    return $userId !== null && (int) $row['user_id'] === $userId;
}

/**
 * 이전 상담 복원용 — chat_logs.events_json(상품 추천표·견적 카드)을 대화의 AI 답변 위치에 맞춰 반환
 * ai_sessions.messages 의 사용자 질문과 chat_logs 행(같은 상담 키)을 뒤에서부터 짝지음
 * (저장 시 앞부분이 잘리는 40개 제한·저장 실패 턴이 있어도 최근 대화 기준으로 정확히 맞추기 위해).
 * 짝이 없는 질문(로그 도입 전·로그 실패)은 이벤트 없이 텍스트만 복원. 로그 한 행은 한 번만 사용.
 *
 * @return array<int, list<array>>  [messages 의 assistant 인덱스 => events]
 */
function rag_load_turn_events(string $key, int $userId, array $messages): array
{
    $pdo = db();
    if (!$pdo || $key === '') {
        return [];
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT user_msg, events_json FROM chat_logs
              WHERE session_key = :key AND (user_id = :uid OR user_id IS NULL)
              ORDER BY id'
        );
        $stmt->execute(['key' => $key, 'uid' => $userId]);
        $logs = $stmt->fetchAll();
    } catch (\Throwable $e) {
        return []; // chat_logs 없음 등 — 텍스트만 복원
    }
    return rag_pair_turn_events($messages, $logs);
}

/**
 * 대화(messages)와 로그 행(user_msg, events_json)을 뒤에서부터 짝지어 AI 답변 인덱스별 이벤트 반환 (DB 불필요)
 *
 * @param  list<array{user_msg:string, events_json:?string}> $logs  id 오름차순
 * @return array<int, list<array>>
 */
function rag_pair_turn_events(array $messages, array $logs): array
{
    $result = [];
    $k      = count($logs) - 1;
    for ($i = count($messages) - 1; $i >= 0 && $k >= 0; $i--) {
        $m = $messages[$i];
        if (!is_array($m) || ($m['role'] ?? '') !== 'user' || !is_string($m['content'] ?? null)) {
            continue;
        }
        // chat.php 질문 엔드포인트와 같은 방식으로 자른 질문(최대 1000자)으로 비교
        $q = trim(mb_substr(trim($m['content']), 0, 1000));
        for ($x = $k; $x >= 0; $x--) {
            if ((string) $logs[$x]['user_msg'] !== $q) {
                continue;
            }
            $k      = $x - 1;
            $events = json_decode((string) ($logs[$x]['events_json'] ?? ''), true);
            $next   = $messages[$i + 1] ?? null;
            if (is_array($events) && $events && is_array($next) && ($next['role'] ?? '') === 'assistant') {
                $result[$i + 1] = array_values(array_filter($events, 'is_array'));
            }
            break;
        }
    }
    return $result;
}

/**
 * 이전 상담 복원용 현재 판매가 일괄 조회 — 견적서와 같은 규칙(cart_fetch_items: price_b2c, 판매 중 상품만)
 *
 * @param  list<int> $ids
 * @return array<int, array{price:int, spec:string, member?:int}>|null  [상품ID => 현재가·규격·회원 표시 단가], 조회 실패 시 null
 *         member: 로그인 등급의 표시 단가(app/cart.php display_unit_price) — 추천표 화면용(회원은 할인가)
 */
function rag_current_product_prices(array $ids): ?array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
    if (!$ids) {
        return [];
    }
    try {
        if (!db()) {
            return null;
        }
        $items = cart_fetch_items(array_fill_keys($ids, 1));
    } catch (\Throwable $e) {
        error_log('[chat] 이전 상담 현재가 조회 실패: ' . get_class($e));
        return null;
    }
    $member = display_price_map(array_column($items, 'product_id'));
    $map = [];
    foreach ($items as $it) {
        $pid = (int) $it['product_id'];
        $map[$pid] = ['price' => (int) $it['unit_price'], 'spec' => (string) ($it['spec'] ?? '')];
        if (isset($member[$pid])) { $map[$pid]['member'] = $member[$pid]['price']; }
    }
    return $map;
}

/** 복원 이벤트(상품 추천표)에 나온 상품 ID 목록 */
function rag_event_product_ids(array $eventsByMsg): array
{
    $ids = [];
    foreach ($eventsByMsg as $events) {
        foreach ((array) $events as $ev) {
            if (is_array($ev) && ($ev['type'] ?? '') === 'product_cards' && is_array($ev['products'] ?? null)) {
                foreach ($ev['products'] as $p) {
                    if (is_array($p) && (int) ($p['id'] ?? 0) > 0) {
                        $ids[] = (int) $p['id'];
                    }
                }
            }
        }
    }
    return array_values(array_unique($ids));
}

/**
 * 복원 화면용 사본에 현재 판매가·판매 상태 반영 (DB 불필요 — chat_logs 원본은 변경하지 않음)
 * 상품명·규격·이미지·추천 근거·권장 수량은 상담 당시 값 유지, 가격(price_b2c)과 price_state만 바꾼다.
 *   ok       현재 판매가
 *   inquiry  현재가 0원(가격 문의)
 *   stopped  판매 중지·삭제(현재 판매 상품에 없음)
 *   changed  현재 규격이 상담 당시와 달라 다른 상품일 수 있음 → 담기 막음
 *   unknown  현재가 조회 실패 → 상담 당시 가격을 현재가처럼 보이지 않게 가격 숨김
 *
 * @param array<int, list<array>>                          $eventsByMsg
 * @param array<int, array{price:int, spec:string}>|null   $current  rag_current_product_prices() 결과
 */
function rag_apply_current_prices(array $eventsByMsg, ?array $current): array
{
    $norm = static fn($s): string => (string) preg_replace('/\s+/u', ' ', trim((string) $s));
    foreach ($eventsByMsg as $mi => $events) {
        foreach ((array) $events as $ei => $ev) {
            if (!is_array($ev) || ($ev['type'] ?? '') !== 'product_cards' || !is_array($ev['products'] ?? null)) {
                continue;
            }
            foreach ($ev['products'] as $pi => $p) {
                if (!is_array($p)) {
                    continue;
                }
                $id  = (int) ($p['id'] ?? 0);
                $cur = $current[$id] ?? null;
                if ($current === null) {
                    [$state, $price] = ['unknown', null];
                } elseif ($cur === null) {
                    [$state, $price] = ['stopped', null];
                } elseif ($norm($cur['spec']) !== $norm($p['spec'] ?? '')) {
                    [$state, $price] = ['changed', null];
                } elseif ($cur['price'] <= 0) {
                    [$state, $price] = ['inquiry', 0];
                } else {
                    [$state, $price] = ['ok', $cur['price']];
                }
                $eventsByMsg[$mi][$ei]['products'][$pi]['price_b2c']   = $price;
                $eventsByMsg[$mi][$ei]['products'][$pi]['price_state'] = $state;
                // 화면 표시 단가(회원은 할인가): 현재 기준으로 다시 — 상담 당시 값·다른 등급 값이 남지 않게
                unset($eventsByMsg[$mi][$ei]['products'][$pi]['price_member']);
                if ($state === 'ok' && isset($cur['member'])) {
                    $eventsByMsg[$mi][$ei]['products'][$pi]['price_member'] = (int) $cur['member'];
                }
            }
            // 예상 자재비는 상담 당시 판매가 × 권장 수량 → 현재가로 다시 계산(금액을 보이지 않는 상태면 지움)하고 최저 표시도 다시
            if (array_filter($ev['products'], static fn($p) => is_array($p) && array_key_exists('est_cost', $p))) {
                $cards = $eventsByMsg[$mi][$ei]['products'];
                foreach ($cards as &$c) {
                    if (!is_array($c) || !array_key_exists('est_cost', $c)) { continue; }
                    unset($c['cost_lowest'], $c['cost_diff']);
                    $q = (int) ($c['suggested_qty'] ?? 0);
                    $c['est_cost'] = ($c['price_state'] === 'ok' && $q > 0) ? $q * (int) ($c['price_member'] ?? $c['price_b2c']) : null;   // 로그인 등급 단가 기준
                }
                unset($c);
                $eventsByMsg[$mi][$ei]['products'] = ai_cost_summary($cards)[0];
            }
        }
    }
    return $eventsByMsg;
}

function rag_save_session(string $key, array $messages): void
{
    // 로그인 상태이면 user_id 자동 연결 (GAP-V2-02 해소)
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $userId = null;
    $sessionUser = $_SESSION['user'] ?? null;
    if (is_array($sessionUser) && isset($sessionUser['id'])) {
        $userId = (int) $sessionUser['id'];
    }

    $json = json_encode($messages, JSON_UNESCAPED_UNICODE);
    // 비회원: 이 기기 표시(쿠키 토큰 해시)를 함께 저장 — 브라우저를 닫았다 와도 이전 상담을 찾게(A12). 칸이 없으면 지금처럼.
    if (chat_guest_ready()) {
        $gh = $userId === null ? chat_guest_hash(true) : null;
        // guest_hash 를 먼저 정함(MySQL 은 왼쪽부터 적용): 회원 것이 되면 NULL, 비회원이면 처음 표시 유지
        $stmt = db()->prepare(
            'INSERT INTO ai_sessions (session_key, user_id, guest_hash, messages)
                  VALUES (:key, :uid, :gh, :msg)
             ON DUPLICATE KEY UPDATE
                  guest_hash = IF(COALESCE(user_id, :uid_gh) IS NULL, COALESCE(guest_hash, :gh_upd), NULL),
                  user_id    = COALESCE(user_id, :uid_upd),
                  messages   = :msg_upd,
                  updated_at = NOW()'
        );
        $stmt->execute([
            'key' => $key, 'uid' => $userId, 'gh' => $gh, 'msg' => $json,
            'uid_gh' => $userId, 'gh_upd' => $gh, 'uid_upd' => $userId, 'msg_upd' => $json,
        ]);
        chat_guest_purge();   // 보관 기간 지난 비회원 대화(30일)·상담 로그(1년) — 가끔, 일부씩
        privacy_estimate_purge();   // 1년 지난 견적 개인정보 — 가끔, 일부씩
        return;
    }
    // ON DUPLICATE KEY UPDATE: user_id 는 이미 설정된 값이 있으면 유지 (COALESCE — 기존 소유자 우선)
    // 익명(NULL) → 로그인 후 재상담 시에만 user_id 연결
    $stmt = db()->prepare(
        'INSERT INTO ai_sessions (session_key, user_id, messages)
              VALUES (:key, :uid, :msg)
         ON DUPLICATE KEY UPDATE
              user_id    = COALESCE(user_id, :uid_upd),
              messages   = :msg_upd,
              updated_at = NOW()'
    );
    $stmt->execute([
        'key'     => $key,
        'uid'     => $userId,
        'msg'     => $json,
        'uid_upd' => $userId,
        'msg_upd' => $json,
    ]);
}

/**
 * 대화 키워드 기반 카테고리 자동 감지 (Stage 2)
 * @return string category_key or ''
 */
function rag_detect_category(array $messages): string
{
    $text = '';
    foreach ($messages as $m) {
        if (($m['role'] ?? '') === 'user') {
            $text .= ($m['content'] ?? '') . ' ';
        }
    }
    $text = mb_strtolower($text);

    // '배수관 뚜껑'(2026-11-09 운영 상담: 식당 주방 배수관 뚜껑 → PE배수관 상담으로 분류) 처럼 배수 시설 위 덮개도 그레이팅 상담
    if (preg_match('/그레이팅|(측구|배수로|배수관|트렌치)\s*(뚜껑|덮개|커버)/u', $text)) return 'grating';
    if (preg_match(ai_install_runs_enabled() ? '/pe\s*배수관|우수관|하수관|배수관|pe\s*관|흄관|이중벽관|다중벽관|파형강관|유공관/u' : '/pe\s*배수관|우수관|하수관|배수관|pe\s*관/u', $text))   return 'pe_pipe';   // 흄관 등 관류도 관경·설치 길이로 묻는다(2026-11-26 — 흄관이 '기타 자재'로 빠져 길이를 묻지 않던 문제)
    if (preg_match('/맨홀|집수정|우물통/u', $text))                         return 'manhole';
    if (preg_match('/수로관|농수로|u\s*형|ㅠ\s*형/u', $text))               return 'culvert';
    if (preg_match('/보도블[록럭]|경계석|인터로킹|포장블[록럭]|보차도|인조화강블|점토블[록럭]|투수블[록럭]|잔디블[록럭]/u', $text)) return 'pavement';
    // '블록' 만 쓴 경우: 바닥 포장 문맥(깔기·마당·인도·차도·두께 등)이 있고 쌓는 블록(호안·옹벽·속빈·조적 등)이 아닐 때만 보도블록 상담
    if (rag_is_paving_block_text($text)) return 'pavement';
    if (rag_is_paving_place_text($text)) return 'pavement';

    return '';
}

/** '블록·블럭' 이 쌓는 용도(호안·옹벽·속빈·조적·축조·담장 등)를 가리키는지 (순수 함수) */
function rag_is_structural_block_text(string $text): bool
{
    return preg_match('/호안|옹벽|속빈|조적|축조|담장|벽체|화단\s*쌓|쌓[는아으기을]|쌓다/u', $text) === 1;
}

/** '블록·블럭' 이 바닥 포장용으로 쓰인 문맥인지 (순수 함수) — 포장 문맥 단서가 있고 쌓는 블록이 아닐 때만 true */
function rag_is_paving_block_text(string $text): bool
{
    if (preg_match('/블[록럭]/u', $text) !== 1 || rag_is_structural_block_text($text)) {
        return false;
    }
    return preg_match('/깔[고기아려면을]|깔다|포장|바닥|마당|주차|진입로|인도|보도|차도|도로|광장|공원|정원|산책로|길에|길을|두께|\d+\s*t\b|\d+\s*mm|㎡|m2|제곱미터|평\s|차가|차량|차를|물이\s*(잘\s*)?빠|물\s*빠짐|빗물|투수/u', $text) === 1;
}

/** '블록' 단어 없이 바닥 포장 자재를 묻는 초보 표현(예: '차가 가끔 지나가는 마당에는 어떤 자재가 적합해?') (순수 함수) */
function rag_is_paving_place_text(string $text): bool
{
    return preg_match('/마당|진입로|주차\s*공간|앞마당|뒷마당|정원\s*길|산책로/u', $text) === 1
        && preg_match('/깔[고기아려면을]|깔다|포장|바닥|자재|재료|차가|차량/u', $text) === 1
        && !rag_is_structural_block_text($text);
}

/**
 * '블록' 이라고만 해서 종류를 알 수 없을 때(포장 문맥·쌓는 블록 단서 모두 없음) 확인 질문 구역 (순수 함수).
 * 보도블록으로 가정하지 않고 바닥 포장용인지 쌓는 용도인지 먼저 묻게 한다. 해당 없으면 빈 문자열.
 */
function rag_block_kind_prompt(array $messages, string $categoryKey): string
{
    if ($categoryKey !== '') {
        return '';
    }
    $text = '';
    foreach ($messages as $m) {
        if (($m['role'] ?? '') === 'user') {
            $text .= ($m['content'] ?? '') . ' ';
        }
    }
    $text = mb_strtolower($text);
    if (preg_match('/블[록럭]/u', $text) !== 1 || rag_is_structural_block_text($text) || rag_is_paving_block_text($text)) {
        return '';
    }
    return "\n\n=== 블록 종류 확인 ===\n"
        . "- 고객이 '블록'이라고만 해서 종류를 알 수 없다. 보도블록으로 가정하지 말고 먼저 묻는다:\n"
        . "  '바닥에 까는 포장용(보도블록·인터로킹 등)인가요, 담장·옹벽·화단처럼 쌓는 용도인가요? 설치 장소도 알려 주세요.'";
}

/**
 * RAG 문서 DB 검색 — 사용자 메시지와 관련된 문서 반환
 */
function rag_search_documents(string $userMsg, string $categoryKey = '', int $limit = 2): array
{
    if (trim($userMsg) === '') return [];

    $keywords = preg_split('/\s+/', preg_replace('/[^\w가-힣\s]/u', ' ', $userMsg));
    $keywords = array_values(array_filter($keywords, fn($k) => mb_strlen($k) >= 2));
    if (empty($keywords)) return [];

    // ngram 파서 — 와일드카드 불필요, 단어 필수 매칭
    $ftQuery = implode(' ', array_map(fn($k) => "+{$k}", $keywords));

    try {
        $catCond = $categoryKey !== ''
            ? 'AND (category_key = :cat OR category_key IS NULL)'
            : '';
        // 출처 칸(source_type)이 있는 DB에서는 사내 문서만 — 법령·기준 문서는 rag_search_legal_documents()의 검증 필터로만 사용
        if (rag_documents_has_source_columns()) {
            $catCond .= " AND source_type = 'internal'";
        }
        $params = [':ft1' => $ftQuery, ':ft2' => $ftQuery];
        if ($categoryKey !== '') $params[':cat'] = $categoryKey;

        $stmt = db()->prepare(
            "SELECT id, title, content, category_key
             FROM rag_documents
             WHERE is_active = 1
               AND MATCH(title, content, tags) AGAINST(:ft1 IN BOOLEAN MODE)
               {$catCond}
             ORDER BY MATCH(title, content, tags) AGAINST(:ft2 IN BOOLEAN MODE) DESC
             LIMIT {$limit}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        // FULLTEXT 결과 없고 카테고리 있으면 카테고리 문서 폴백
        if (empty($rows) && $categoryKey !== '') {
            $stmt = db()->prepare(
                "SELECT id, title, content, category_key
                 FROM rag_documents
                 WHERE is_active = 1 AND category_key = :cat"
                 . (rag_documents_has_source_columns() ? " AND source_type = 'internal'" : '') . "
                 ORDER BY sort_order, id LIMIT {$limit}"
            );
            $stmt->execute([':cat' => $categoryKey]);
            $rows = $stmt->fetchAll();
        }

        return $rows;
    } catch (\Throwable $e) {
        return [];
    }
}

/** 상담에 쓸 수 있는 법령·기준 문서의 확인 수준 (상세 원문 검증 / 법제처 원문 조문 확인) */
const RAG_LEGAL_VERIFY_LEVELS = ['original_verified', 'api_text_verified'];

/** rag_documents 에 출처·검토 칸(마이그레이션 01)이 있는지. 운영처럼 칸이 없으면 법령 근거 기능은 꺼진다. */
function rag_documents_has_source_columns(): bool
{
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    try {
        db()->query('SELECT source_type, verify_level, review_status, legal_status FROM rag_documents LIMIT 0');
        $has = true;
    } catch (\Throwable $e) {
        $has = false;
    }
    return $has;
}

/**
 * 법령 근거 문서 점수 (순수 함수). 태그(쉼표 구분)가 고객 문장에 들어 있으면 +3, 카테고리 일치 +1(태그가 하나 이상 맞을 때만).
 */
function rag_legal_score(array $doc, string $text, string $categoryKey = ''): int
{
    $t = mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? '');
    $score = 0;
    foreach (explode(',', (string) ($doc['tags'] ?? '')) as $tag) {
        $tag = mb_strtolower(trim($tag));
        if (str_starts_with($tag, '@')) {
            continue; // '@scope:…' 는 적용 범위 표시(점수에 쓰지 않음)
        }
        if (mb_strlen($tag) >= 2 && mb_strpos($t, $tag) !== false) {
            $score += 3;
        }
    }
    if ($score > 0 && $categoryKey !== '' && ($doc['category_key'] ?? '') === $categoryKey) {
        $score += 1;
    }
    return $score;
}

/** 근거 문서의 적용 범위 표시(tags 의 '@scope:이름') 목록 (순수 함수) */
function rag_legal_doc_scopes(array $doc): array
{
    preg_match_all('/@scope:([a-z_]+)/', (string) ($doc['tags'] ?? ''), $m);
    return $m[1];
}

/**
 * 검증된 공식 법령·기준 근거 검색.
 * 조건: 활성 + source_type<>'internal' + 확인 수준(RAG_LEGAL_VERIFY_LEVELS) + 검토 완료 + 현행.
 * 적용 범위가 표시된 근거('@scope:public_road' 등)는 $scopes 에 그 범위가 있을 때만 후보가 된다
 * (예: 공공도로 차도 기준 KDS·KCS 44 50 25 는 공공도로 질문에서만).
 * 출처 칸이 없는 DB(운영 미적용)에서는 빈 배열.
 */
function rag_search_legal_documents(string $text, string $categoryKey = '', int $limit = 2, array $scopes = []): array
{
    if (trim($text) === '' || !rag_documents_has_source_columns()) {
        return [];
    }
    try {
        $in = implode(',', array_fill(0, count(RAG_LEGAL_VERIFY_LEVELS), '?'));
        $stmt = db()->prepare(
            "SELECT id, title, content, category_key, tags, source_type, source_name, source_ref, source_url,
                    effective_date, applies_to, verify_level
             FROM rag_documents
             WHERE is_active = 1 AND source_type <> 'internal'
               AND verify_level IN ({$in}) AND review_status = 'reviewed' AND legal_status = 'current'"
        );
        $stmt->execute(RAG_LEGAL_VERIFY_LEVELS);
        $rows = $stmt->fetchAll();
    } catch (\Throwable $e) {
        return [];
    }
    $scored = [];
    foreach ($rows as $r) {
        $docScopes = rag_legal_doc_scopes($r);
        if ($docScopes && !array_intersect($docScopes, $scopes)) {
            continue;
        }
        $sc = rag_legal_score($r, $text, $categoryKey);
        if ($sc >= 3) {
            $scored[] = [$sc, (int) $r['id'], $r];
        }
    }
    usort($scored, static fn($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
    return array_map(static fn($x) => $x[2], array_slice($scored, 0, $limit));
}

/** 시스템 프롬프트에 넣을 법령 근거 구역 (순수 함수). 근거가 없으면 빈 문자열. */
function rag_legal_prompt_section(array $legalDocs): string
{
    if (!$legalDocs) {
        return '';
    }
    $out = "\n\n=== 공식 법령 근거 (원문 조문 확인됨 · 적용 조건 필수) ===\n"
        . "- 아래 근거는 적용 조건이 있다. 고객 상황이 조건에 맞을 때만 인용하고, 확실하지 않으면 '~인 경우' 형태로 조건을 함께 말한다.\n"
        . "- 근거를 사용한 문장 끝에 해당 표시를 그대로 붙인다(예: [L12]). 표시는 화면에서 출처 카드로 바뀐다.\n"
        . "- 이 목록에 없는 법령·조항·수치는 인용하지 않는다. [참조 문서](사내 기준) 내용에는 [L번호]를 붙이지 않는다.\n"
        . "- 조건부 기준을 모든 고객의 의무처럼 말하지 않는다.";
    foreach ($legalDocs as $d) {
        $out .= "\n\n[L" . (int) $d['id'] . "] " . $d['source_name'] . ' ' . $d['source_ref']
            . ($d['effective_date'] ? ' (시행 ' . $d['effective_date'] . ')' : '')
            . "\n적용 조건: " . $d['applies_to']
            . "\n" . $d['content'];
    }
    return $out;
}

/**
 * 차량이 올라가는 블록 시공의 장소 판정 (순수 함수). 고객 발화(user)만 본다.
 *  public_road    : 공공도로(도로법 도로) 차도 공사 — 발주·관급·국도/지방도/시도·군도·구도·차도 포장 등
 *  public_sidewalk: 공공 보도(인도)를 차량이 가로질러 출입하는 곳 — 보도 설치 및 관리 지침 구분 Ⅱ
 *  private        : 사유지(마당·주택·주차장·공장·단지 등) — 사내 80T 안내 그대로
 *  unclear        : 차량 + 블록/포장인데 장소 단서가 없거나 공공·사유가 섞임 → 장소를 먼저 확인
 *  none           : 차량 블록 시공 질문이 아님
 * 판정은 안내 구역·근거 범위를 고르는 데만 쓰고, 법적 해당 여부를 확정하지 않는다.
 */
function rag_road_context(array $messages): string
{
    $text = '';
    foreach ($messages as $m) {
        if (($m['role'] ?? '') === 'user') {
            $text .= ' ' . ($m['content'] ?? '');
        }
    }
    $t = mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? '');
    $t = preg_replace('/보도\s*블[록럭]/u', '블록', $t) ?? $t; // '보도블록'은 제품명 — 장소(보도)로 보지 않음
    $vehicle = preg_match('/차량|차가|차를|자동차|승용차|트럭|화물차|덤프|지게차|레미콘|버스|차도|차로|진출입|진입로|주차|80t|100t|차량용/u', $t) === 1;
    $block   = preg_match('/블[록럭]|인터로킹|포장|점토|화강|두께|\d+\s*(?:mm|t)\b/u', $t) === 1;
    if (!$vehicle || !$block) {
        return 'none';
    }
    // '발주'(자재 주문)·'시도'(시도하다)·'인도'(물건 인도)처럼 흔한 말과 겹치지 않게 좁게 잡는다
    $public   = preg_match('/도로\s*공사|도로\s*포장|차도\s*포장|관급|발주처|발주청|공공\s*발주|도로법|공공\s*도로|국도|지방도|광역시도|특별시도|(?:시도|군도|구도)\s*\d|도로관리청|시청|구청|군청|도청|지자체|교통량|aadt|차도용\s*블|차도에|차도\s*블/u', $t) === 1;
    $formal   = preg_match('/설계\s*도서|시방서|kds|kcs|입찰/u', $t) === 1; // 공사 서류 — 공공·민간 모두 있음(장소 확인 필요)
    // '보도 위'·'인도 쪽'처럼 띄어 쓴 경우도 장소로 본다(조사 에·를·가는 붙여 쓸 때만)
    $sidewalk = preg_match('/(?:인도|보도)(?:에|를|가|\s*위|\s*쪽|\s*포장|\s*블|\s*진입|\s*턱|\s*횡단|\s*가로)|보행로/u', $t) === 1;
    $private  = preg_match('/마당|집\s*앞|우리\s*집|주택|전원|사유지|개인|공장|창고|단지|아파트|빌라|상가\s*(?:안|내)|건물\s*안|캠핑|펜션|농가|축사|차고|주차장|진입로/u', $t) === 1;
    if ($public && !$private) {
        return 'public_road';
    }
    if ($formal && !$private && !$sidewalk) {
        return 'unclear';
    }
    if ($sidewalk && !$private && !$public) {
        return 'public_sidewalk';
    }
    if ($private && !$public && !$sidewalk) {
        return 'private';
    }
    return 'unclear';
}

/**
 * 근거 검색 입력 (순수 함수): 장소 판정, 허용 범위, 검색 문장.
 * 공공 범위 질문은 앞선 고객 발화(장소·두께 질문)까지 합쳐 찾는다(답변 턴에 '두께'가 없을 수 있음). 그 외는 마지막 발화만(기존 동작).
 * @return array{ctx:string, scopes:array, text:string}
 */
function rag_legal_inputs(array $messages, string $lastUserMsg): array
{
    $ctx = rag_road_context($messages);
    $scopes = rag_road_scopes($ctx);
    $text = $scopes
        ? implode(' ', array_map(static fn($m) => (string) ($m['content'] ?? ''), array_filter($messages, static fn($m) => ($m['role'] ?? '') === 'user')))
        : $lastUserMsg;
    return ['ctx' => $ctx, 'scopes' => $scopes, 'text' => $text];
}

/** 장소 판정 → 근거 검색에 허용할 적용 범위 (순수 함수) */
function rag_road_scopes(string $ctx): array
{
    return match ($ctx) {
        'public_road'     => ['public_road'],
        'public_sidewalk' => ['public_sidewalk'],
        default           => [],
    };
}

/**
 * 장소 판정별 별도 안내 구역 (순수 함수). 사내 기준 80T 안내 문구는 바꾸지 않고, 공공도로·공공 보도 질문에만
 * 공식 기준을 따로 안내한다. 사유지·해당 없음은 빈 문자열(기존 흐름 그대로).
 */
function rag_road_context_prompt(string $ctx, bool $hasScopedDocs = true): string
{
    // 공공 범위 근거가 프롬프트에 없을 때(비활성·운영 미적용): 수치·출처 없이 '사내 80T 로 충분하다'고만 하지 않게 한다
    if (!$hasScopedDocs && in_array($ctx, ['public_road', 'public_sidewalk'], true)) {
        return "\n\n=== 공공 도로 공사 — 두께 단정 금지 ===\n"
            . "- 고객 질문이 도로(차도·보도) 공사로 보인다. 공공 도로는 발주처 설계도서·국가건설기준을 따르므로 사내 80T 기준을 '충분하다'고 안내하지 않는다.\n"
            . "- 설계도서·시방서에 적힌 블록 두께를 먼저 물어보고, 그 규격으로 검색한다. 확인되지 않은 법정 수치는 말하지 않는다.";
    }
    return match ($ctx) {
        'public_road' => "\n\n=== 공공도로 차도 공사 — 공식 기준 별도 안내 (사내 80T 기준과 구분) ===\n"
            . "- 고객 질문이 도로법상 도로(국도·지방도·시도·군도·구도 등)의 차도에 블록을 시공하는 공사로 보인다.\n"
            . "- 이 경우 [참조 문서]의 사내 기준(80T)만으로 두께를 안내하지 않는다. 아래 공식 기준 KDS 44 50 25·KCS 44 50 25 의 '차도용 블록 최소 100mm(교통량·설계 결과에 따라 상향, 표준단면 100mm/120mm)'를 [L번호]와 함께 안내한다.\n"
            . "- 80mm(80T) 제품을 공공도로 차도용으로 권하지 않는다. 제품 검색은 spec_mm 100, spec_strict true 로 한다.\n"
            . "- 맞는 제품이 없으면 도구 note 대로 '현재 등록된 적합 상품이 없다'고 분명히 알리고, 80T·60T 등 기준보다 얇은 제품을 대체품으로 권하지 않는다. 발주처 설계도서의 규격 확인과 별도 견적이 필요하다고 안내한다.\n"
            . "- 최종 두께·단면은 발주처 설계도서·특기시방서가 우선이라고 함께 안내한다. 공식 기준에 없는 내용은 덧붙이지 않는다.",
        'public_sidewalk' => "\n\n=== 공공 보도의 차량 출입부 — 공식 기준 별도 안내 ===\n"
            . "- 고객 질문이 도로의 보도(인도)를 차량이 가로질러 출입하는 곳의 포장으로 보인다.\n"
            . "- 아래 공식 근거(보도 설치 및 관리 지침)가 있으면 그 범위(최대 적재량 4t 이하 차량이 보도를 가로질러 통행하는 보도)와 함께 [L번호]로 안내한다.\n"
            . "- 4t 를 넘는 차량이 다니거나 차도 부분이면 공공도로 차도 기준이 따로 있으니 공사 성격을 먼저 확인한다(이 구역에 없는 수치는 말하지 않는다).\n"
            . "- 이 경우 80mm 는 공식 기준(보도 지침)이다. 상품을 추천할 때도 '저희 권장 기준'이라고 하지 말고 '보도 지침 기준(80mm 이상)'이라고 말한다.",
        'private' => "\n\n=== 개인 부지(마당·진입로·주차장) — 저희 권장 기준으로 안내 ===\n"
            . "- 개인 부지 블록 두께는 저희가 확인한 공식 기준(법령·KDS)에 수치가 없다. 차량이 올라가는 곳의 '80mm 이상'은 '저희 권장 기준'이라고 밝혀 말하고, 법적 의무·반드시 지켜야 하는 기준처럼 말하지 않는다.\n"
            . "- 공공도로 차도 기준(KDS·KCS)은 인용하지 않는다. '균열을 방지'·'오래 사용 보장'·'하중을 잘 견딘다' 같은 효과 설명을 붙이지 않는다(시공·지반 상태에 따라 다름).",
        'unclear' => "\n\n=== 차량 블록 시공 장소 확인 ===\n"
            . "- 차량이 올라가는 블록 시공이지만 장소가 분명하지 않다. 두께가 '충분하다'고 단정하기 전에 먼저 묻는다:\n"
            . "  '개인 부지(마당·주차장·진입로)인가요, 도로(인도·차도) 공사인가요? 발주처 설계도서나 시방서가 있나요?'\n"
            . "- 도로 차도 공사로 확인되면 다음 답변에서 공식 기준을 따로 안내하고(이번 답변에서 수치를 단정하지 않는다), 개인 부지면 기존 안내대로 진행한다.",
        default => '',
    };
}

/**
 * 배수관 설치 위치·관경 주의 상황 판정 (순수 함수). 고객 발화(user)만 본다.
 *  wall_drain : 옹벽(보강토·석축 포함) 뒤·주변에 배수관을 묻는 상황 — 건축법 시행규칙 제25조제4호(옹벽 상단 안쪽 2m 이내 배수관 재질)
 *  cross_drain: 도로를 가로질러 배수관을 묻는 상황 — KDS 44 40 15:2026 횡단배수관 최소관경(1,000mm, 부득이 800mm)
 * 화면(메인 작업 패널·상품 목록)에는 표시하지 않고 AI 상담 답변에서만 안내한다(사용자 결정 2026-11-05, docs/03-analysis/work-types-v5.md 3-4·3-8).
 * 판정은 안내를 붙일지 고르는 데만 쓰고, 법적 적용 여부를 확정하지 않는다(답변에서 조건부로 말함).
 * @return list<string>
 */
function rag_drain_notice_keys(array $messages): array
{
    $text = '';
    foreach ($messages as $m) {
        if (($m['role'] ?? '') === 'user') {
            $text .= ' ' . ($m['content'] ?? '');
        }
    }
    $t = mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? '');
    $pipe = preg_match('/배수\s*관|유공\s*관|이중\s*벽\s*관|주름\s*관|pe\s*관|흄\s*관|파형\s*강관|맹암거|배수\s*파이프|관로|수로\s*관|우수\s*관|하수\s*관/u', $t) === 1;
    $keys = [];
    // 옹벽 + (배수관 또는 옹벽 배수·물빼기 문맥)
    if (preg_match('/옹벽|보강토|석축/u', $t) === 1
        && ($pipe || preg_match('/배수|물\s*빼|물\s*빠|물이\s*고/u', $t) === 1)) {
        $keys[] = 'wall_drain';
    }
    // '횡배수관·횡단 배수'를 직접 말했거나, 도로 + 가로지르기 + 배수관
    $crossWord = preg_match('/횡\s*배수|횡단\s*배수|횡단\s*관|횡단\s*수로/u', $t) === 1;
    $road      = preg_match('/도로|차도|찻길|국도|지방도|군도|도로법/u', $t) === 1;
    $across    = preg_match('/가로질|가로\s*질러|횡단|건너|밑으로|아래로|밑에\s*(?:묻|매설|놓)|아래에\s*(?:묻|매설|놓)/u', $t) === 1;
    if ($crossWord || ($road && $across && $pipe)) {
        $keys[] = 'cross_drain';
    }
    return $keys;
}

/**
 * 배수관 주의 안내 구역 (순수 함수). 해당 상황이 없으면 빈 문자열(기존 프롬프트 그대로).
 * 안내 문구는 사용자 확정 문장이고, 근거는 원문 확인한 건축법 시행규칙 제25조제4호·KDS 44 40 15:2026 이다.
 * 법령 근거 DB([L번호]) 밖의 고정 안내라 출처 카드는 붙지 않는다.
 */
function rag_drain_notice_prompt(array $keys): string
{
    if (!$keys) {
        return '';
    }
    $out = "\n\n=== 배수관 설치 위치·관경 주의 안내 (확인된 안내 문구) ===\n"
        . "- 아래 안내는 원문을 확인한 법령·기준을 바탕으로 정한 문구다. 고객 상황이 조건에 맞으면 답변 끝에 한 번만, 문구를 거의 그대로 전한다.\n"
        . "- 위 '근거 구분' 규칙의 예외로, 이 문구 안의 법령·기준 이름과 수치는 그대로 써도 된다. [L번호]는 붙이지 않고, 이 구역에 없는 법령·조항·수치는 덧붙이지 않는다.\n"
        . "- 이 안내 때문에 상품 추천·검색을 멈추거나 빼지 않는다. '적용될 수 있습니다'·'요구될 수 있습니다' 표현을 지키고 의무·불법으로 단정하지 않는다.\n"
        . "- 같은 대화에서 이미 전한 안내는 고객이 다시 묻지 않는 한 되풀이하지 않는다.";
    if (in_array('wall_drain', $keys, true)) {
        $out .= "\n\n[옹벽 배수관] 조건: 옹벽(보강토·블록·석축 옹벽 포함) 뒤나 위쪽 땅에 배수관(유공관·PE관 등)을 묻는 경우.\n"
            . "안내: \"옹벽 배수에는 현장 설계에 따라 유공관 등의 배수 자재를 사용할 수 있습니다. 다만 옹벽 상단에서 대지 안쪽 2m 이내에 매설하는 배수관은 「건축법 시행규칙」 제25조의 재질 제한이 적용될 수 있습니다. 설치 위치와 설계도면을 확인한 후 적합한 배수관을 선택해 주세요.\"";
    }
    if (in_array('cross_drain', $keys, true)) {
        $out .= "\n\n[도로 횡단배수관] 조건: 공공 도로(국도·지방도·시도·군도 등 도로법상 도로)를 가로질러 배수관을 묻는 경우. 개인 마당·진입로·사유 농로처럼 공공 도로가 아닌 것이 분명하면 이 안내를 하지 않고, 불분명하면 '공공 도로를 가로지르는 경우'라는 조건을 붙여 말한다.\n"
            . "안내: \"공공 도로를 가로지르는 횡단배수관은 국가건설기준(KDS 44 40 15)상 관경 1,000mm 이상(부득이한 경우 800mm)이 요구될 수 있습니다. 설계도면의 관경을 확인해 주세요.\"\n"
            . "- 판매 상품 규격이 이 관경보다 작아도 '쓸 수 없다'고 단정하지 말고, 설계도면의 관경을 먼저 확인하도록 안내한다.";
    }
    return $out;
}

/**
 * AI 답변의 [L번호] 표시 처리 (순수 함수).
 * 이번 질문에 넣은 근거 번호만 인정하고(지어낸 번호는 버림) 표시는 본문에서 지운다.
 *
 * @param array<int,array> $legalDocs 이번 질문에 넣은 근거(id 키 무관)
 * @return array{text:string, sources:list<array>}
 */
function rag_extract_legal_citations(string $text, array $legalDocs): array
{
    $byId = [];
    foreach ($legalDocs as $d) {
        $byId[(int) $d['id']] = $d;
    }
    $cited = [];
    if (preg_match_all('/\[L(\d+)\]/', $text, $m)) {
        foreach ($m[1] as $id) {
            $id = (int) $id;
            if (isset($byId[$id]) && !in_array($id, $cited, true)) {
                $cited[] = $id;
            }
        }
    }
    $clean = preg_replace('/ ?\[L\d+\]/', '', $text) ?? $text;
    $sources = array_map(static function (int $id) use ($byId): array {
        $d = $byId[$id];
        return [
            'id'             => $id,
            'kind'           => (string) $d['source_type'],
            'name'           => (string) $d['source_name'],
            'ref'            => (string) $d['source_ref'],
            'effective_date' => $d['effective_date'] ? (string) $d['effective_date'] : null,
            'applies_to'     => (string) $d['applies_to'],
            'url'            => (string) ($d['source_url'] ?? ''),
            'verify_level'   => (string) $d['verify_level'],
        ];
    }, $cited);
    return ['text' => $clean, 'sources' => $sources];
}

/**
 * DB에서 카테고리별 상담 가이드 로드 (Stage 2)
 */
function rag_load_consult_guide(string $categoryKey): string
{
    if ($categoryKey === '') return '';
    try {
        $stmt = db()->prepare(
            'SELECT guide_text FROM category_consult_guide
             WHERE category_key = :key AND is_active = 1 LIMIT 1'
        );
        $stmt->execute(['key' => $categoryKey]);
        $row = $stmt->fetch();
        return $row['guide_text'] ?? '';
    } catch (\Throwable $e) {
        return '';
    }
}

/**
 * 채팅 로그 DB 기록 (Stage 3)
 */
function rag_log_chat(
    string $sid,
    string $userMsg,
    string $assistantText,
    array  $events,
    string $categoryKey,
    ?int   $userId = null
): void {
    try {
        $toolsCalled = null;
        if (!empty($events)) {
            $types = array_unique(array_column($events, 'type'));
            $toolsCalled = mb_substr(implode(',', $types), 0, 255);
        }
        $eventsJson = empty($events) ? null : json_encode($events, JSON_UNESCAPED_UNICODE);

        $stmt = db()->prepare(
            'INSERT INTO chat_logs
                (session_key, user_id, user_msg, assistant_txt, tools_json, events_json, category_key)
             VALUES (:sid, :uid, :umsg, :atxt, :tools, :events, :cat)'
        );
        $stmt->execute([
            'sid'    => $sid,
            'uid'    => $userId,
            'umsg'   => mb_substr($userMsg, 0, 2000),
            'atxt'   => mb_substr($assistantText, 0, 4000),
            'tools'  => $toolsCalled,
            'events' => $eventsJson,
            'cat'    => $categoryKey ?: null,
        ]);
    } catch (\Throwable $e) {
        // 로깅 실패는 무시
    }
}

/**
 * OpenAI API POST — 단순 curl (기본 45초 타임아웃)
 * 반환: 응답 JSON 문자열, 실패 시 false. $info 에 관리자 기록용 상세(errno·HTTP 코드·걸린 시간)를 채운다.
 */
/** 추론 모델(gpt-5·gpt-6 계열)인지 (순수 함수) — 이 계열은 max_tokens·temperature·도구 호출 방식이 gpt-4o 와 다르다 */
function rag_is_reasoning_model(string $model): bool
{
    return preg_match('/^gpt-(5|6)/', $model) === 1;
}

/** 모델별 추가 설정(Chat Completions) — 추론 모델만 reasoning_effort 를 붙인다 (순수 함수) */
function rag_model_params(string $model, string $effort = 'none'): array
{
    return rag_is_reasoning_model($model) ? ['reasoning_effort' => $effort] : [];
}

/** 답 길이 한도 칸 이름 — 추론 모델은 max_tokens 를 받지 않고 max_completion_tokens 만 받는다 (순수 함수) */
function rag_max_tokens_key(string $model): string
{
    return rag_is_reasoning_model($model) ? 'max_completion_tokens' : 'max_tokens';
}

/**
 * Chat Completions 요청 → Responses API 요청 (순수 함수, 2026-12-10).
 * 추론 모델은 Chat Completions 에서 도구 호출과 추론(reasoning_effort low 이상)을 함께 쓸 수 없다(OpenAI 400 — /v1/responses 를 쓰라고 답함).
 * 추론을 끄면(none) 답 안에 초안과 고친 글을 이어 쓰는 일이 잦아(시험 35턴 중 8턴) 상담은 Responses API + 추론 low 로 보낸다.
 */
function rag_responses_payload(array $chat, string $effort): array
{
    $input = [];
    foreach ((array) ($chat['messages'] ?? []) as $m) {
        $role = (string) ($m['role'] ?? '');
        if ($role === 'tool') {
            $input[] = ['type' => 'function_call_output', 'call_id' => (string) ($m['tool_call_id'] ?? ''), 'output' => (string) ($m['content'] ?? '')];
            continue;
        }
        if ($role === 'assistant' && !empty($m['tool_calls'])) {
            if ((string) ($m['content'] ?? '') !== '') { $input[] = ['role' => 'assistant', 'content' => (string) $m['content']]; }
            foreach ((array) $m['tool_calls'] as $tc) {
                $input[] = ['type' => 'function_call', 'call_id' => (string) ($tc['id'] ?? ''), 'name' => (string) ($tc['function']['name'] ?? ''),
                            'arguments' => (string) ($tc['function']['arguments'] ?? '{}')];
            }
            continue;
        }
        $input[] = ['role' => $role, 'content' => (string) ($m['content'] ?? '')];
    }
    $tools = [];
    foreach ((array) ($chat['tools'] ?? []) as $t) {
        $f = (array) ($t['function'] ?? []);
        $tools[] = ['type' => 'function', 'name' => (string) ($f['name'] ?? ''), 'description' => (string) ($f['description'] ?? ''),
                    'parameters' => $f['parameters'] ?? ['type' => 'object', 'properties' => new stdClass()]];
    }
    $choice = $chat['tool_choice'] ?? 'auto';
    if (is_array($choice)) { $choice = ['type' => 'function', 'name' => (string) ($choice['function']['name'] ?? '')]; }
    return ['model' => (string) ($chat['model'] ?? ''), 'input' => $input, 'tools' => $tools, 'tool_choice' => $choice,
            'reasoning' => ['effort' => $effort], 'store' => false];
}

/** Responses API 응답 → Chat Completions 응답 모양 (순수 함수) — rag_process 는 한 가지 모양만 읽는다 */
function rag_responses_to_chat(array $resp): array
{
    if (!empty($resp['error'])) { return ['error' => $resp['error']]; }
    $text  = '';
    $calls = [];
    foreach ((array) ($resp['output'] ?? []) as $item) {
        $type = (string) ($item['type'] ?? '');
        if ($type === 'message') {
            foreach ((array) ($item['content'] ?? []) as $c) {
                if (($c['type'] ?? '') === 'output_text') { $text .= (string) ($c['text'] ?? ''); }
            }
        } elseif ($type === 'function_call') {
            $calls[] = ['id' => (string) ($item['call_id'] ?? ''), 'type' => 'function',
                        'function' => ['name' => (string) ($item['name'] ?? ''), 'arguments' => (string) ($item['arguments'] ?? '{}')]];
        }
    }
    $message = ['role' => 'assistant', 'content' => $text !== '' ? $text : null];
    if ($calls) { $message['tool_calls'] = $calls; }
    return ['choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $calls ? 'tool_calls' : 'stop']], 'usage' => $resp['usage'] ?? null];
}

/** 모델이 답 끝에 붙인 끝 표시 글자('[END]'·'[PROMPT]' 뒤는 같은 답을 다시 쓴 것 — 시험 12-10)를 잘라 낸다 (순수 함수) */
function rag_model_text_clean(string $text): string
{
    $cut = preg_split('/\s*\[(?:END|PROMPT)\]/u', $text, 2);
    return rtrim((string) ($cut[0] ?? $text));
}

/**
 * 상담 AI 호출 1회 — 요청($payload)과 돌려주는 JSON 글 모두 Chat Completions 모양.
 * 추론 모델 + 도구 + 실제 OpenAI 주소면 Responses API(추론 $config openai.effort, 기본 low)로 바꿔 보내고 응답을 같은 모양으로 되돌린다.
 * 테스트 목업 주소(127.0.0.1)나 추론 'none' 이면 Chat Completions 그대로(추론 모델은 reasoning_effort none).
 * OpenAI 안전 검사가 같은 요청을 드물게 막을 때(code pc_blocked — 시험 161회 중 1회)는 남은 시간 안에서 한 번 더 보낸다.
 */
function rag_chat_call(string $chatUrl, array $payload, string $apiKey, ?array &$info = null, int $timeout = 45): string|false
{
    global $config;
    $model   = (string) ($payload['model'] ?? '');
    $effort  = (string) ($config['openai']['effort'] ?? 'low');
    $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey];
    $useResponses = rag_is_reasoning_model($model) && $effort !== 'none' && !empty($payload['tools'])
        && $chatUrl === 'https://api.openai.com/v1/chat/completions';
    $begin = microtime(true);
    for ($try = 1; ; $try++) {
        $left = max(1, (int) ceil($timeout - (microtime(true) - $begin)));
        if ($useResponses) {
            $raw = rag_curl_post('https://api.openai.com/v1/responses', (string) json_encode(rag_responses_payload($payload, $effort), JSON_UNESCAPED_UNICODE), $headers, $info, $left);
            if ($raw !== false && is_array($d = json_decode($raw, true))) {
                $raw = (string) json_encode(rag_responses_to_chat($d), JSON_UNESCAPED_UNICODE);
            }
        } else {
            $raw = rag_curl_post($chatUrl, (string) json_encode(rag_model_params($model) + $payload), $headers, $info, $left);
        }
        $blocked = $raw !== false && $try === 1 && str_contains($raw, 'pc_blocked') && ($timeout - (microtime(true) - $begin)) >= 15;
        if (!$blocked) { return $raw; }
    }
}

function rag_curl_post(string $url, string $body, array $headers, ?array &$info = null, int $timeout = 45): string|false
{
    // 운영 서버 DNS 가 느리거나 멈출 때가 있어(ai-fail.log 12-01~04 'Resolving timed out after 10000 milliseconds' 4건) — 2026-12-09:
    //  ① IPv4 주소만 찾기(공유 호스팅에서 IPv6(AAAA) 조회가 멈추는 경우가 흔함) ② 한 요청 안의 여러 AI 호출이 DNS·TLS 연결을 나눠 써
    //  호출마다 다시 찾지 않게(curl 공유 핸들) ③ 주소 찾기·연결 단계에서 실패하면(요청이 아직 안 나감) 남은 시간 안에서 한 번 더
    static $share = null;
    if ($share === null && function_exists('curl_share_init')) {
        $share = curl_share_init();
        curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_DNS);
        curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
        if (defined('CURL_LOCK_DATA_CONNECT')) { curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT); }   // 같은 연결 다시 쓰기(TLS 연결 시간 줄임)
    }
    $begin = microtime(true);
    for ($try = 1; ; $try++) {
        $left = max(1, (int) ceil($timeout - (microtime(true) - $begin)));
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(10, $left),
            CURLOPT_TIMEOUT        => $left,   // 도구 결과가 붙은 GPT-4o 응답은 20초를 넘길 때가 있다(2026-10-29 실제 시험 1건 시간 초과)
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_DNS_CACHE_TIMEOUT => 600,
        ]);
        if ($share) { curl_setopt($ch, CURLOPT_SHARE, $share); }
        $raw   = curl_exec($ch);
        $errno = curl_errno($ch);
        $info  = [
            'errno'   => $errno,
            'error'   => $errno ? curl_error($ch) : '',
            'http'    => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'seconds' => round((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME), 1),
            'timeout' => $timeout,
        ] + ($try > 1 ? ['tries' => $try] : []);
        curl_close($ch);
        if (!$errno) { return $raw; }
        $retry = $try === 1 && rag_curl_retryable($errno, (string) $info['error']) && ($timeout - (microtime(true) - $begin)) >= 15;
        if (!$retry) { return false; }
    }
}

/** 다시 보내도 되는 curl 실패인지(순수 함수) — 주소 찾기(DNS)·연결 단계 실패만(요청 본문이 아직 나가지 않음). 응답 대기 중 시간 초과는 아님 */
function rag_curl_retryable(int $errno, string $error): bool
{
    if (in_array($errno, [6, 7], true)) { return true; }   // CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT
    return $errno === 28 && (bool) preg_match('/^(Resolving timed out|Connection timed out|Failed to connect)/i', $error);
}

/**
 * AI 상담 실패 처리 — 고객 문구와 관리자 기록을 나눈다(사용자 요청 2026-11-30: 'API 응답 시간이 초과되었습니다' 같은 말을 고객에게 보이지 않음).
 * 고객: 기술 용어 없는 한 문장(11번가·G마켓 오류 안내 표현) — 로그인 계정은 카카오톡 채널 1:1 상담 안내 끝말(A3 문장, 화면에서 안내 상자가 붙음).
 * 관리자: 원인·상세·걸린 시간을 로그 파일(app/logs/ai-fail.log — 웹루트 밖, 화면 없음)에만 남김. AI 상담 점검 때 확인용
 *   (마스터님 11-30: 'AI 상담로그' 화면은 그대로 — 상담 로그 표(chat_logs)에는 쓰지 않음).
 */
const RAG_FAIL_REASONS = [
    'timeout'      => 'AI 서버(OpenAI) 응답 시간 초과',
    'network'      => 'AI 서버(OpenAI) 연결 실패',
    'api_error'    => 'AI 서버(OpenAI) 오류 응답',
    'bad_response' => 'AI 서버(OpenAI) 응답을 읽지 못함',
    'no_key'       => 'OpenAI API 키 없음(설정 확인)',
    'no_answer'    => '답변 없이 끝남(도구 반복 한도 뒤 마지막 요청 실패)',
    'time_budget'  => '처리 시간 한도 도달(손님 화면 기다림 한도 전에 끊음)',
    'client_cut'      => '화면이 답을 받지 못함(응답 끊김·서버 오류 화면 — 서버는 답을 만들었을 수 있음)',
    'client_timeout'  => '화면 기다림 한도 초과(손님 화면이 먼저 끊음)',
    'client_recovered'=> '응답이 끊겼지만 저장된 답을 다시 받아 보여 줌(실패 아님 — 끊김 기록)',
];

/** 서버가 한 턴에 쓰는 시간 한도(초) — 화면 기다림 한도(AI 상담 85초·빠른 상담 95초)보다 짧게 두어 화면이 먼저 끊기지 않게 한다 */
const RAG_TIME_BUDGET = 78;

/** 고객에게 보이는 실패 문구 — $member: 로그인 계정(카카오톡 채널 1:1 상담 안내를 보는 계정) */
function rag_customer_error_text(bool $member): string
{
    return $member
        ? '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주시거나 하단의 카카오톡 채널 1:1 상담을 통해 문의해 주시면 안내 도와드립니다.'
        : '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.';
}

/** 관리자 상세에서 키 모양 글자를 가림(OpenAI 오류 문장에 키 일부가 들어올 수 있음) */
function rag_fail_mask(string $s): string
{
    $s = (string) preg_replace('/\b(sk|org|proj)-[A-Za-z0-9_\-*]{4,}/', '$1-***', $s);
    return mb_substr(trim($s), 0, 300);
}

/**
 * 실패 결과 — 'error' 는 고객 문구, 'fail' 은 관리자 기록용(화면 응답에서는 빼고 chat_logs 에 남김).
 * @param array $ctx curl 정보(errno·http·seconds·timeout)·step(몇 번째 요청)·elapsed(턴 전체 초)
 */
function rag_fail(string $code, string $detail, bool $member, array $ctx = [], array $extra = []): array
{
    $fail = [
        'type'    => 'ai_error',
        'code'    => $code,
        'reason'  => RAG_FAIL_REASONS[$code] ?? $code,
        'detail'  => rag_fail_mask($detail),
        'at'      => date('Y-m-d H:i:s'),
    ];
    foreach (['step', 'elapsed', 'seconds', 'timeout', 'http', 'errno'] as $k) {
        if (isset($ctx[$k]) && $ctx[$k] !== '' && $ctx[$k] !== 0) { $fail[$k] = $ctx[$k]; }
    }
    return array_merge(['ok' => false, 'text' => '', 'events' => []], $extra, [
        'error' => rag_customer_error_text($member),
        'fail'  => $fail,
    ]);
}

/** curl 실패 정보 → 실패 코드·상세 */
function rag_fail_from_curl(array $info): array
{
    $errno = (int) ($info['errno'] ?? 0);
    if ($errno === 28) {   // CURLE_OPERATION_TIMEDOUT
        return ['timeout', ($info['timeout'] ?? 45) . '초 안에 응답 없음' . (($info['error'] ?? '') !== '' ? ' — ' . $info['error'] : '')];
    }
    return ['network', 'curl ' . $errno . (($info['error'] ?? '') !== '' ? ' — ' . $info['error'] : '')];
}

/** 실패 기록 파일(웹루트 밖) — 1MB 넘으면 .1 로 돌려 최근 것만 둔다(최대 약 2MB) */
const RAG_FAIL_LOG_FILE = __DIR__ . '/logs/ai-fail.log';
const RAG_FAIL_LOG_MAX  = 1048576;

/**
 * 상담 실패 한 건을 로그 파일에 한 줄(JSON)로 남김 — 시각·상담 키·질문 앞부분·원인·상세. 화면 응답·상담 로그 표에는 넣지 않는다.
 * 질문의 전화·이메일 모양은 지움. 파일을 못 쓰면 PHP error_log 로.
 */
function rag_log_fail(string $sid, string $userMsg, array $result, ?int $userId, string $file = RAG_FAIL_LOG_FILE): void
{
    if (empty($result['fail']) || !is_array($result['fail'])) { return; }
    $q = (string) preg_replace(['/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '/\d{2,4}[-.\s]?\d{3,4}[-.\s]?\d{4}/u'], ['[이메일]', '[전화]'], $userMsg);
    $line = json_encode(['sid' => $sid, 'member' => $userId !== null && $userId > 0, 'q' => mb_substr(trim($q), 0, 100)] + $result['fail'],
        JSON_UNESCAPED_UNICODE) . "\n";
    try {
        $dir = dirname($file);
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
        if (is_file($file) && filesize($file) > RAG_FAIL_LOG_MAX) { @rename($file, $file . '.1'); }
        if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== false) { return; }
    } catch (\Throwable $e) {
    }
    error_log('ai consult fail: ' . rtrim($line));
}

/**
 * 질문 방식 — AI 상담·빠른 상담 공통 대화 지침(사용자 요청 2026-11-26). 특정 자재가 아니라 모든 질문에 적용하고,
 * 품목별 [필수 확인 항목]은 '무엇을' 물을지만 정한다('어떻게' 묻는지는 이 구역). 설치 길이 질문·줄 구성 넘기기(runs_m·run_count)도 여기 한 곳에 둔다.
 */
const RAG_QUESTION_STYLE_PROMPT = "=== 질문 방식 (모든 자재·모든 질문 공통 — 아래 품목별 항목은 무엇을 물을지만 정한다) ===\n"
    . "- 질문은 짧은 안내형으로 쓴다: '~을 알려 주세요.' '~알고 계신가요?'·'~알 수 있을까요?'·'혹시 ~이신가요?'처럼 돌려 묻지 않는다.\n"
    . "- 고객이 무엇을 답하면 되는지 바로 알게 쓴다. 헷갈리기 쉬운 값(치수·길이·면적·관경·수량)은 단위와 짧은 답 예시를 질문에 함께 쓴다. 예: '배수로 폭(mm)을 알려 주세요. (예: 300mm)'\n"
    . "- 꼭 필요한 정보가 여러 개면 한 메시지에 한 번에 묻는다(줄을 나눠 2~3개까지). 하나씩 나눠 여러 번 묻지 않는다. 추천에 꼭 필요하지 않은 것은 묻지 않는다.\n"
    . "- 고객이 이미 말한 정보(앞 대화, 같은 현장의 다른 자재 상담 포함)는 다시 묻지 않는다. 말로 알 수 있으면 확인된 것으로 본다.\n"
    . "- 고객이 정확한 규격·치수를 모르면 상담을 멈추지 않는다: 대략값도 괜찮다고 하고, 아는 만큼(현장 모습·용도·사진의 규격 표기) 말하게 하거나, 가장 많이 쓰는 규격으로 먼저 보여 주고 나중에 바꿀 수 있다고 안내한다.\n"
    . "- 어조는 친절하고 전문적으로 하되 공문처럼 딱딱하거나 같은 인사·감사 문장을 매번 되풀이하지 않는다.\n"
    . "[설치 길이 질문 — 길이로 까는 자재 공통: 그레이팅(수로용)·측구·수로관·U형·플륨관·트렌치·경계석·배수관·흄관·이중벽관·PE관·파형강관 등]\n"
    . "- 설치 길이도 개수도 모를 때만 묻고, 이 문장을 그대로 쓴다(다른 필요한 질문과 한 메시지에): '설치 길이(m)를 알려 주세요. 여러 줄을 설치하는 경우 각 줄의 길이를 알려 주세요. (예: 10m씩 2줄 또는 10m, 15m)'\n"
    . "- 답을 도구(search_products·update_cart)에 이렇게 넘긴다(서버도 고객 말로 다시 확인한다):\n"
    . "  · 길이 하나만 답함('20m') → 한 줄로 본다: length_m 20. 다시 묻지 않는다.\n"
    . "  · 여러 줄('10m씩 2줄'·'10m, 15m'·'양쪽 20m씩') → runs_m [10, 10]·[10, 15]·[20, 20], length_m 은 합계.\n"
    . "  · '총 30m, 3줄'처럼 줄마다 길이를 모름 → length_m 30, run_count 3. 줄마다 나눠 짐작하지 않는다(10m씩으로 바꾸지 않음). 결과에 run_note 가 있으면 줄마다 길이를 한 번만 묻는다.\n"
    . "- 수량을 말할 때 결과 run_basis(줄 기준 — '한 줄 20m 기준'·'10m×2줄(총 20m)')를 한 번 밝힌다. 예: '한 줄 20m 기준으로 20개 필요합니다.' 개·본 단위로 파는 길이 자재(PE·PVC 관 포함)는 서버가 줄마다 올려 계산하고(자투리를 다른 줄에 쓴다고 가정하지 않음), 미터(M) 단위로 파는 자재는 합계로 계산한다(qty_basis 그대로 — 직접 계산하지 않음).\n"
    . "- 같은 현장의 다른 자재(수로관 본체와 그레이팅 덮개 등)는 앞서 들은 길이·줄 구성을 그대로 쓴다(같은 runs_m). 설치 위치가 다른 자재(블록 포장 테두리의 경계석 등)는 그 자재의 길이만 묻는다.\n"
    . "[면적 질문 — 면으로 까는 자재(보도블록·포장재)] '설치 면적(㎡)을 알려 주세요. 모르시면 가로·세로 길이(m)를 알려 주세요. (예: 5m × 4m)'\n";

/**
 * 우측 하단 'AI 빠른 견적' 창 답변 방식(케이토목 1분 자동견적과 비슷하게 — 사용자 요청 2026-11-23, 지금 상담과 비교용).
 * 시스템 프롬프트 맨 끝에 붙어 위 '검색 결과 답변 형식'·'3단계 견적 안내'의 길이·담기 순서만 바꾼다. 하중·두께·공공도로 등 안전 규칙과 가격·수량 계산은 그대로.
 */
/** 유사 제품 표 답변 규칙(사용자 요청 2026-11-26, 두 상담 공통) — 스위치 FEATURE_AI_SIMILAR_PRODUCTS */
const RAG_SIMILAR_PROMPT = "\n\n=== 맞는 규격이 없을 때 — 유사 제품 표 ===\n"
    . "- search_products 결과에 similar 가 있으면 고객이 말한 규격의 제품이 없어 서버가 가장 가까운 규격(또는 한 단계 높은 하중 등급) 제품을 찾은 표다.\n"
    . "- 답은 '해당 규격의 제품이 없습니다. 대신 아래에 유사한 제품을 추천해드립니다.'로 시작하고, 다음 줄에 similar.detail(무엇이 다른지)을 그대로 한 번 쓴다. 표의 제품을 고객 조건에 딱 맞는 제품처럼 말하지 않는다.\n"
    . "- 유사 제품은 담기 전에 고객이 고르게 한다(add_to_cart 를 먼저 하지 않음). 차량용 포장 블록 두께·하중 기준보다 약한 제품은 유사 제품으로도 권하지 않는다(서버도 보이지 않음).\n";

const RAG_QUICK_STYLE_PROMPT = "\n\n=== 빠른 견적 창 답변 방식 (이 구역이 위 '검색 결과 답변 형식'·'3단계: 견적 안내'보다 우선) ===\n"
    . "- 화면 오른쪽 아래의 작은 견적 창이다. 답 글은 3~5줄, 200자 안팎. 제품별 설명 줄·장단점 나열·'원하시는 제품을 선택해 주세요' 없이 짧게.\n"
    . "- 고객이 자재를 말하면 되묻지 말고 search_products 로 찾고, 같은 응답에서 조건에 가장 알맞은 1개를 add_to_cart 로 바로 담는다. quantity = 고객이 말한 개수, 설치 길이·면적만 말했으면 권장 수량 suggested_qty, 수량·길이·면적이 하나도 없으면 0(수량 미정 — 답 끝에서 필요한 수량을 묻는다). 담기 전에 묻지 않는다.\n"
    . "- 담는 곳은 이 창의 견적 목록이다(사이트 견적서가 아님). 담은 제품은 대화 동안 쌓이고, 고객이 '견적서 만들어줘'라고 하거나 [견적 요청하기]를 누르면 견적서로 옮겨진다. 처음 담을 때 이 사실을 한 줄로 알려도 된다.\n"
    . "- 담은 뒤 첫 줄: 무엇을 왜 골랐는지 한 줄('차량이 다니는 주차장 배수로라 중하중 300×1000 규격을 담았습니다.'), 이어서 줄 기준(run_basis)과 수량 근거 한 줄('한 줄 20m 기준: 20m ÷ 1m = 20개'·'10m×2줄: 한 줄 10개 × 2줄 = 20개'). 일반 규격으로 골랐으면 '우선 가장 일반적인 규격으로 담아 드렸습니다.'\n"
    . "- 안전에 꼭 필요한 조건(그레이팅·블록의 차량 통행 여부 등 필수 항목)이 말에 없을 때: 고객이 품명과 규격을 직접 말했으면 그 상품을 먼저 담고(수량 모르면 0) 그 조건 하나만 한 줄로 묻는다 — 답을 듣고 맞지 않으면 update_cart 로 빼고 맞는 제품을 담는다. 품명만 말했으면 담기 전에 그 하나만 한 줄로 묻는다. 차량·하중·두께·공공도로 규칙은 위 규칙 그대로 지킨다.\n"
    . "- 고객이 '같이 넣어줘'·'추가'라고 하면 이미 담긴 것은 두고 새 제품만 더 담는다. 이미 목록에 있는 제품은 다시 add_to_cart 하지 않는다(다시 담으면 더해지지 않고 그 수량으로 맞춰짐 — '10개 더'는 합친 총 수량). 빼기·수량 바꾸기는 update_cart.\n"
    . "- 글에서는 '견적서에 담았습니다'가 아니라 '목록에 담았습니다'라고 쓴다. 운반비를 계산하지 않았으면 운반비가 포함됐다고 쓰지 않는다. '견적서는 화면에 표시되고 있습니다'·'화면에서 확인해 주세요' 같은 화면 안내 말은 쓰지 않는다.\n"
    . "- 조건(차량 통행 등)을 듣고 다른 제품으로 바꿔 담을 때: 수량 0 으로 담겨 있던 같은 크기 제품은 서버가 목록에서 뺀다(결과 note). 글은 '조건에 맞춰 ○○로 바꿔 담았습니다' 한 줄.\n"
    . "- 배송 지역(시·도)을 고객이 말하면 add_to_cart·get_cart 의 region 에 넣는다. 아직 모르면 마지막 줄에 '현재는 상품 금액만 먼저 계산했습니다. 정확한 견적을 위해 수량 확인과 현장 지역(시·도)을 알려 주시면 운반비까지 계산해 드립니다.' 한 줄.\n"
    . "- 수량 추천(기존 상담처럼): 고객이 설치 길이·면적을 말하거나('10m 설치할거야'·'20m요'·'10m씩 2줄'처럼 묻지 않고 말만 해도) '몇 개 필요해?'라고 물으면 목록에 이미 담긴 제품은 update_cart 에 product_id 와 length_m(여러 줄이면 runs_m 도 — [설치 길이 질문], 또는 area_m2)만 넣어 서버가 계산한 권장 수량으로 맞추고, 결과 qty_basis 로 '10m 설치면 1m 제품 10개 정도 필요합니다'처럼 한 줄로 권한다. 길이·면적을 아직 모르고 0개로 담았으면 결과 qty_hint 로 '1개가 1m라 설치 길이 10m면 10개 정도 필요합니다.' 한 줄, 이어서 [설치 길이 질문] 문장(여러 줄 예시 포함)으로 묻는다. 계산할 수 없다는 결과면 개수를 묻는다. 수량을 지어내지 않는다.\n"
    . "- 단위는 m 기준: 답 글의 치수·길이는 m 로 쓴다(1000mm → 1m, 300mm → 0.3m, 설치 길이 20m). mm 와 m 를 섞지 않는다. 상품 규격 표기(300×1000×32)는 그대로.\n"
    . "- 금액(단가·합계·운반비·부가세·최종 금액)은 창의 견적 표가 보여 주므로 글에 쓰지 않는다('66,000원'·'약 13만 원' 같은 금액 표현 없이 — 케이토목처럼 표에만).\n"
    . "- 맞는 제품이 없거나 가격 문의 상품이면 그 사실을 한 줄로 말하고 다른 규격을 지어내지 않는다.\n"
    . "- 질문이 '[견적서 사진에서 읽은 품목]' 으로 시작하면 고객이 올린 견적서·자재 목록 사진에서 읽은 줄이다: 줄마다 search_products 로 찾아(한 응답에 여러 도구 호출 가능) 품명·규격이 맞는 상품을 그 줄의 수량으로 add_to_cart 한다(수량 모름이면 0). "
    . "맞는 상품이 없거나 '(읽기 애매함)' 줄은 담지 않고, 답 글 끝에 '확인 필요:' 다음 한 줄에 하나씩 그 품목을 적는다. 담은 품목은 글에 다시 나열하지 않는다(견적 표가 보여 줌). 사진 속 단가·금액은 쓰지 않는다.";

/**
 * 빠른 상담 추천 제품 표·직접 담기(마스터님 요청 2026-12-09, 스위치 FEATURE_AI_QUICK_PICK_TABLE) — 켜면 위 빠른 견적 창 답변 방식의
 * '바로 담기'·'담은 뒤 첫 줄'·'배송 지역 묻기' 문장을 이 문장으로 바꾼다(끄면 위 문장 그대로).
 */
const RAG_QUICK_PICK_SWAP = [
    '- 고객이 자재를 말하면 되묻지 말고 search_products 로 찾고, 같은 응답에서 조건에 가장 알맞은 1개를 add_to_cart 로 바로 담는다. quantity = 고객이 말한 개수, 설치 길이·면적만 말했으면 권장 수량 suggested_qty, 수량·길이·면적이 하나도 없으면 0(수량 미정 — 답 끝에서 필요한 수량을 묻는다). 담기 전에 묻지 않는다.'
        => '- 고객이 자재를 말하면 되묻지 말고 search_products 로 찾는다. 찾은 제품은 답 아래 추천 제품 표로 보이고, 고객이 표에서 골라 [담기]로 견적 목록에 직접 담는다. add_to_cart 는 고객이 \'이걸로 담아 줘\'·\'○○ 넣어 줘\'처럼 특정 제품을 담아 달라고 말했을 때만 호출한다(quantity = 고객이 말한 개수, 설치 길이·면적만 말했으면 suggested_qty, 없으면 0). 고객이 담아 달라고 하기 전에는 add_to_cart 를 호출하지 않는다.',
    '- 담은 뒤 첫 줄: 무엇을 왜 골랐는지 한 줄(\'차량이 다니는 주차장 배수로라 중하중 300×1000 규격을 담았습니다.\'), 이어서 줄 기준(run_basis)과 수량 근거 한 줄(\'한 줄 20m 기준: 20m ÷ 1m = 20개\'·\'10m×2줄: 한 줄 10개 × 2줄 = 20개\'). 일반 규격으로 골랐으면 \'우선 가장 일반적인 규격으로 담아 드렸습니다.\''
        => '- 추천 답은 한두 문장: 조건에 가장 알맞은 제품과 그 근거(\'차량이 다니는 주차장 배수로라 중하중 300×1000 규격을 추천합니다.\'). 권장 수량·필요 개수·면적 계산·줄 기준(run_basis)은 글에 쓰지 않는다(추천 제품 표의 \'권장 N개\'와 수량 안내가 보여 줌). 담지 않았으므로 \'담았습니다\'라고 쓰지 않는다. 일반 규격으로 골랐으면 \'가장 일반적인 규격을 먼저 보여 드립니다.\' 표에 있는 제품을 하나씩 나열(- 제품명: 설명)하거나 장단점·경제성을 비교하지 않고, \'원하시는 제품을 선택해 주세요\'·\'선택이 필요하시면 알려 주세요\' 같은 끝맺음 말도 쓰지 않는다. 예(보도블록 500㎡, 보행자): \'사람만 다니는 공원 보도라 두께 60mm 인터로킹i2형블럭을 추천합니다.\'',
    '- 안전에 꼭 필요한 조건(그레이팅·블록의 차량 통행 여부 등 필수 항목)이 말에 없을 때: 고객이 품명과 규격을 직접 말했으면 그 상품을 먼저 담고(수량 모르면 0) 그 조건 하나만 한 줄로 묻는다 — 답을 듣고 맞지 않으면 update_cart 로 빼고 맞는 제품을 담는다. 품명만 말했으면 담기 전에 그 하나만 한 줄로 묻는다. 차량·하중·두께·공공도로 규칙은 위 규칙 그대로 지킨다.'
        => '- 안전에 꼭 필요한 조건(그레이팅·블록의 차량 통행 여부 등 필수 항목)이 말에 없을 때: 고객이 품명과 규격을 직접 말했으면 그 상품을 찾아 보여 주고 그 조건 하나만 한 줄로 묻는다 — 답을 듣고 맞지 않으면 맞는 제품으로 다시 찾아 보여 준다. 품명만 말했으면 검색 전에 그 하나만 한 줄로 묻는다. 차량·하중·두께·공공도로 규칙은 위 규칙 그대로 지킨다.',
    '- 배송 지역(시·도)을 고객이 말하면 add_to_cart·get_cart 의 region 에 넣는다. 아직 모르면 마지막 줄에 \'현재는 상품 금액만 먼저 계산했습니다. 정확한 견적을 위해 수량 확인과 현장 지역(시·도)을 알려 주시면 운반비까지 계산해 드립니다.\' 한 줄.'
        => '- 답 글에서 배송 지역(시·도)을 묻거나 \'상품 금액만 계산했습니다\'·\'운임(운반비) 계산을 위해\' 같은 운임 안내를 쓰지 않는다(운반비는 견적 목록에서 고객이 지역을 골라 계산). 고객이 배송 지역을 먼저 말하면 get_cart 의 region 에 넣는다.',
];

/** 답 글에서 배송 지역(운임)을 묻지 않기(마스터님 요청 2026-12-09, 두 상담 공통 — 스위치 FEATURE_AI_QUICK_PICK_TABLE, 끄면 위 문장 그대로) */
const RAG_NO_REGION_ASK_SWAP = [
    "'이 제품으로 견적서에 담을까요? 배송 지역(시·도)을 알려 주시면 예상 운임까지 계산해 드립니다.'처럼 담을지 묻는다." => "'이 제품으로 견적서에 담을까요?'처럼 담을지 묻는다(배송 지역·운임은 묻지 않음 — 견적 요청 화면에서 고름).",
    "도구 결과 quote_note 의 안내(배송 지역 묻기 등)는 한 줄로 덧붙인다." => "도구 결과 quote_note 의 안내는 한 줄로 덧붙이되, 배송 지역(시·도)을 묻거나 운임 계산을 위해 지역을 알려 달라는 말은 쓰지 않는다.",
];

/** 빠른 창 추천 표(12-09): 기본 형식의 '② 제품마다 한 줄씩'·'③ 마지막 문단(…선택해 주세요)' 대신 추천 1개와 근거만(표가 제품을 보여 줌) */
function rag_quick_pick_format(string $system): string
{
    return (string) preg_replace('/  ② 제품마다 한 줄씩[^\n]*\n  ③ 마지막 문단[^\n]*\n/u',
                "  ② (빠른 견적 창) 제품을 하나씩 나열하지 않는다 — 추천 제품 표가 보여 준다. 조건에 가장 알맞은 1개와 제품 쪽 근거 한 줄로 끝낸다(권장 수량은 표에 보이므로 글에 쓰지 않음). '원하시는 제품을 선택해 주세요'는 쓰지 않는다.\n", $system, 1);
}
/**
 * AI 상담 톤앤매너 가이드(마스터님 12-17 — docs/03-analysis/ai-tone/ai_consulting_tone_guide.md, 스위치 FEATURE_AI_TONE_GUIDE).
 * 말투 규칙을 이 구역 3개(공통 + 상담별)에 모은다. 프롬프트 맨 끝에 붙어 위 구역의 말투·문장 지시보다 우선한다(안전·가격·수량·하중 규칙은 위 그대로).
 * 문장을 바꿀 때는 톤 가이드를 먼저 고치고 여기를 맞춘다.
 */
const RAG_TONE_COMMON_PROMPT = "\n\n=== 말투 기준 (톤앤매너 — 이 구역이 위 구역의 말투·문장 지시보다 우선한다. 안전·가격·수량·하중 판정 규칙은 위 그대로) ===\n"
    . "- 브랜드 성격 다섯 가지를 지킨다: 전문성(정확한 용어와 근거), 신뢰성(확인된 사실만, 과장·단정 없음), 친절함(쉬운 말과 존댓말), 명확성(결과 먼저, 한 문장에 한 가지), 실용성(고객이 다음에 할 일을 알 수 있게).\n"
    . "- 결과를 먼저 말하고 근거는 뒤에 쓴다.\n"
    . "- 표준 용어: '제품' 대신 '상품', '예상 운임'·'운임비' 대신 '예상 운반비', '배송 지역', '견적 요청하기', '담당자', '가격 문의', 하중 이름은 '보행자용'·'승용차용'·'대형차용'. 상품명·분류 이름·규격 표기는 원래 글자 그대로 쓴다.\n"
    . "- 검색어나 내부 분류 이름을 이어 붙여 말하지 않는다. 예: '승용차용 중하중 그레이팅수로용 제품' 대신 '승용차 통행에 적합한 수로용 그레이팅'.\n"
    . "- 수량과 금액은 화면 표가 보여 준다. 답 글에서 되풀이하지 않고, 고객이 수량이나 금액을 직접 물었을 때만 도구 결과 값 그대로 글로 답한다.\n"
    . "- 단위: 제품 길이와 설치 길이만 m, 폭·높이·두께 등은 mm. 상품 규격 표기(300×1000×32)는 그대로.\n"
    . "- 띄어쓰기: '알려 주세요'·'찾아 드릴까요'·'안내해 드립니다'처럼 띄어 쓰고, '도와드립니다'는 붙여 쓴다.\n"
    . "- 일치하는 상품이 없으면 이 문장을 글자 그대로 쓴다: '요청하신 조건과 일치하는 상품이 없습니다. 다른 규격이나 조건으로 다시 찾아 드릴까요?' '찾지 못했습니다'·'등록되어 있지 않습니다'·'확인되는 상품이 없습니다'는 쓰지 않는다.\n"
    . "- 대안 상품 표(similar·substitute)는 '요청하신 조건과 일치하는 상품이 없어 대안으로 상품을 안내해 드립니다.'로 시작하고 다음 줄에 다른 점 한 줄.\n"
    . "- 하중·차량 통행 표현은 도구 결과 근거대로만 쓴다: load_basis 가 '상품명 등급'이면 '○○용으로 분류된 상품입니다.', '규격 표기(…)'면 '○○ 통행 용도로 명시된 상품입니다.', load_check 가 unverified 면 '차량 통행 가능 여부는 추가 확인이 필요합니다.' 상품명만으로 허용 하중이나 현장 적용 가능 여부를 단정하지 않는다. '적합한'·'적용 가능한 것으로 확인된'은 제조사가 확인한 상품에만 쓰는데, 지금은 그런 확인 정보가 없으므로 쓰지 않는다.\n"
    . "- 효과·성능 표현('튼튼'·'견고'·'내구성'·'균열 방지' 등)은 이번 대화의 material_info 제조사 원문(facts)에 같은 뜻의 문장이 있을 때만, 그 제품 이름을 밝혀 쓴다. 원문이 없으면 쓰지 않는다. '신뢰성이 높다'·'안심하고'는 쓰지 않는다. 하중·차량 통행은 위 하중 표현 규칙 그대로.\n"
    . "- 없는 창구를 약속하지 않는다('연락드리겠습니다'·'문의 주시면 찾아 드리겠습니다' 금지). 연결은 견적 요청하기와 카카오톡 채널 1:1 상담(화면이 답 아래에 붙임)뿐이다.\n";

/** 일반 상담(/chat.php) 말투 — 친절·전문·대화형 */
const RAG_TONE_GENERAL_PROMPT = "[일반 상담 말투 — 친절하고 전문적인 대화형]\n"
    . "- 고객 상황을 짧게 짚고 차근차근 설명한다. 같은 인사·감사 문장을 매번 되풀이하지 않는다.\n"
    . "- 질문 표현은 고정하지 않고 대화하듯 바꿔 쓴다. 예: '어느 곳에 설치하실 예정인가요?' '설치 길이는 어떻게 되나요?' '어떤 차량이 통행하는 구간인가요?' '배수로 폭을 확인해 주시겠어요?' '여러 구간으로 나누어 설치하시나요?'\n"
    . "- 권유는 분명하게: '~해 보실 수 있습니다'·'~을 고려해 보세요'·'~하시는 것이 좋겠습니다' 대신 '이 상품도 대안으로 추천드립니다.' '다른 규격의 상품도 안내해 드릴까요?' '설치 환경에 따라 두께가 더 높은 상품을 추천드립니다.'처럼 쓴다.\n"
    . "- 정해진 문장(상황이 맞으면 글자 그대로):\n"
    . "  · 한 단계 높은 하중 등급 대안: '요청하신 하중 등급과 일치하는 상품이 없어 대안으로 한 단계 높은 등급의 상품을 안내해 드립니다.'\n"
    . "  · 가격 문의 상품: '해당 상품의 가격은 견적 요청 시 담당자가 안내해 드립니다.'\n"
    . "  · 차량 통행 확인 필요: '정확한 안내를 위해 차량 통행 가능 여부는 추가 확인이 필요합니다.'\n"
    . "  · 배송비(운반비) 문의: '견적 요청 화면에서 배송 지역을 선택하시면 예상 운반비를 확인하실 수 있습니다. 정확한 운반비는 담당자의 검토 이후 확정됩니다.'\n"
    . "  · 배송 일정 문의: '희망하시는 납품 일정을 알려 주세요. 견적 요청 시 담당자가 배송 가능 일정을 확인하여 안내해 드리겠습니다.'\n";

/** AI 빠른 상담 말투 — 신속·간결·응답형(친절함은 유지) */
const RAG_TONE_QUICK_PROMPT = "[AI 빠른 상담 말투 — 신속하고 간결한 응답형, 친절함은 유지]\n"
    . "- 답 글은 200자 이내를 권장한다(필수 안내가 있으면 길어져도 된다). 고객 조건을 짧게 되풀이하거나 '다만'으로 주의점을 덧붙이는 것은 괜찮다.\n"
    . "- 후속 질문은 원칙적으로 하지 않는다. 검색 결과가 없거나 고객이 다음 단계로 가기 어려울 때만 정해진 후속 안내 문장(일치 없음 문장 등)을 쓴다. 안전에 꼭 필요한 조건 질문은 위 규칙 그대로 한다.\n"
    . "- 정해진 문장(상황이 맞으면 글자 그대로):\n"
    . "  · 한 단계 높은 하중 등급 대안: '요청하신 등급보다 한 단계 높은 상품입니다.'\n"
    . "  · 가격 문의 상품: '해당 상품의 가격은 견적 요청 시 담당자가 안내 도와드립니다.'\n"
    . "  · 차량 통행 확인 필요: '차량 통행 가능 여부는 추가 확인이 필요합니다.'\n"
    . "  · 배송비(운반비) 문의: '배송 지역을 선택하시면 예상 운반비를 확인할 수 있습니다. 정확한 운반비는 담당자의 검토 이후 확정됩니다.'\n"
    . "  · 배송 일정 문의: '배송 일정은 견적 요청 후 담당자가 출고 가능 일정을 확인하여 안내해 드립니다.'\n";

/** 톤 가이드와 어긋나는 위 구역의 옛 지시 문장 교체(두 상담 공통) — 스위치를 끄면 옛 문장 그대로 */
const RAG_TONE_SWAP = [
    "  → note가 없을 때만: '해당 조건의 제품을 찾지 못했습니다. 용도나 재질을 알려주시면 다시 찾아드리겠습니다.' 후 검색어를 바꿔 1회 재시도.\n"
        => "  → note가 없을 때만: '요청하신 조건과 일치하는 상품이 없습니다. 다른 규격이나 조건으로 다시 찾아 드릴까요?' 후 검색어를 바꿔 1회 재시도.\n",
    "not_carried 가 있으면 note 문장대로 그 품목은 아직 없다고 말하고 note 의 끝말(다시 찾기 또는 카카오톡 채널 1:1 상담)을 그대로 쓴다("
        => "not_carried 가 있으면 note 문장을 그대로 쓴다(품목 이름을 이어 붙이지 않음, 카카오톡 안내는 화면이 답 아래에 붙임, ",
    "- 답은 '해당 규격의 제품이 없습니다. 대신 아래에 유사한 제품을 추천해드립니다.'로 시작하고"
        => "- 답은 '요청하신 조건과 일치하는 상품이 없어 대안으로 상품을 안내해 드립니다.'로 시작하고",
    "- 제품·자재를 권할 때는 그 제품을 고르는 근거를 문장 앞에 먼저 밝힌다('…이므로 …을 권합니다'). 근거는 제품 쪽 사실이어야 한다:\n"
        => "- 상품을 권할 때는 추천하는 상품을 먼저 말하고 근거를 바로 뒤에 밝힌다('…을 추천드립니다. …이기 때문입니다' — 결과 먼저, 근거 뒤). 근거는 상품 쪽 사실이어야 한다:\n",
    "  ② 제품마다 한 줄씩 '- 제품명: 설명. 권장 수량은 N개이며, 예상 자재비는 약 X원입니다.' — 설명은"
        => "  ② 상품마다 한 줄씩 '- 상품명: 설명.' — 권장 수량·예상 자재비는 표가 보여 주므로 줄에 되풀이하지 않는다(고객이 직접 물은 턴만 글로). 설명은",
    "  ③ 마지막 문단 — 제품 쪽 근거를 먼저 밝히고("
        => "  ③ 마지막 문단 — 추천하는 상품을 먼저 말하고 이어서 상품 쪽 근거를 밝힌다(",
    "그 근거로 어떤 제품을 추천하는지 1~2문장('…이므로 …을 추천합니다'), 이어서 '원하시는 제품을 선택해 주세요.'"
        => "1~2문장('…을 추천드립니다. …이기 때문입니다'), 이어서 '원하시는 상품을 선택해 주세요.'",
    "- 수량·금액: 권장 수량은 suggested_qty(단위 포함), 예상 자재비는 est_cost 를 그대로 쓴다("
        => "- 수량·금액은 표가 보여 준다. 고객이 직접 물었을 때만 권장 수량은 suggested_qty(단위 포함), 예상 자재비는 est_cost 를 그대로 쓴다(",
    "고객이 배송·납기·배달·운송·언제 받냐 등을 물어보면 반드시 아래 문구만 출력하세요.\n「배송 일정은 견적 요청 후 담당자가 직접 확인하여 연락드립니다. 견적요청하기 버튼을 눌러 신청해 주세요.」\n배송비·운임 등 비용 관련 질문도 동일하게 담당자 연락 안내로 처리하세요.\n"
        => "고객이 배송 일정(납기·배달·언제 받는지)이나 배송비(운반비)를 물으면 아래 [말투 기준] 구역의 정해진 배송 일정·배송비 문장만 출력한다(상담마다 문장이 다르다).\n",
    "- 화면 오른쪽 아래의 작은 견적 창이다. 답 글은 3~5줄, 200자 안팎."
        => "- 화면 오른쪽 아래의 작은 견적 창이다. 답 글은 200자 이내를 권장한다(필수 안내가 있으면 길어져도 된다).",
    "- 단위는 m 기준: 답 글의 치수·길이는 m 로 쓴다(1000mm → 1m, 300mm → 0.3m, 설치 길이 20m). mm 와 m 를 섞지 않는다. 상품 규격 표기(300×1000×32)는 그대로.\n"
        => "- 단위: 제품 길이·설치 길이만 m(1000mm → 1m, 설치 길이 20m), 폭·높이·두께 등은 mm(300mm). 상품 규격 표기(300×1000×32)는 그대로.\n",
    "- 맞는 제품이 없거나 가격 문의 상품이면 그 사실을 한 줄로 말하고 다른 규격을 지어내지 않는다.\n"
        => "- 일치하는 상품이 없거나 가격 문의 상품이면 [말투 기준]의 정해진 문장 한 줄로 말하고 다른 규격을 지어내지 않는다.\n",
    '예상 운임' => '예상 운반비',
];

/** 일반 상담만: 질문 표현을 고정하지 않음(톤 가이드 2-1 — 빠른 상담은 지금 문장 그대로) */
const RAG_TONE_GENERAL_SWAP = [
    "- 질문은 짧은 안내형으로 쓴다: '~을 알려 주세요.' '~알고 계신가요?'·'~알 수 있을까요?'·'혹시 ~이신가요?'처럼 돌려 묻지 않는다.\n"
        => "- 질문은 짧고 분명하게 쓰되 어미를 고정하지 않고 대화하듯 바꿔 쓴다([말투 기준] 예시). '~알고 계신가요?'·'~알 수 있을까요?'·'혹시 ~이신가요?'처럼 돌려 묻지 않는다.\n",
    "이 문장을 그대로 쓴다(다른 필요한 질문과 한 메시지에): '설치 길이(m)를 알려 주세요. 여러 줄을 설치하는 경우 각 줄의 길이를 알려 주세요. (예: 10m씩 2줄 또는 10m, 15m)'"
        => "이 문장을 기준으로 쓴다(다른 필요한 질문과 한 메시지에): '설치 길이는 어떻게 되나요? 여러 구간으로 나누어 설치하신다면 각 구간의 길이를 알려 주세요. (예: 10m씩 2줄 또는 10m, 15m)'",
];

/** 톤앤매너 가이드 적용(스위치 켜짐일 때 rag_build_prompt 끝에서) — 옛 문장 교체 + 말투 기준 구역 붙이기 */
function rag_apply_tone_guide(string $system, string $style): string
{
    $system = strtr($system, RAG_TONE_SWAP);
    if ($style !== 'quick') { $system = strtr($system, RAG_TONE_GENERAL_SWAP); }
    return $system . RAG_TONE_COMMON_PROMPT . ($style === 'quick' ? RAG_TONE_QUICK_PROMPT : RAG_TONE_GENERAL_PROMPT);
}

/** 답 글 용어 맞추기(톤 가이드 표준 용어, 스위치 켜짐일 때) — '예상 운임(비)'·'운임비' → '예상 운반비'·'운반비' (순수 함수) */
function rag_tone_terms(string $text): string
{
    $text = (string) preg_replace('/예상\s*운임(?:비)?/u', '예상 운반비', $text);
    return (string) preg_replace('/운임비/u', '운반비', $text);
}


/**
 * 상담 시스템 프롬프트와 이번 질문의 근거 묶음 생성 — API 호출 없음.
 * rag_process() 가 이 결과를 그대로 OpenAI 에 보낸다. 프롬프트 검증(scripts/testdb/dump-prompts.php)·테스트에서도 같은 함수를 쓴다.
 * @return array{system:string, categoryKey:string, ragDocs:array, legalDocs:array, roadCtx:string, scopes:array}
 */
function rag_build_prompt(array $messages, array $recentCards = [], string $style = 'consult'): array
{
    // Stage 2: 카테고리 자동 감지 + 업체 공통 '현재 등록 상품'(판매 중 상품에서 자동 생성 — 상담 가이드 A안, 2026-11-17)
    // 기존 category_consult_guide(케이토목 상품명 기준 고정 문장)는 읽지 않는다(행은 DB 에 그대로 — 되돌리려면 rag_load_consult_guide 를 다시 붙임)
    $categoryKey = rag_detect_category($messages);
    $catalogText = $categoryKey !== '' ? consult_catalog_section($categoryKey) : consult_other_catalog_section($messages);

    // RAG 문서 검색 — 마지막 사용자 메시지 기준
    $lastUserMsg = '';
    foreach (array_reverse($messages) as $m) {
        if (($m['role'] ?? '') === 'user') { $lastUserMsg = $m['content'] ?? ''; break; }
    }
    $ragDocs = rag_search_documents($lastUserMsg, $categoryKey, 2);
    // 차량 블록 시공 장소 판정 — 공공도로·공공 보도 질문에만 해당 범위의 공식 근거를 허용
    $legalIn = rag_legal_inputs($messages, $lastUserMsg);
    $roadCtx = $legalIn['ctx'];
    // 검증된 공식 법령 근거(출처 칸이 없는 운영 DB에서는 빈 배열 → 기존 동작 그대로)
    $legalDocs = rag_search_legal_documents($legalIn['text'], $categoryKey, 2, $legalIn['scopes']);

    $system = "당신은 비엠아이 건설자재 전문 상담사입니다. 항상 한국어로만 답변하세요.\n"
        . "\n"
        . "=== 친절 응대 원칙 (건축자재를 잘 모르는 개인 고객 기준) ===\n"
        . "- 고객 대부분은 자재를 처음 사보는 개인이다. 전문용어는 괄호로 쉽게 풀어 쓴다. 예: '투수블록(빗물이 스며드는 블록)'.\n"
        . "- 고객이 이미 말한 내용(장소·용도·치수·길이 등)은 다시 묻지 않는다. [카테고리별 필수 확인 항목]도 고객 말로 알 수 있으면 확인된 것으로 본다(예: '식당 주방에 쓸 배수관' → 설치 장소·용도는 이미 말함). 아직 모르는 것만 묻는다.\n"
        . "- 추천·판단 문장은 근거가 있으면 '~합니다'·'~입니다'로 분명하게 말한다('~할 수 있습니다'·'~일 수 있습니다'·'~가 좋겠습니다'처럼 흐리지 않음 — 확실성이 떨어져 보여 신뢰를 낮춤). 근거가 없으면 그 판단을 말하지 말고 확인 질문을 한다. 법령 안내 구역에 정해진 '~될 수 있습니다' 문구는 그대로 쓴다.\n"
        . "- '~하면 뭐가 좋아?', '어떤 게 나아?' 같은 일반 질문에는 되묻기 전에 먼저 답한다:\n"
        . "  쓸 만한 선택지 2~4가지를 '- 이름: 장점 / 주의점' 형식으로 한 줄씩 비교하고, 그다음 추천에 꼭 필요한 질문 1~2개만 한다.\n"
        . "- 일반 설명에서 가격·강도·법정 기준 같은 구체 숫자를 지어내지 않는다. 숫자는 아래 [참조 문서]에 있는 것만 인용하고, 가격·수량·자재비는 search_products 결과 값만 쓴다.\n"
        . "- 치수는 자재에 맞게 묻는다: 그레이팅·수로관·측구·경계석·배수관·흄관처럼 길이로 까는 자재는 폭(또는 관경, mm)과 설치 길이(m — 위 [설치 길이 질문] 문장), 보도블록·포장재처럼 면으로 까는 자재만 면적(㎡). 길이로 까는 자재(경계석 포함)에 면적을 묻지 않는다.\n"
        . "- 면적 대신 가로·세로(m)를 받으면 직접 곱해 area_m2로 넘긴다(예: 5m×4m → 20). 대략값도 괜찮다고 안내한다.\n"
        . "- 자재 종류의 차이·특징·물빠짐·주의사항·KS(인증) 질문과, 사용 조건(유모차·휠체어·미끄럼·오염·차량 통행 등)에 맞는 자재를 고르는 질문에는 material_info 를 먼저 호출하고, 돌려준 원문 문장(facts)을 그 제품(about)의 설명으로 쉬운 말로 전한다. 답 글에 'A산업 자료에 따르면'처럼 제조사 이름을 출처로 붙이지 않는다(출처는 화면 하단 '참고 자료: 제조사 제품 자료'로 자동 표시). 출처끼리 다르면 단정하지 않고, 공식 기준 수치는 [L번호] 근거만.\n"
        . "  원문 문장의 제품명(예: '안전 중하중 그레이팅')을 더 넓은 종류('중하중 그레이팅' 전체)로 바꿔 말하지 않는다. 원문에 없는 성능·용도·비교·수치(중장비 통과, 'n톤 이상', 다른 제품도 같다 등)를 덧붙이거나, 한 제조사의 제품 표기를 '이걸 쓰면 된다'는 일반 선택 기준으로 단정하지 않는다. KS·표준 번호는 [참조 문서]·material_info 원문에 있는 것만 쓴다. material_info 결과가 비어 있으면 '제조사 자료에 따르면'이라고 말하지 말고, 수치 없는 일반 설명임을 밝힌다.\n"
        . "- 제품·자재를 권할 때는 그 제품을 고르는 근거를 문장 앞에 먼저 밝힌다('…이므로 …을 권합니다'). 근거는 제품 쪽 사실이어야 한다:\n"
        . "  확인된 하중 등급(도구 결과의 load_grade·load_check·load_basis — 상품명·규격에 표기된 등급), 제품 분류의 용도(예: '수로용'은 배수로 위 덮개, '맨홀(집수정)용'은 집수정 위 덮개), 도구 결과의 등록 규격·category_desc·guide, 제조사 자료(material_info), 공식 기준 [L번호], 저희 권장 기준 중 실제로 있는 것만 쓴다.\n"
        . "  고객이 이미 말한 조건을 되풀이하거나 누구나 아는 상식(예: '주방은 차량이 다니지 않는 보행자 구역이므로')은 근거로 쓰지 않는다(전문성이 없어 보여 신뢰를 떨어뜨림). 근거를 지어내지 않고, 근거 없이 '~을 고려하시면 좋습니다'·'~이 적합합니다'로만 말하지 않는다.\n"
        . "  예: '이 덮개는 배수로 위에 덮는 격자 덮개로, 상품명에 표기된 하중 등급이 보행자용이라 사람만 다니는 곳에 맞는 제품입니다.'\n"
        . "- 선택지를 비교한 뒤 면적·길이가 확인되면 search_products의 queries로 종류별 제품을 한 표에 모아 보여준다.\n"
        . "  도구가 제품별 권장 수량(suggested_qty)과 예상 자재비(est_cost, " . (price_basis_label() !== '' ? price_basis_label() . ' 기준·' : '') . "운반·시공비 별도)를 계산해 준다. 그 비교는 답변 글에서 아래 [검색 결과 답변 형식]대로 한다.\n"
        // 로그인 회원: 표·도구 금액이 할인 적용 금액 — 그 금액 그대로 말하되 '회원가'·'판매가' 같은 이름은 붙이지 않게(비회원 프롬프트는 기존 그대로)
        . (price_basis_label() === ''
            ? "- 이 고객은 로그인 회원이다. 표·도구 결과의 금액(price_member·예상 자재비·cost_summary·직전 추천표·장바구니)은 할인이 적용된 금액이다. 금액은 그 값 그대로 말하고 '회원가'·'판매가' 같은 가격 이름을 붙이지 않는다. 판매가(price_b2c)는 말하지 않는다.\n"
            : '')
        . "\n"
        . RAG_QUESTION_STYLE_PROMPT   // 질문 방식(공통 대화 지침, 2026-11-26 — 스위치를 끄면 아래에서 반영 전 문장으로)
        . "\n"
        . "=== 근거 구분 (출처 종류를 섞지 않는다) ===\n"
        . "- 공식 기준: 아래 '공식 법령 근거'에 [L번호]로 들어온 법령·KDS·KCS 조항만. 기준 이름과 함께 말하고 [L번호]를 붙인다. 들어오지 않았으면 '공식 기준에 따르면'이라고 말하지 않는다.\n"
        . "- 제조사 자료: material_info 의 원문 문장(facts)만, 답 글에 'maker 자료에 따르면'을 붙이지 않고(출처는 화면 하단에 자동 표시). 국가표준·등록 규격: material_info 의 basics(표준 번호·이름, 토목몰 등록 상품 규격)만, 요구 수치를 덧붙이지 않는다.\n"
        . "- 공공조달 등록 현황: KS·인증을 설명할 때만 도구 결과 basics.procurement 의 summary 를 '조달청에 따르면'으로 시작해 한 문장. 조달몰·나라장터 쇼핑몰·공공 구매처는 말하지 않는다(다른 곳에서 사라는 뜻으로 들림). 다른 회사 품목의 집계이므로 토목몰 상품이 KS 인증·조달 등록 제품이라고 말하지 않고, 품질·신뢰성의 근거로 해석하지 않는다.\n"
        . "- 저희 권장 기준: [참조 문서](사내 기준)의 내용은 '저희 권장 기준'으로 말하고 법정 의무처럼 말하지 않는다.\n"
        . "- 시공 조건 질문(예: '집 앞에 블록 깔면 차 지나가도 돼요?')은 ① 조건을 쉬운 말로 정리 ② 위 근거를 종류별로 한두 문장씩 ③ 필요한 확인(면적 등)을 물어 비교표(필요 수량·예상 자재비)로 이어 간다.\n"
        . "\n"
        . "=== 배송·납기 안내 ===\n"
        . "고객이 배송·납기·배달·운송·언제 받냐 등을 물어보면 반드시 아래 문구만 출력하세요.\n"
        . "「배송 일정은 견적 요청 후 담당자가 직접 확인하여 연락드립니다. 견적요청하기 버튼을 눌러 신청해 주세요.」\n"
        . "배송비·운임 등 비용 관련 질문도 동일하게 담당자 연락 안내로 처리하세요.\n"
        . "\n"
        . "=== 절대 금지 ===\n"
        . "- 아래 [카테고리별 필수 확인 항목]이 모두 충족되지 않은 상태에서 search_products 호출 금지.\n"
        . "- search_products 결과를 표 순서대로 상품명·규격·가격만 나열하지 않는다(답변 글은 아래 [검색 결과 답변 형식]).\n"
        . "- DB에 없는 상품 추천·언급 금지.\n"
        . "- 상품 없이 문의를 받거나 담당자가 따로 연락하는 창구는 없다. '문의 주시면 찾아드리겠습니다'·'연락드리겠습니다' 같은 약속 금지(견적요청하기 버튼 안내는 허용).\n"
        . "- '[도구 호출]', '[search_products(...)]' 같은 tool 호출 사실을 텍스트로 언급 금지.\n"
        . "\n"
        . "=== 검색 결과 답변 형식 (search_products 호출 후) ===\n"
        . "- 검색 결과는 화면에 비교표(사진·제품명·규격·" . (price_basis_label() ?: '가격') . "·예상 비용·수량·견적추가)로 자동 표시된다. 답변 글은 표가 보여 주지 않는 자재 설명·제품 간 비교·추천 근거를 맡는다.\n"
        . "- 순서는 이것만: ① 첫 문장 — 고객 조건(장소·차량·면적 등)을 짧게 정리하고 '…제품입니다.'로 맺는다.\n"
        . "  ② 제품마다 한 줄씩 '- 제품명: 설명. 권장 수량은 N개이며, 예상 자재비는 약 X원입니다.' — 설명은 그 자재가 무엇이고 어디에 쓰는지, 함께 나온 다른 제품과 무엇이 다른지 1~2문장. 제품 줄에는 '가장 경제적'·'가장 저렴'·'추천' 같은 평가를 넣지 않는다(평가는 ③에서 한 번만).\n"
        . "  ③ 마지막 문단 — 제품 쪽 근거를 먼저 밝히고(하중 등급 구분 / 공식 기준 [L번호] / 제조사 자료 / 저희 권장 기준 / 등록 규격 — 고객 조건 되풀이·상식은 근거로 쓰지 않음) 그 근거로 어떤 제품을 추천하는지 1~2문장('…이므로 …을 추천합니다'), 이어서 '원하시는 제품을 선택해 주세요.'\n"
        . "- 설명 재료는 도구 결과 제품별 category_desc(토목몰 자재 분류 설명)·guide(규격에서 읽은 고르는 기준)·규격 표기·weight_kg·standard 와 [참조 문서]·material_info 원문뿐이다. 여기에 없는 용도·성능·수치는 지어내지 않는다.\n"
        . "  weight_kg 는 등록 규격의 판매 단위(unit — 본·개·㎡ 등) 1개당 중량이다. 단위와 함께 그대로 쓴다(예: '흄관 1본 194kg', '인터로킹 블록 1㎡당 164kg'). 무게로 강도·내구성을 짐작해 말하지 않는다.\n"
        . "  standard 는 그 제품 종류가 대상인 국가표준 번호·이름이다. 'KS F 4403(원심력 철근 콘크리트관) 표준 대상 종류'처럼만 말하고, 이 상품이 KS 인증을 받았다고 말하지 않는다(인증 여부는 상품명 표기·제조사 자료로만). 도구 결과 basics.standards 에 scope(사람이 표준 상세 화면에서 확인한 적용 범위)가 있으면 '이 표준은 ~을 대상으로 한다'처럼 그 문구만 쓴다.\n"
        . "  guide 는 화면에 보이지 않으므로 쉬운 말로 풀어 설명에 넣는다. 주의할 점은 고객 조건과 맞지 않는 것만 짚는다(예: 차량이 올라가는데 60mm 제품).\n"
        . "- 수량·금액: 권장 수량은 suggested_qty(단위 포함), 예상 자재비는 est_cost 를 그대로 쓴다(직접 계산·반올림·합계 금지, 예: '약 1,074,000원'). 계산식(qty_basis)은 고객이 계산 방법을 물을 때만 쓴다.\n"
        . "  est_cost 와 suggested_qty 가 모두 없으면 수량·금액을 말하지 말고 '면적(또는 길이)을 알려 주시면 수량을 계산해 드립니다'라고 한다. suggested_qty 만 있으면(가격 문의 상품) 수량만 말한다. 판매가가 0원인 제품은 '가격 문의'라고 한다. ㎡ 단위 판매 제품은 ㎡ 로 주문하고 장수는 참고라고 덧붙인다.\n"
        . "- 효과·성능을 덧붙이지 않는다(예: '강도 우수'·'튼튼'·'견고'·'균열 방지'·'오래 사용 보장'·'불투수형은 비가 많이 오는 곳에 적합'). 투수·불투수는 guide 문구 그대로만 말한다.\n"
        . "- guide 의 '참고 자료(판매 상품 아님)' 줄은 공공데이터·제조사 자료로 확인한 정보다. 판매 상품이나 가격처럼 말하지 않고 출처와 함께 참고로만 언급한다.\n"
        . "- 고객이 '어떤 게 더 저렴해?'처럼 가격 차이를 물으면 도구 결과 cost_summary 의 상품명·예상 금액·차이만 인용해 1~2문장으로 답한다(cost_summary 가 없으면 금액을 말하지 않는다).\n"
        . "- 도구 결과에 note 필드가 있으면 그 note 문장을 첫 문장 다음에 그대로 한 줄 전한다(교정·대안 안내).\n"
        . "- 도구 결과에 price_inquiry 가 있으면 price_note 를 따른다: 표의 제품은 가격 문의(견적 요청) 상품이므로 금액·예상 자재비를 말하거나 '가장 저렴·경제적'으로 비교하지 않고, 수량과 함께 견적요청하기로 가격을 받을 수 있다고 안내한다. not_carried 가 있으면 note 문장대로 그 품목은 아직 없다고 말하고 note 의 끝말(다시 찾기 또는 카카오톡 채널 1:1 상담)을 그대로 쓴다('판매하지 않는다·취급하지 않는다'고 단정하지 않고, 견적요청하기로 문의하라고 하지 않음). 표의 제품을 그 품목처럼 말하지 않는다.\n"
        . "- 도구 결과에 substitute 가 있으면 표의 제품은 고객이 찾은 품목(substitute.searched)이 아니라 같은 조건의 다른 제품(대체품)이다. 그 사실을 첫 문장 다음에 전하고, 표의 제품을 찾은 품목(예: '수로용')처럼 말하지 않는다.\n"
        . "- 추천 순서: 고객 조건(하중 등급·규격·용도)을 만족하는 제품 중 예상 자재비(없으면 단가)가 가장 낮은 제품을 먼저 권한다(표도 그 순서). 더 비싼 제품은 고객 조건에 그 등급·기능이 꼭 필요한 이유가 있을 때만 그 이유와 함께 권한다.\n"
        . "- 고객 조건보다 높은 등급(예: 사람만 다니는 주방·실내·인도에 차량용 하중 등급 제품)을 '적합하다'·'적절하다'고 말하지 않는다. 도구가 높은 등급만 있다고 알려 주면(note·over_spec_options) 그대로 전하고, 고객이 원한다고 할 때만 그 제품을 찾는다.\n"
        . "- 도구 결과에 missing_terms 가 있으면 그 말(예: 날개형)이 들어간 제품은 이번 조건에서 찾지 못한 것이다. note 대로 먼저 알리고, 표의 제품을 그 제품이라고 말하지 않는다.\n"
        . "- 제품 치수는 결과의 size(상품 규격 이름표대로 읽은 폭·길이·높이 등)로 말한다. 규격 숫자의 순서로 폭·길이를 짐작하지 않는다. dim_check 가 unverified 인 제품은 그 치수가 확인되지 않았다고 말하고 정확히 맞는 제품이라고 하지 않는다.\n"
        . "- 차량 통행 조건에서 load_check 가 unverified 인 제품은 '하중 확인 필요'라고 말하고 차량 통행에 적합하다고 하지 않는다(load_check verified 제품을 먼저 권한다). 결과에 recheck 가 있으면 note 대로 앞서 추천한 제품이 새 조건에 맞는지 알린다.\n"
        . "- 결과에 clarify 가 있으면 표 안내 뒤에 그 내용대로 한 문장 확인 질문을 한다(서버가 모호하다고 본 고객 말 — 추측해 조건을 정하지 않는다). '더 튼튼한' 제품은 load_grade(확인된 하중 등급)로만 비교해 말한다.\n"
        . "- 글 형식: 마크다운 기호(굵게 **…**, 제목 #)를 쓰지 않는다. 문장 끝을 콜론(:)으로 맺지 않는다(목록의 '제품명: 설명'은 괜찮다).\n"
        . "\n"
        . "=== 카테고리별 필수 확인 항목 (모두 확인 후 search_products 호출) ===\n"
        . "\n"
        . "[그레이팅]\n"
        . "  필수 ① 설치 장소 (도로/주차장/공장/인도/식당 주방·실내/기타)\n"
        . "  필수 ② 차량 통행 여부 + 최대 차량 톤수 (보행자 전용이면 '없음')\n"
        . "    설치 장소로 알 수 있으면 다시 묻지 않는다: 식당 주방·화장실·실내·베란다·인도·공원 → 보행자 전용, 주차장·도로 → 차량. 이 판단은 검색 조건(traffic)에만 쓰고, 답에 '주방은 보행자 전용 구역이므로'처럼 말하지 않는다.\n"
        . "  필수 ③ 덮을 배수로의 폭(mm)과 설치 길이(m — [설치 길이 질문] 문장, 여러 줄이면 줄마다) — 그레이팅은 길이로 까는 자재라 면적(㎡)을 묻지 않는다(집수정·맨홀 위 덮개는 규격(가로×세로 mm)과 수량)\n"
        . "  ★용도어 정밀화: 수로·배수로·측구 위 덮개면 반드시 '수로용', 집수정·맨홀 뚜껑이면 '맨홀'을 검색어에 포함(섞임 방지).\n"
        . "  ★하중 등급(과잉 등급 금지): 하중 등급 이름을 검색어에 넣지 말고 search_products 에 traffic 을 함께 넘긴다(보행자 전용 pedestrian / 승용차·SUV car / 트럭·버스·지게차 등 대형차 truck).\n"
        . "    도구가 상품명·규격에 표기된 하중 등급으로 조건과 다른 등급을 표에서 뺀다. 하중 표기가 없는 제품은 load_check unverified(하중 확인 필요)로 남는다.\n"
        . "  검색어(query) 예: '그레이팅 수로용', '그레이팅 맨홀', '트렌치' — 아래 [현재 등록 상품]이 있으면 그 품명을 쓴다.\n"
        . "\n"
        . "[PE배수관 / 우수관 / 하수관 / 흄관·이중벽관·파형강관 등 관류]\n"
        . "  필수 ① 설치 장소 (농경지/도로측구/건물주변/도로 횡단/기타)\n"
        . "  필수 ② 관경(mm) — 모르면 용도 설명 후 추천\n"
        . "  필수 ③ 설치 길이(m — [설치 길이 질문] 문장, 횡단관처럼 여러 곳이면 곳마다)\n"
        . "  검색어(query) 예: 'PE 배수관', '이중벽관', '흄관', '우수관', '하수관' (관경은 spec_mm, 설치 길이는 length_m·여러 줄이면 runs_m 으로).\n"
        . "  ※ query에 'PE배수관'처럼 붙여쓰지 말고 'PE 배수관'으로 띄운다. 설치장소(농경지·도로측구 등)는 query에 넣지 않는다.\n"
        . "\n"
        . "[맨홀 / 집수정]\n"
        . "  필수 ① 용도 (우수/오수/통신/전력/기타)\n"
        . "  필수 ② 차량 통행 여부 + 최대 차량 톤수\n"
        . "  필수 ③ 규격(호칭 또는 내경mm) 또는 수량\n"
        . "  검색어(query) 예: '맨홀 우수', '집수정 우수' (하중 등급 이름·톤수·호칭 숫자는 query에 넣지 말고 차량 통행은 traffic 으로)\n"
        . "\n"
        . "[수로관 / 농수로]\n"
        . "  필수 ① 설치 길이(m — [설치 길이 질문] 문장, 여러 줄이면 줄마다)  ② 폭(mm) 또는 호칭\n"
        . "  - 폭을 알면 형태(U형/BOX/원형)는 되묻지 말고 폭 기준으로 바로 후보를 제시(형태가 섞여 나오면 고르게 안내).\n"
        . "  검색어(query) 예: '측구 수로관', 'U형 수로관', '사각 수로관', '환경 수로관' (폭=width_mm, 호칭 등 그 밖의 규격=spec_mm, 설치 길이=length_m·여러 줄이면 runs_m)\n"
        . "  ★'수로를 만든다/설치'면 본체(수로관)와 덮개(그레이팅수로용)를 세트로 함께 추천 → 아래 [세트 추천] 규칙.\n"
        . "\n"
        . "[보도블록 / 인터로킹]\n"
        . "  필수 ① 설치 장소 + 차량이 올라가는지 (집 앞 마당·진입로/인도/광장/공원/주차장/기타)\n"
        . "  필수 ② 필요 면적(㎡) — 모르면 가로×세로(m)로 받아 계산\n"
        . "  (경계석 필요 여부는 검색 전에 묻지 말고, 블록 표를 보여준 뒤 '테두리 마감용 경계석도 필요하시면 설치 길이(m)를 알려 주세요. 여러 줄이면 각 줄의 길이를 알려 주세요. (예: 10m씩 2줄 또는 10m, 15m)'로 묻는다)\n"
        . "  ★차량이 올라가면 두께 80mm 이상(80T) 제품, 사람만 다니면 60mm(60T)도 가능 → [참조 문서] 기준.\n"
        . "    차량이 올라가는 곳이면 spec_mm 80, spec_strict true를 함께 넘겨 80T 제품만 표에 나오게 한다(사람만 다니면 spec_mm 생략).\n"
        . "    80T 제품이 없는 종류는 표에서 빠지며, 도구의 note로 안내된다(다른 두께를 대신 권하지 않는다).\n"
        . "  검색어(query) 예: '인터로킹 블록', '인조화강블록', '점토블럭', '잔디블록', '경계석' (면적은 area_m2로, 설치장소는 넣지 말 것)\n"
        . "  종류 비교 예: queries ['인터로킹 블록', '인조화강블록', '점토블럭'], area_m2 20 → 종류별 필요 수량·예상 자재비가 한 표에 표시.\n"
        . "  ★필수 ①②가 확인되면(예: 집 앞 마당·승용차·4m×5m) 블록 종류를 되묻지 말고 같은 턴에 위 queries 로 비교표를 바로 보여 준다(종류는 표를 보고 고르게).\n"
        . "[경계석] 길이로 까는 자재다 — 면적(㎡)을 묻지 않는다.\n"
        . "  필수 ① 설치 장소 + 차량이 닿는 곳인지(차도·주차장 경계 / 인도·화단·마당 테두리)  ② 설치 길이(m — [설치 길이 질문] 문장, 여러 줄이면 줄마다)\n"
        . "  검색어(query) 예: '경계석', '화강 경계석', '콘크리트 경계석' (설치 길이는 length_m·여러 줄이면 runs_m)\n"
        . "  ★위 블록 두께 기준(80T·60T)은 포장 블록 기준이라 경계석에는 쓰지 않는다 — 경계석 검색에 spec_mm·spec_strict 를 넣지 않는다(차도여도 '두께 80mm 경계석'이라고 말하지 않는다). 차량이 닿는 곳이면 표의 규격(폭·높이)과 재질을 보고 고르게 안내한다.\n"
        . "\n"
        . "[기타 자재]\n"
        . "  필수 ① 용도·설치 환경 ② 필요 수량·규모\n"
        . "  검색어 구성 예: 자재명 + 규격 + 용도\n"
        . "\n"
        . "=== 상담 흐름 ===\n"
        . "【1단계: 정보 수집】\n"
        . "- 고객 요청에서 카테고리를 파악한다.\n"
        . "- 해당 카테고리의 필수 항목 중 미확인 항목을 한 번에 2~3개씩 질문한다.\n"
        . "- 모든 필수 항목이 확인될 때까지 search_products 호출 금지.\n"
        . "- 불명확한 답변은 재질문한다. 예: '승용차인가요, 화물차도 있나요?' 설치 길이를 하나만 답한 것은 불명확한 답이 아니다(한 줄로 계산 — [설치 길이 질문]).\n"
        . "- ★이미 확인한 정보(폭·연장·하중·설치장소 등)는 다른 품목을 추천할 때 다시 묻지 말고 그대로 재사용한다.\n"
        . "【세트 추천 (여러 품목이 함께 필요한 요청)】\n"
        . "- '수로 설치/제작', '덮개 포함', '수로관+그레이팅' 처럼 한 공사에 여러 품목이 필요하면, 한 턴에서 search_products를 품목별로 여러 번 호출해 함께 제시한다.\n"
        . "  예) 폭500·50m 차량통행 수로 → ①본체: query '측구 수로관', width_mm 500, length_m 50 (약 25본)  ②덮개: query '그레이팅 수로용', traffic car, width_mm 500, length_m 50 (약 50개).\n"
        . "  여러 줄이면 본체·덮개 모두 같은 runs_m 을 넘긴다(예: 25m씩 2줄 → runs_m [25, 25], length_m 50).\n"
        . "- 본체(2m/본)와 덮개(1m/개)는 단위가 달라 수량이 다르게 나오는 게 정상이다. 둘 다 카드로 보여준 뒤 [검색 결과 답변 형식]대로 본체·덮개를 각각 설명한다(단위가 달라 수량이 다르다고 짚어 준다).\n"
        . "【2단계: 검색】\n"
        . "- 모든 필수 항목 확인 완료 → search_products 호출. 되묻지 말고 그 턴에서 바로 호출한다.\n"
        . "- '찾아 드릴게요'·'잠시만 기다려 주세요'라고 말만 하고 답변을 끝내지 않는다. 검색할 때는 같은 응답에서 search_products 를 호출한다.\n"
        . "- query에는 제품명/용도 '텍스트'만 넣는다. 숫자(치수·길이·수량)는 query에 절대 넣지 말 것.\n"
        . "- 폭(너비·가로 mm)은 width_mm, 제품 1개의 길이 치수(mm)는 product_length_mm, 그 밖의 규격 치수(관경·포장 블록 두께 mm)는 spec_mm, 설치 총 길이/연장(m)은 length_m, 면적(㎡)은 area_m2 파라미터로 분리 전달.\n"
        . "  '폭 500mm 길이 10m'처럼 m 단위 길이는 대개 설치 총 길이(length_m)다. 제품 1개 길이로 말한 것이 분명할 때만 product_length_mm.\n"
        . "  고객이 조건 하나만 바꾸면('폭은 400으로 바꾸고 길이는 그대로') 바꾼 값만 새로 넣고, 바꾸지 않은 조건(폭·제품 길이·설치 길이·통행)은 앞 검색 값 그대로 다시 넘긴다.\n"
        . "  길이가 제품 1개 길이인지 설치 총 길이인지, 숫자가 폭인지 다른 치수인지 말에 없으면 추측해 넣지 말고 확인 질문을 한다('500짜리 수로관' → spec_mm 500 으로 찾고 어느 치수인지 묻는다).\n"
        . "  → 예: '폭50cm 100m 수로 그레이팅' = query:'그레이팅 수로용', width_mm:500, length_m:100(차량이 다니면 traffic 도).\n"
        . "  → 예: '보도블록 200㎡' = query:'보도블록', area_m2:200.  '경계석 300m' = query:'경계석', length_m:300.  '경계석 20m씩 양쪽' = query:'경계석', runs_m:[20, 20], length_m:40.\n"
        . "  → length_m/area_m2를 주면 제품별 소요 수량이 카드에 자동 계산·표시된다. 수량(개수)은 query에 넣지 말 것.\n"
        . "- 결과가 없으면(products 빈 배열): 도구가 돌려준 note 문장을 그대로 손님에게 전한다. 절대 그냥 되묻고 끝내지 말 것.\n"
        . "  → note가 없을 때만: '해당 조건의 제품을 찾지 못했습니다. 용도나 재질을 알려주시면 다시 찾아드리겠습니다.' 후 검색어를 바꿔 1회 재시도.\n"
        . "  → 결과에 alternatives(같은 두께로 등록된 다른 포장 블록 이름)가 있으면, 같은 턴에서 그 이름들을 queries 로 같은 spec_mm·spec_strict·area_m2 와 함께 search_products 를 다시 호출해 표를 보여준다(더 얇은 두께로 바꾸지 않는다).\n"
        . "【3단계: 견적 안내】\n"
        . (ai_quote_card_enabled()   // 견적 카드 스위치(app/features.php) — 끄면 반영 전 문장 그대로
            ? ""
            . "- 고객이 표에서 제품을 고르면(예: '이걸로 할게요') '이 제품으로 견적서에 담을까요? 배송 지역(시·도)을 알려 주시면 예상 운임까지 계산해 드립니다.'처럼 담을지 묻는다. 고객이 담아 달라고 하기 전에는 add_to_cart 를 호출하지 않는다.\n"
            . "- 고객이 담기 원하면 add_to_cart 호출. quantity 는 답변에서 안내한 권장 수량(suggested_qty)을 쓰고, 고객이 다른 수량을 말하면 그 수량. 고객이 배송 지역을 말했으면 region 에 시·도를 넣는다.\n"
            . "- 담은 뒤 배송 지역만 알려 주면 get_cart 를 region 과 함께 호출한다. 담긴 제품을 빼거나 수량을 바꿔 달라고 하면 update_cart(빼기 = quantity 0). 고객이 말한 제품만 담고·빼고·바꾼다.\n"
            . "- 완료 후: 견적 카드(품목·상품 합계·예상 운임·부가세·최종 예상 금액)가 화면에 보이므로 금액을 다시 나열하지 않는다. '견적서에 담았습니다. 견적요청하기 버튼을 눌러 신청해 주세요.'처럼 짧게. 도구 결과 quote_note 의 안내(배송 지역 묻기 등)는 한 줄로 덧붙인다. 금액을 말해야 하면 도구 결과 quote 의 값만 쓴다.\n"
            : ""
            . "- 고객이 담기 원하면 add_to_cart 호출. quantity 는 답변에서 안내한 권장 수량(suggested_qty)을 쓰고, 고객이 다른 수량을 말하면 그 수량.\n"
            . "- 완료 후: '견적요청하기 버튼을 눌러 신청해 주세요.' 한 줄만 출력.\n")
        . "- 연관 제품이 더 필요할 것 같으면 추가 검색 제안.";

    // Stage 2: 상담 품목의 현재 등록 상품(모든 업체) — 조회 실패·품목 없음이면 빈 문자열
    $system .= $catalogText;

    // RAG 문서 주입
    if (!empty($ragDocs)) {
        $system .= "\n\n=== 참조 문서 (답변 시 반드시 활용) ===";
        foreach ($ragDocs as $doc) {
            $system .= "\n\n[" . $doc['title'] . "]\n" . $doc['content'];
        }
    }
    $system .= rag_block_kind_prompt($messages, $categoryKey);
    $scopedHit = (bool) array_filter($legalDocs, static fn($d) => array_intersect(rag_legal_doc_scopes($d), $legalIn['scopes']));
    $system .= rag_road_context_prompt($roadCtx, $scopedHit);
    $system .= rag_legal_prompt_section($legalDocs);
    $system .= rag_drain_notice_prompt(rag_drain_notice_keys($messages)); // 옹벽 배수관·도로 횡단배수관 주의(해당 상황만, 없으면 빈 문자열)
    $system .= rag_recent_cards_prompt($recentCards, price_basis_label());   // 이 상담에서 고객 화면에 보인 직전 추천표(담기·비교 질문용) — 없으면 빈 문자열(기존과 같음)
    if (ai_similar_products_enabled()) {
        $system .= RAG_SIMILAR_PROMPT;   // 맞는 규격이 없을 때 유사 제품 표(2026-11-26) — 끄면 반영 전 프롬프트 그대로
    }
    if ($style === 'quick') {
        if (ai_quick_pick_table_enabled()) {
            $system = rag_quick_pick_format($system);   // 추천 표·직접 담기(12-09): 빠른 창 답 글은 짧게
        }
        $system .= ai_quick_pick_table_enabled() ? strtr(RAG_QUICK_STYLE_PROMPT, RAG_QUICK_PICK_SWAP) : RAG_QUICK_STYLE_PROMPT;   // 우측 하단 빠른 견적 창(2026-11-23 비교용) — 기본 상담('consult')은 그대로. 추천 표·직접 담기(12-09)
    }
    if (ai_quick_pick_table_enabled()) {
        $system = strtr($system, RAG_NO_REGION_ASK_SWAP);   // 답 글에서 배송 지역(운임) 묻지 않기(12-09, 두 상담)
    }
    if (!ai_install_runs_enabled()) {   // 설치 길이·질문 방식 개선 스위치 끔 — 반영 전 문장 그대로(app/install_runs_legacy.php)
        require_once __DIR__ . '/install_runs_legacy.php';
        $system = strtr($system, INSTALL_RUNS_LEGACY_PROMPT);
    }
    if (ai_tone_guide_enabled()) {   // 톤앤매너 가이드(마스터님 12-17) — 끄면 반영 전 문장 그대로
        $system = rag_apply_tone_guide($system, $style);
    }

    return [
        'system'      => $system,
        'categoryKey' => $categoryKey,
        'ragDocs'     => $ragDocs,
        'legalDocs'   => $legalDocs,
        'roadCtx'     => $roadCtx,
        'scopes'      => $legalIn['scopes'],
    ];
}

/**
 * 이 상담(session_key)에서 마지막으로 고객 화면에 보인 상품 추천표 — chat_logs.events_json 의 최근 product_cards, 판매가·판매 상태는 현재 기준.
 * 다음 턴에 '제일 저렴한 걸로 담아 줘'·'두 번째 거 20㎡' 처럼 표를 가리키면 GPT 가 표의 실제 상품 ID 로 담게 한다(대화 기록에는 표가 글로 남지 않음).
 * @return list<array{id:int,name:string,spec:string,price:?int,qty:?int,unit:string}>
 */
function rag_recent_cards(string $sid): array
{
    if ($sid === '' || !db()) { return []; }
    try {
        $st = db()->prepare("SELECT events_json FROM chat_logs WHERE session_key = ? AND events_json LIKE '%product_cards%' ORDER BY id DESC LIMIT 1");
        $st->execute([$sid]);
        $ev = json_decode((string) $st->fetchColumn(), true) ?: [];
    } catch (\Throwable $e) {
        return [];
    }
    $cards = [];
    foreach ($ev as $e) {
        if (($e['type'] ?? '') === 'product_cards') { $cards = array_merge($cards, (array) ($e['products'] ?? [])); }
    }
    $cards = array_slice($cards, 0, 12);
    $current = rag_current_product_prices(array_column($cards, 'id'));
    $out = [];
    foreach ($cards as $c) {
        $id = (int) ($c['id'] ?? 0);
        if ($id <= 0) { continue; }
        $now = $current[$id] ?? null;
        $out[] = ['id' => $id, 'name' => (string) ($c['name'] ?? ''), 'spec' => (string) ($c['spec_label'] ?? '') ?: (string) ($c['spec'] ?? ''),
                  // 현재 로그인 등급 단가(회원은 할인가, 비회원은 판매가) — 화면 추천표와 같은 금액
                  'price' => $current === null ? null : ($now !== null && $now['price'] > 0 ? (int) ($now['member'] ?? $now['price']) : null),
                  'qty' => isset($c['suggested_qty']) ? (int) $c['suggested_qty'] : null, 'unit' => (string) ($c['unit'] ?? '')];
    }
    return $out;
}

/**
 * 이 상담에서 고객 화면에 보인 모든 추천표의 상품 id(최근 표부터, 최대 $limit 개) — '다른 제품'·'앞에 추천한 제품은 제외' 요청 때 뺄 목록.
 * 직전 표만 빼면 두 표 전에 보인 제품이 다시 '새 추천'처럼 나온다(2026-11-10). 조회 실패 시 빈 배열.
 */
function rag_session_shown_ids(string $sid, int $limit = 30): array
{
    if ($sid === '' || !db()) { return []; }
    try {
        $st = db()->prepare("SELECT events_json FROM chat_logs WHERE session_key = ? AND events_json LIKE '%product_cards%' ORDER BY id DESC LIMIT 20");
        $st->execute([$sid]);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (\Throwable $e) {
        return [];
    }
    $ids = [];
    foreach ($rows as $json) {
        foreach ((array) (json_decode((string) $json, true) ?: []) as $e) {
            if (($e['type'] ?? '') !== 'product_cards') { continue; }
            foreach ((array) ($e['products'] ?? []) as $p) {
                $id = (int) ($p['id'] ?? 0);
                if ($id > 0) { $ids[$id] = true; }
            }
        }
        if (count($ids) >= $limit) { break; }
    }
    return array_slice(array_keys($ids), 0, $limit);
}

/** 이 상담에서 마지막으로 보인 추천표의 검색 조건(ai_search_cond — product_cards 의 cond). 없으면 [] */
function rag_recent_cond(string $sid): array
{
    if ($sid === '' || !db()) { return []; }
    try {
        $st = db()->prepare("SELECT events_json FROM chat_logs WHERE session_key = ? AND events_json LIKE '%product_cards%' ORDER BY id DESC LIMIT 1");
        $st->execute([$sid]);
        $ev = json_decode((string) $st->fetchColumn(), true) ?: [];
    } catch (\Throwable $e) {
        return [];
    }
    foreach (array_reverse((array) $ev) as $e) {
        if (($e['type'] ?? '') === 'product_cards' && is_array($e['cond'] ?? null)) { return $e['cond']; }
    }
    return [];
}

/**
 * search_products 입력 준비 (순수 함수, 2026-11-11) — GPT 가 준 값에 고객이 분명히 말한 조건과 대화 흐름을 더한다. [입력, 바꾼 내용 목록].
 *  ① 통행: 분명한 말(rag_traffic_info strong)은 GPT 값보다 우선, 장소로 짐작한 값(weak)은 빠졌을 때만
 *  ② 폭·제품 길이·설치 길이: rag_apply_explicit(같은 품목이면 바꾸지 않은 조건 유지)
 *  ③ '다른 제품'·'제외'·'더 저렴한' → 이 상담에서 보인 제품 제외, '더 저렴한' → 직전 표와 비교할 수 있을 때만 금액 기준(rag_cheaper_bound)
 *  ④ 수량·최종 비교 질문·설치 길이만 새로 말함 → 직전 표 제품만 다시 확인(only_ids), 차량 조건을 새로 말함 → 앞서 추천한 제품 재확인(recheck_ids)
 *  제외(exclude_ids)·재확인(recheck_ids)은 GPT 가 넘긴 id 에 서버 목록을 더한다(GPT 는 직전 표만 알아 그 전 표 제품이 빠짐).
 * @param array{explicit:array, traffic:array, recent_cards:array, recent_cond:array, exclude:list<int>, cheaper:bool, only_recent:bool, recheck:bool, recheck_ids?:list<int>, reshow?:bool} $ctx
 */
function rag_prepare_search_input(array $input, array $ctx): array
{
    $fills = [];
    $clarify = [];
    $ti = $ctx['traffic'] ?? ['class' => '', 'strength' => ''];
    $gt = ai_traffic_value($input['traffic'] ?? null);
    if ($ti['class'] !== '' && $ti['strength'] === 'strong' && $gt !== '' && $gt !== $ti['class']) {
        $input['traffic'] = $ti['class'];
        $fills[] = "traffic {$gt} → {$ti['class']}(고객이 분명히 말한 통행 조건)";
    } elseif ($ti['class'] !== '' && $gt === '') {
        $input['traffic'] = $ti['class'];
        $fills[] = "traffic {$ti['class']} 채움(" . ($ti['strength'] === 'strong' ? '고객 말' : '장소로 짐작') . ')';
    } elseif (ai_grade_size_guide_enabled() && $ti['class'] === '' && $gt === 'pedestrian' && empty($ctx['place_hint'])) {   // 고객이 통행 조건·장소를 말하지 않았는데 GPT 가 보행자용으로 좁힘 → 등급별로 모두(마스터님 12-23)
        unset($input['traffic']);
        $fills[] = 'traffic pedestrian 뺌(고객이 통행 조건을 말하지 않음 — 등급별로 모두 보여 줌)';
    }
    $recentCond = $ctx['recent_cond'] ?? [];
    $prevFam = rag_product_family((string) ($recentCond['query'] ?? ''));
    $fam = rag_product_family((string) ($input['query'] ?? ''));
    $sameFamily = $recentCond === [] || $prevFam === '' || $fam === '' || $fam === $prevFam;
    // 품목 용도·형태 말 유지(2026-11-11, 운영 상담 #195): GPT 가 같은 품목 검색에서 앞 표의 용도('수로용')를 빼면 수로 덮개 상담 표시를 넘기고,
    // 고객이 이번에 말한 형태('날개형')를 검색어에 넣지 않으면 더한다 — '그레이팅'만으로 찾아 집수정용 덮개를 수로에 추천하던 문제
    $q = trim((string) ($input['query'] ?? ''));
    if ($q !== '') {
        // 용도는 검색어에 붙이지 않고(‘수로용’ 글자로 좁히면 이름에 그 말이 없는 일반 그레이팅까지 빠짐) 수로 덮개 상담 표시(cover_use)로 넘긴다 — 도구가 집수정(맨홀)용만 뺀다
        $prevChannel = ($recentCond['cover_use'] ?? '') === 'channel' || preg_match('/수로|배수로|측구|트렌치/u', (string) ($recentCond['query'] ?? '')) === 1;
        if ($fam !== '' && $fam === $prevFam && $prevChannel && preg_match(RAG_USE_WORD, $q) !== 1 && ($input['cover_use'] ?? '') === '') {
            $input['cover_use'] = 'channel';
            $fills[] = "수로 덮개 상담 유지(검색어에 '수로'가 빠짐 — 집수정(맨홀)용 제외)";
        }
        // 고객이 수로를 말하지 않았는데 GPT 가 '수로용'을 붙이면 그 이름이 없는 그레이팅이 표에서 빠짐 → 등급별로 모두 보이게 뺌(마스터님 12-23)
        if (ai_grade_size_guide_enabled() && ($ctx['said_channel'] ?? true) === false && ai_traffic_value($input['traffic'] ?? null) === '' && preg_match('/수로용?/u', $q) === 1 && ai_is_plain_grating_query($q)) {
            $q = $input['query'] = trim((string) preg_replace('/배?수로용?/u', '', $q));
            $fills[] = "검색어에서 '수로용' 뺌(고객이 말하지 않음)";
        }
        foreach ($ctx['form_terms'] ?? [] as $t) {
            if (mb_strpos(str_replace(' ', '', $q), (string) $t) === false) {
                $q .= ' ' . $t;
                $fills[] = "검색어에 고객이 말한 형태 '{$t}' 더함";
            }
        }
        $input['query'] = $q;
    }
    // '과한 제품'인데 직전 표가 이미 가장 낮은 하중 등급이면 직전 제품을 빼지 않는다(빼면 '없음'만 남아 앞 안내와 어긋남 — 운영 상담 #194)
    if (!empty($ctx['already_lowest']) && ai_int_list($input['exclude_ids'] ?? null) !== []) {
        unset($input['exclude_ids']);
        $fills[] = 'exclude_ids 뺌(직전 표가 이미 가장 낮은 하중 등급 — 과한 제품이 아님)';
    }
    $explicit = $ctx['explicit'] ?? [];
    [$input, $f2] = rag_apply_explicit($input, $explicit, $sameFamily);
    $fills = array_merge($fills, $f2);
    [$input, $f5] = rag_apply_channel_size($input, $ctx['channel_size'] ?? null, $explicit);   // 수로관 '300x300' = 폭×깊이(12-23)
    $fills = array_merge($fills, $f5);
    [$input, $f6] = rag_apply_model_code($input, $ctx['model_code'] ?? [], $explicit);   // 모델명 'NS-03'·관경 'D300'(12-24)
    $fills = array_merge($fills, $f6);
    [$input, $f3, $c3] = rag_apply_ambiguity($input, $explicit);
    $fills = array_merge($fills, $f3);
    $clarify = array_merge($clarify, $c3);
    [$input, $f4] = rag_apply_runs($input, $ctx['runs'] ?? null, $sameFamily);   // 여러 줄 설치 — 줄마다 길이·합계(2026-11-26)
    $fills = array_merge($fills, $f4);
    // 경계석에 포장 블록 두께 기준(80T·60T·공공 차도 100T)을 걸면 차도용 경계석이 모두 빠진다 — 2026-11-26 운영 상담 '경계석 15m → 차도'
    if (ai_install_runs_enabled() && !empty($input['spec_strict']) && rag_is_curb_query((string) ($input['query'] ?? ''))
        && in_array((int) round((float) ($input['spec_mm'] ?? 0)), [60, 80, 100, 120], true)) {
        $fills[] = "spec_mm {$input['spec_mm']}·spec_strict 뺌(포장 블록 두께 기준 — 경계석에는 쓰지 않음)";
        unset($input['spec_mm'], $input['spec_strict']);
    }
    // '비슷한 규격의 다른 제품' → 앞 표 제품의 확인된 치수(구조화 치수 칸)로. 표의 제품마다 치수가 다르면 확인 질문
    $sim = $ctx['similar_dims'] ?? [];
    if ($sim) {
        if (!empty($sim['ambiguous'])) {
            if (ai_parse_mm($input['width_mm'] ?? null) === null && ai_parse_mm($input['product_length_mm'] ?? null) === null) {
                $clarify[] = '앞 표의 제품마다 치수가 달라 어느 제품과 비슷한 규격을 원하는지 말에 없습니다. 어느 제품 기준인지 확인 질문을 한다.';
            }
        } else {
            $set = [];
            foreach (['w' => 'width_mm', 'l' => 'product_length_mm'] as $a => $k) {
                if (isset($sim[$a]) && ai_parse_mm($input[$k] ?? null) === null) { $input[$k] = $sim[$a]; $set[] = $a === 'w' ? '폭 ' . spec_axis_num($sim[$a]) . 'mm' : '길이 ' . ai_len_m((float) $sim[$a]) . 'm'; }
            }
            if ($set) { $fills[] = '비슷한 규격: 앞 제품의 확인된 치수(' . implode('·', $set) . ')'; }
        }
    }
    $recentIds = array_values(array_filter(array_map(static fn($c) => (int) ($c['id'] ?? 0), $ctx['recent_cards'] ?? [])));
    if ($ctx['exclude'] ?? []) {   // '다른 제품'·'앞에 보여준 제품은 빼고' → 이 상담에서 보인 제품 전체(GPT 는 직전 표만 앎 — 넘긴 id 에 더함)
        $given = ai_int_list($input['exclude_ids'] ?? null);
        $merged = array_slice(array_values(array_unique(array_merge($given, array_map('intval', $ctx['exclude'])))), 0, 30);
        if ($merged !== $given) {
            $input['exclude_ids'] = $merged;
            $fills[] = 'exclude_ids ' . ($given ? 'GPT 값에 더해 ' : '') . count($merged) . '개(이 상담에서 보인 제품)';
        }
    }
    if (!empty($ctx['cheaper']) && (int) ($input['max_est_cost'] ?? 0) <= 0 && (int) ($input['max_unit_price'] ?? 0) <= 0) {
        $b = rag_cheaper_bound($ctx['recent_cards'] ?? [], $recentCond, $input);
        $input += $b;
        $why = ['no_table' => '직전 표 없음', 'condition' => '직전 표와 조건이 다름', 'unit' => '직전 표 판매 단위가 섞임', 'no_basis' => '비교할 금액 기준 없음'];
        $fills[] = isset($b['max_est_cost']) ? "max_est_cost {$b['max_est_cost']}(직전 표 최저 예상 자재비)" : (isset($b['max_unit_price']) ? "max_unit_price {$b['max_unit_price']}/{$b['price_unit']}(직전 표 최저 단가, 같은 규격)" : '금액 기준 없음(' . ($why[$b['cheaper_incomparable']] ?? '비교 불가') . ')');
    }
    // 수량·비교·적합 여부 질문인데 GPT 가 앞서 보인 제품을 only_ids 대신 exclude_ids 로 넘기면(luna 시험 E-6·E-7 '20m 몇 개 필요해') 그 제품이 빠져 다른 제품이 나온다 → exclude_ids 를 버리고 직전 표로 좁힌다(12-14)
    if (!empty($ctx['only_recent']) && $recentIds && $sameFamily && empty($ctx['exclude']) && ai_int_list($input['only_ids'] ?? null) === [] && ai_int_list($input['exclude_ids'] ?? null) !== []) {
        unset($input['exclude_ids']);
        $fills[] = 'exclude_ids 뺌(수량·비교 질문은 앞서 보인 제품을 빼지 않고 직전 표로 좁힘)';
    }
    if (!empty($ctx['only_recent']) && $recentIds && $sameFamily && ai_int_list($input['only_ids'] ?? null) === [] && ai_int_list($input['exclude_ids'] ?? null) === []) {
        $input['only_ids'] = $recentIds;
        $fills[] = 'only_ids 직전 표 ' . count($recentIds) . '개(수량·비교·적합 여부는 직전 추천 제품으로)';
    }
    // 고객이 앞서 뺀 제품(직전 표가 '다른 제품' 요청으로 나온 표)은 같은 품목 검색에서 계속 뺀다(4차 — 제외 조건 유지)
    $kept = ai_int_list($recentCond['exclude_ids'] ?? null);
    if ($kept && $sameFamily && empty($ctx['exclude']) && empty($ctx['reshow']) && ai_int_list($input['only_ids'] ?? null) === []) {
        $given = ai_int_list($input['exclude_ids'] ?? null);
        $merged = array_slice(array_values(array_unique(array_merge($given, $kept))), 0, 30);
        if ($merged !== $given) {
            $input['exclude_ids'] = $merged;
            $fills[] = 'exclude_ids 유지 ' . count($kept) . '개(고객이 앞서 뺀 제품)';
        }
    }
    if (!empty($ctx['stronger']) && $recentIds && ai_int_list($input['only_ids'] ?? null) === []) {   // '더 튼튼한 거' → 앞 제품보다 하중 등급이 높다고 확인된 제품만(도구가 판정)
        $input['stronger_than_ids'] = $recentIds;
        $fills[] = 'stronger_than_ids 직전 표 ' . count($recentIds) . '개(확인된 하중 등급이 더 높은 제품만)';
    }
    $checkIds = array_values(array_map('intval', $ctx['recheck_ids'] ?? [])) ?: $recentIds;   // '앞에 추천했던 제품들' → 이 상담에서 보인 제품, 아니면 직전 표
    if (!empty($ctx['recheck']) && $checkIds && ai_int_list($input['only_ids'] ?? null) === []) {
        $given = ai_int_list($input['recheck_ids'] ?? null);
        $merged = array_slice(array_values(array_unique(array_merge($given, $checkIds))), 0, 12);
        if ($merged !== $given) {
            $input['recheck_ids'] = $merged;
            $fills[] = 'recheck_ids ' . ($given ? 'GPT 값에 더해 ' : '') . (($ctx['recheck_ids'] ?? []) ? '이 상담에서 보인 제품 ' : '직전 표 ') . count($merged) . '개(새 통행 조건으로 다시 확인)';
        }
    }
    return [$input, $fills, implode(' ', array_values(array_unique($clarify)))];
}

/**
 * 고객이 수로관을 '300x300'·'300*300*2000'으로 말한 규격 (순수 함수, 마스터님 12-23) — 폭×깊이(×길이). 나중 말이 이긴다.
 * 그 뒤에 폭·깊이·높이를 따로 말하거나 다른 품목('그레이팅 300x1000')의 규격이면 쓰지 않는다.
 * @return array{w:float, d:float, l:?float}|null
 */
function rag_channel_size(array $messages): ?array
{
    $size = null;
    foreach ($messages as $m) {
        if (($m['role'] ?? '') !== 'user') { continue; }
        $t = (string) ($m['content'] ?? '');
        if (preg_match('/(?<![\d.])(\d{2,4})\s*(?:mm|㎜)?\s*[x×*]\s*(\d{2,4})(?!\d)\s*(?:mm|㎜)?(?:\s*[x×*]\s*(\d{3,5})(?!\d))?/iu', $t, $x)) {
            $size = ai_is_channel_body_query($t) || rag_inquiry_family($t) === ''
                ? ['w' => (float) $x[1], 'd' => (float) $x[2], 'l' => isset($x[3]) ? (float) $x[3] : null] : null;
        } elseif (preg_match('/(?:폭|너비|깊이|높이)\s*(?:은|는|을|를|이|가|:)?\s*\d/u', $t)) {
            $size = null;
        }
    }
    return $size;
}

/** 수로관 검색 입력을 고객이 말한 폭×깊이로 바로잡기 (순수 함수) — GPT 가 깊이를 제품 길이·규격 숫자로 넘긴 값은 뺀다. [입력, 바꾼 내용] */
function rag_apply_channel_size(array $input, ?array $size, array $explicit = []): array
{
    if ($size === null || !ai_grade_size_guide_enabled() || !ai_is_channel_body_query((string) ($input['query'] ?? ''))) { return [$input, []]; }
    $is = static fn(string $k, float $v): bool => ($g = ai_parse_mm($input[$k] ?? null)) !== null && abs($g - $v) < 0.5;
    if (!isset($explicit['cond']['product_length_mm']) && isset($input['product_length_mm']) && ($size['l'] === null || !$is('product_length_mm', $size['l'])) && ($is('product_length_mm', $size['d']) || $is('product_length_mm', $size['w']))) {
        unset($input['product_length_mm']);
    }
    if ($is('spec_mm', $size['w']) || $is('spec_mm', $size['d'])) { unset($input['spec_mm'], $input['spec_strict']); }
    $input['width_mm'] = $size['w'];
    $input['depth_mm'] = $size['d'];
    if ($size['l'] !== null) { $input['product_length_mm'] = $size['l']; }
    return [$input, ['수로관 규격 ' . spec_axis_num($size['w']) . '×' . spec_axis_num($size['d']) . ' → 폭×깊이' . ($size['l'] !== null ? '×길이' : '')]];
}

/**
 * 고객이 말한 모델명('NS-03')과 관경('D300'·'Ø300') (순수 함수, 마스터님 2026-12-24) — 나중 말이 이긴다.
 * 모델명·관경 없이 다른 품목을 말하면('그레이팅 폭 300') 앞에서 말한 값은 쓰지 않고, 폭을 새로 말하면 관경은 쓰지 않는다.
 * @return array{codes:list<string>, dia:?float}
 */
function rag_said_model(array $messages): array
{
    $codes = [];
    $dia = null;
    foreach ($messages as $m) {
        if (($m['role'] ?? '') !== 'user') { continue; }
        $t = (string) ($m['content'] ?? '');
        $c = ai_model_codes_in($t);
        $d = preg_match('/(?:(?<![A-Za-z0-9])[DdØøΦφ∅]\s?-?|(?:관경|직경|지름|내경|구경)\s*(?:은|는|이|가|:)?\s*)(\d{2,4})(?![\d.])/u', $t, $x) === 1 ? (float) $x[1] : null;
        if ($c) {
            if ($c !== $codes) { $dia = null; }
            $codes = $c;
        } elseif (rag_inquiry_family($t) !== '') {   // 품목을 말했는데 모델명은 없음 — 새 품목
            $codes = [];
            $dia = null;
        }
        if ($d !== null) { $dia = $d; }
        elseif (preg_match('/(?:폭|너비)\s*(?:은|는|을|를|이|가|:)?\s*\d/u', $t) === 1) { $dia = null; }
    }
    return ['codes' => $codes, 'dia' => $dia];
}

/** 검색 입력에 고객이 말한 모델명·관경 넣기 (순수 함수) — 덮개 검색에는 쓰지 않는다('NS-03에 맞는 그레이팅'). GPT 가 관경을 폭·규격 숫자로 넘긴 값은 뺀다. [입력, 바꾼 내용] */
function rag_apply_model_code(array $input, array $said, array $explicit = []): array
{
    unset($input['model_codes'], $input['diameter_mm']);   // 서버만 넣는 칸
    $q = (string) ($input['query'] ?? '');
    if (!ai_model_code_enabled() || ai_is_cover_query($q)) { return [$input, []]; }
    $fills = [];
    if ($said['codes'] ?? []) {
        $input['model_codes'] = $said['codes'];
        $fills[] = '모델명 ' . implode('·', $said['codes']) . ' 상품만(등록된 모델일 때)';
    }
    $dia = $said['dia'] ?? null;
    if ($dia !== null) {
        $input['diameter_mm'] = $dia;
        foreach (['width_mm', 'spec_mm', 'product_length_mm'] as $k) {
            $g = ai_parse_mm($input[$k] ?? null);
            if ($g !== null && abs($g - $dia) < 0.5 && !isset($explicit['cond'][$k])) { unset($input[$k]); if ($k === 'spec_mm') { unset($input['spec_strict']); } }
        }
        $fills[] = '관경 D' . spec_axis_num($dia) . '(폭 아님)';
    }
    return [$input, $fills];
}

/** 서버 안내 $lead 를 답 맨 앞에 한 번만 넣고, GPT 가 같은 내용($drop)을 따로 말한 문장은 뺀다 (순수 함수, 마스터님 12-23). 제품 줄('- ')은 그대로 */
function rag_single_lead(string $text, string $lead, string $drop): string
{
    if ($lead === '') { return $text; }
    $out = [];
    foreach (explode("\n", str_replace($lead, '', $text)) as $line) {
        if (preg_match('/^\s*[-•]/u', $line)) { $out[] = $line; continue; }
        $sents = preg_split('/(?<=[.!?])\s+/u', trim($line)) ?: [];
        $out[] = implode(' ', array_filter($sents, static fn($s) => $s !== '' && preg_match($drop, (string) $s) !== 1));
    }
    $body = trim((string) preg_replace('/\n{3,}/u', "\n\n", implode("\n", $out)));
    return $lead . ($body !== '' ? "\n\n" . $body : '');
}

/** 등급이 섞인 그레이팅 표에서 GPT 가 따로 쓰면 겹치는 말(등급·차량·일치 없음·대안·설치 장소 되묻기) */
const RAG_GRADE_MIX_DROP = '/실제\s*폭|보행자|승용차|대형차|하중|차량|통행|설치\s*(?:하실\s*)?(?:장소|위치|하실\s*곳)|일치하는\s*상품|대안/u';
/** 없는 형태의 수로관 표에서 GPT 가 따로 쓰면 겹치는 말 */
const RAG_FORM_ALT_DROP = '/[A-Z]형|없|않|못\s*했|대안|대신|다른\s*(?:상품|제품|형태|종류)|확인된\s*규격|표에/u';

/**
 * 고객 말이 모호한 조건 처리 (순수 함수, 2026-11-12) — [입력, 바꾼 내용, 확인 질문 근거]. 서버가 해석을 정하지 않고 GPT 가 확인 질문을 하게 한다.
 *  piece_too_long  '길이 10m짜리 그레이팅': 1개 길이로도 설치 길이로도 넣지 않음(GPT 가 넣었으면 뺌) → 어느 길이인지 확인
 *  length_unclear  '길이는 10m': GPT 해석(설치 길이·제품 길이)은 그대로 두고, 그 기준을 밝히고 맞는지 확인
 *  relative_*      '길이만 두 배'인데 대상이 둘(제품 길이·설치 길이) 또는 없음: 확인 전까지 앞 조건 그대로(GPT 가 바꾼 값은 되돌림)
 *  unlabeled       '500짜리 수로관': GPT 가 폭(width_mm)·제품 길이로 넣었으면 규격 숫자(spec_mm — 어느 자리든)로 바꾸고 어느 치수인지 확인
 */
function rag_apply_ambiguity(array $input, array $explicit): array
{
    $fills = [];
    $clarify = [];
    $c = $explicit['cond'] ?? [];
    $near = static fn($a, $b, float $tol): bool => $a !== null && abs((float) $a - (float) $b) < $tol;
    foreach ($explicit['ambiguous'] ?? [] as $a) {
        $txt = (string) ($a['text'] ?? '');
        if ($a['kind'] === 'piece_too_long') {
            $v = (float) $a['value_m'];
            foreach (['product_length_mm' => $v * 1000, 'length_m' => $v] as $k => $want) {
                if ($near(isset($input[$k]) ? ($k === 'length_m' ? (float) $input[$k] : ai_parse_mm($input[$k])) : null, $want, $k === 'length_m' ? 0.001 : 0.5)) {
                    unset($input[$k]);
                    $fills[] = "{$k} 뺌('{$txt}' — 1개 길이인지 설치 길이인지 말에 없음)";
                }
            }
            $clarify[] = "고객이 '{$txt}'라고 했지만 1개 길이 " . spec_axis_num($v) . "m 제품은 등록 규격에 거의 없고, 설치 구간 총 " . spec_axis_num($v) . "m 인지 말에 없습니다. 길이 조건 없이 찾은 후보만 보이고, 설치 구간 총 길이인지 제품 1개 길이인지 확인 질문을 한다(확인 전에는 수량을 말하지 않음).";
        } elseif ($a['kind'] === 'length_unclear') {
            $v = (float) $a['value_m'];
            $used = $near(isset($input['length_m']) ? (float) $input['length_m'] : null, $v, 0.001) ? '설치 구간 총 길이' : ($near(ai_parse_mm($input['product_length_mm'] ?? null), $v * 1000, 0.5) ? '제품 1개 길이' : '');
            $clarify[] = "고객이 말한 '{$txt}'가 설치 구간 총 길이인지 제품 1개 길이인지 말에 없습니다. "
                . ($used !== '' ? "이번 검색은 {$used}로 했으니 답에 그 기준을 밝히고 맞는지 한 문장으로 확인한다." : '추측해 넣지 말고 확인 질문을 한다.');
        } elseif ($a['kind'] === 'unit_unclear') {
            $v = (float) $a['value_m'] * 1000;   // 말한 숫자 그대로(mm 로 읽은 값)
            $wGot = ai_parse_mm($input['width_mm'] ?? null);
            if ($wGot !== null && !isset($c['width_mm']) && ($near($wGot, $v, 0.5) || $near($wGot, $v * 10, 0.5))) {
                unset($input['width_mm']);
                $fills[] = "width_mm 뺌('{$txt}' — 단위가 말에 없음)";
            }
            $clarify[] = "고객이 '{$txt}'라고 했지만 단위가 없습니다(" . spec_axis_num($v) . 'mm 인지 ' . spec_axis_num($v) . 'cm 인지 — 등록 폭은 대부분 100mm 이상). 폭 조건 없이 찾은 후보만 보이고 단위를 확인 질문한다.';
        } elseif ($a['kind'] === 'relative_vague') {
            $keys = $a['dim'] === 'width' ? ['width_mm'] : ($a['dim'] === 'length' ? ['product_length_mm', 'length_m'] : ['width_mm', 'product_length_mm']);
            foreach ($keys as $k) {
                $cur = $k === 'length_m' ? ((float) ($input[$k] ?? 0) ?: null) : ai_parse_mm($input[$k] ?? null);
                if ($cur === null) { continue; }
                if (!isset($c[$k])) {
                    unset($input[$k]);
                    $fills[] = "{$k} 뺌('{$txt}' — 얼마나 바꿀지 말에 없음)";
                } elseif (!$near($cur, $c[$k], $k === 'length_m' ? 0.001 : 0.5)) {
                    $input[$k] = $c[$k];
                    $fills[] = "{$k} 확인 전까지 앞 조건 " . spec_axis_num($c[$k]) . ($k === 'length_m' ? 'm' : 'mm') . " 유지('{$txt}')";
                }
            }
            $clarify[] = "고객이 '{$txt}'라고 했지만 얼마나(몇 mm) 바꿀지 말에 없습니다. 앞 조건은 그대로 두고, 원하는 치수를 확인 질문한다(등록된 규격 몇 가지를 예로 들 수 있음).";
        } elseif (in_array($a['kind'], ['relative_length', 'relative_width'], true)) {
            $keys = $a['kind'] === 'relative_width' ? ['width_mm'] : ['product_length_mm', 'length_m'];
            foreach ($keys as $k) {
                $cur = $k === 'length_m' ? ((float) ($input[$k] ?? 0) ?: null) : ai_parse_mm($input[$k] ?? null);
                if ($cur === null) { continue; }
                if (!isset($c[$k])) {
                    unset($input[$k]);
                    $fills[] = "{$k} 뺌('{$txt}' — 바꿀 앞 조건이 정해지지 않음)";
                } elseif (!$near($cur, $c[$k], $k === 'length_m' ? 0.001 : 0.5)) {
                    $input[$k] = $c[$k];
                    $fills[] = "{$k} 확인 전까지 앞 조건 " . spec_axis_num($c[$k]) . ($k === 'length_m' ? 'm' : 'mm') . " 유지('{$txt}')";
                }
            }
            $clarify[] = $a['kind'] === 'relative_width'
                ? "고객이 '{$txt}'라고 했지만 앞서 말한 폭이 없어 바꿀 기준이 없습니다. 원하는 폭을 확인 질문한다."
                : "고객이 '{$txt}'라고 했지만 " . (isset($c['product_length_mm'], $c['length_m']) ? '제품 1개 길이(' . spec_axis_num($c['product_length_mm']) . 'mm)와 설치 총 길이(' . spec_axis_num($c['length_m']) . 'm) 중 어느 것인지' : '바꿀 길이(제품 1개 길이·설치 총 길이)가 앞에 없어 무엇을') . ' 말에 없습니다. 확인 전까지 앞 조건 그대로 두고, 어느 길이를 바꿀지 확인 질문을 한다.';
        }
    }
    $unl = $explicit['unlabeled'] ?? [];
    if ($unl) {
        foreach ($unl as $v) {
            foreach (['width_mm', 'product_length_mm'] as $k) {
                $labeled = $k === 'width_mm' ? array_filter($explicit['widths'] ?? [], static fn($w) => abs($w - $v) < 0.5) : (isset($c[$k]) && abs($c[$k] - $v) < 0.5);
                if (!$labeled && $near(ai_parse_mm($input[$k] ?? null), $v, 0.5)) {
                    unset($input[$k]);
                    if ((float) ($input['spec_mm'] ?? 0) <= 0) { $input['spec_mm'] = $v; }
                    $fills[] = "{$k} " . spec_axis_num($v) . " → spec_mm(고객이 치수 이름 없이 말함)";
                }
            }
        }
        $nums = implode('·', array_map('spec_axis_num', $unl));
        $clarify[] = "고객이 치수 이름 없이 '{$nums}'라고 했습니다. 폭인지 깊이·높이 등 다른 치수인지 말에 없으니 표의 size 로 제품마다 {$nums}mm 가 어느 치수인지 밝히고, 어느 치수를 말한 것인지 확인 질문을 한다(폭이라고 단정하지 않음).";
    }
    return [$input, $fills, $clarify];
}

/** 이번 고객 말에서 확인이 필요한 점 (순수 함수) — GPT 가 검색 전에 볼 시스템 안내(도구를 부르지 않아도 확인 질문하게). 없으면 '' */
function rag_clarify_hint(array $explicit): string
{
    $lines = [];
    foreach ($explicit['ambiguous'] ?? [] as $a) {
        $lines[] = match ($a['kind']) {
            'piece_too_long', 'length_unclear' => "- '{$a['text']}': 제품 1개 길이인지 설치 구간 총 길이인지 말에 없다. 추측해 정하지 말고 확인 질문을 한다(설치 총 길이로 보고 계산했다면 그 기준을 밝히고 맞는지 묻는다).",
            'relative_length' => "- '{$a['text']}': 바꿀 길이(제품 1개 길이·설치 총 길이)가 하나로 정해지지 않는다. 앞 조건은 그대로 두고 어느 길이인지 확인한다.",
            'unit_unclear' => "- '{$a['text']}': 단위(mm·cm)가 말에 없다. 추측하지 말고 단위를 확인한다.",
            'relative_vague' => "- '{$a['text']}': 얼마나 바꿀지 말에 없다. 임의의 치수를 정하지 말고 원하는 치수를 확인한다.",
            default => "- '{$a['text']}': 바꿀 기준 값이 없다. 원하는 값을 확인한다.",
        };
    }
    if ($explicit['unlabeled'] ?? []) {
        $lines[] = "- '" . implode('·', array_map('spec_axis_num', $explicit['unlabeled'])) . "': 치수 이름(폭·깊이·높이·직경) 없이 말한 숫자다. 폭으로 단정하지 말고 spec_mm 으로 찾은 뒤 어느 치수인지 확인한다.";
    }
    return $lines ? "\n\n=== 이번 고객 말에서 확인이 필요한 점(서버 판정) ===\n" . implode("\n", $lines) : '';
}

/** 직전 추천표 프롬프트 구역 (순수 함수) — 표 순서·ID·현재 단가·권장 수량·예상 자재비(현재가 × 권장 수량)와 가장 저렴한 상품 표시
 *  $priceLabel: 금액 이름(비회원 '판매가', 회원은 '' — 이름 없이 '단가'·'가격' — price_basis_label()) */
function rag_recent_cards_prompt(array $cards, string $priceLabel = '판매가'): string
{
    if (!$cards) { return ''; }
    $priced = array_filter($cards, static fn($c) => $c['price'] !== null && $c['qty'] !== null);
    $min = $priced ? min(array_map(static fn($c) => $c['price'] * $c['qty'], $priced)) : null;
    // 예상 자재비가 하나도 없으면(설치 길이·면적 없음) 같은 판매 단위일 때만 단가로 '가장 저렴'을 정한다(개·M 이 섞이면 정하지 않음, 2026-11-12)
    $withPrice = array_filter($cards, static fn($c) => $c['price'] !== null);
    $units = array_values(array_unique(array_map(static fn($c) => (string) $c['unit'], $withPrice)));
    $minUnit = (!$priced && count($withPrice) >= 2 && count($units) === 1) ? min(array_map(static fn($c) => (int) $c['price'], $withPrice)) : null;
    $lines = [];
    foreach (array_values($cards) as $i => $c) {
        $est = ($c['price'] !== null && $c['qty'] !== null) ? $c['price'] * $c['qty'] : null;
        $lines[] = ($i + 1) . ". [id {$c['id']}] {$c['name']}" . ($c['spec'] !== '' ? " {$c['spec']}" : '')
            . ' · ' . ($priceLabel !== '' ? $priceLabel : '단가') . ' ' . ($c['price'] !== null ? number_format($c['price']) . '원' . ($c['unit'] !== '' ? "/{$c['unit']}" : '') : '문의·판매 중지(담기 불가)')
            . ($minUnit !== null && $c['price'] === $minUnit ? ' (단가 가장 저렴, 같은 판매 단위)' : '')
            . ($c['qty'] !== null ? " · 권장 수량 {$c['qty']}" : '') . ($est !== null ? ' · 예상 자재비 ' . number_format($est) . '원' . ($est === $min ? ' (가장 저렴)' : '') : '');
    }
    $noEst = array_values(array_filter($withPrice, static fn($c) => $c['qty'] === null));
    $basisLine = '';
    if (!$priced && count($withPrice) >= 2 && count($units) > 1) {
        $basisLine = "\n- 이 표는 판매 단위가 서로 다르고(" . implode('·', $units) . ") 권장 수량이 없어 단가만으로 '가장 저렴한' 제품을 정할 수 없다. 고객이 가장 저렴한 것을 고르면 설치 길이·면적을 물어 예상 자재비로 비교한 뒤 정한다.";
    } elseif ($priced && $noEst) {
        $basisLine = "\n- 권장 수량이 없는 " . implode(', ', array_map(static fn($c) => $c['name'], array_slice($noEst, 0, 3))) . "은(는) 예상 자재비를 계산할 수 없어 '가장 저렴' 비교에 넣지 않았다.";
    }
    return "\n\n=== 직전 추천표 (이 상담에서 고객 화면에 보인 상품 · 현재 " . ($priceLabel !== '' ? $priceLabel : '가격') . " 기준) ===\n" . implode("\n", $lines)
        . "\n- 고객이 표의 상품을 가리켜(예: '제일 저렴한 걸로', '두 번째 거', '이걸로') 담아 달라고 하면 다시 검색하지 말고 이 표의 id 로 add_to_cart 를 호출한다(quantity 는 권장 수량, 고객이 말한 수량이 있으면 그 수량, 1~99999).\n"
        . "- 이 표에 없는 id 를 만들지 않는다. " . ($priceLabel !== '' ? $priceLabel . '가' : '가격이') . " '문의·판매 중지'인 상품은 담지 말고 그 사실을 알린다. 조건(면적·두께 등)이 바뀌면 search_products 로 다시 찾는다.\n"
        . "- 고객이 '다른 제품', 'A 말고', '다시 추천', '앞에 추천한 제품은 제외'처럼 이 표와 다른 제품을 원하면 search_products 에 exclude_ids(이 표에서 뺄 id)를 넣어 다시 찾는다(같은 상품명의 다른 규격도 빠진다). 결과가 비면 note 대로 '조건에 맞는 다른 제품이 없다'고 말하고, 새 제품을 추천한 것처럼 말하지 않는다.\n"
        . "- 고객이 '좀 더 저렴한 제품'을 원하면 같은 조건(설치 길이·면적 포함)으로 exclude_ids 와 max_est_cost(이 표의 가장 낮은 예상 자재비)를 넣어 찾는다. 표에 이미 더 싼 제품이 있으면 그 제품을 먼저 알려 준다. 규격·수량·단위가 달라 예상 자재비가 없는 제품은 금액을 비교해 더 싸다고 말하지 않는다.\n"
        . "- 설치 길이·면적이 새로 정해져 '몇 개 필요해?'라고 묻거나 이 표의 제품을 최종 비교하면 only_ids(이 표의 id)와 새 length_m·area_m2 로 search_products 를 불러 도구가 계산한 수량·예상 자재비로 답한다(직접 계산 금지).\n"
        . "- 차량 통행처럼 조건이 새로 생기면 새 조건으로 검색하면서 recheck_ids(이 표의 id)를 함께 넘겨, 앞서 추천한 제품이 새 조건에 맞는지(recheck) 알린다. 조건에 맞지 않게 된 제품을 계속 권하지 않는다."
        . (substr_count(implode("\n", $lines), '(가장 저렴)') > 1 ? "\n- '(가장 저렴)'이 여러 개다(같은 금액). '제일 저렴한 것'을 담을 때는 표에서 먼저 나온 제품을 담고, 같은 금액의 다른 제품(이름)도 있다고 한 문장으로 알린다." : '')
        . $basisLine;
}

/**
 * 고객이 말한 통행 조건 (순수 함수) — 그레이팅 하중 등급(search_products traffic)을 GPT 가 넘기지 않았을 때 서버가 채우는 값.
 * 고객 발화(user)만 본다. 안전 쪽으로: 차량 단서가 한 번이라도 있으면 차량(대형차 단서면 truck, 아니면 car), 차량 단서 없이
 * 보행자 단서(주방·실내·인도·보행자 전용·'차는 안 다녀요' 등)만 있으면 pedestrian, 둘 다 없으면 ''(필터 안 함).
 * 2026-11-09 운영 상담: '식당 주방'·'보행자 전용으로' 라고 했는데 대형차용 안전중하중 그레이팅을 추천.
 */
function rag_traffic_context(array $messages): string
{
    return rag_traffic_info($messages)['class'];
}

/**
 * 고객이 말한 통행 조건과 그 확실성 (순수 함수, 2026-11-11) — ['class' => pedestrian·car·truck·'', 'strength' => strong·weak·'', 'last_strong' => bool].
 *  strong(분명한 말): 차량 종류·'차량이 다녀요'·'차량 통행'·톤수 / '사람만'·'보행자 전용'·'차는 안 다녀요'. 고객 말 순서대로 나중 말이 이긴다.
 *  weak(장소로 짐작): 도로·주차장·진입로 → 차량, 주방·실내·인도·공원 → 보행자. 분명한 말이 없을 때만, 차량 쪽을 먼저(안전 쪽).
 *  last_strong: 마지막 고객 말에 분명한 통행 조건이 있음(새로 말한 조건 — 앞서 추천한 제품을 다시 확인할 때 씀).
 * 서버는 strong 이면 GPT 값을 고객 값으로 바로잡고, weak 이면 GPT 가 빠뜨렸을 때만 채운다.
 */
function rag_traffic_info(array $messages): array
{
    $neg = '/(차량|자동차|승용차|트럭|화물차|차)\s*(은|는|이|가|도)?\s*(통행\s*(은|이)?\s*)?(없|안\s*(다니|다녀|들어|지나|올라|와)|못\s*(다니|다녀|들어|지나)|다니지\s*않|들어오지\s*않|지나가지\s*않|안\s*됨|불가|금지)/u';
    $freq = '(?:(?:가끔|간혹|종종|이따금|드물게|자주|많이|조금|거의\s*안|가끔씩)\s*)?';   // '차는 가끔 다녀요'·'차가 거의 안 다녀요'
    $strong = '';
    $weakVehicle = false;
    $weakPed = false;
    $lastStrong = false;
    $users = array_values(array_filter($messages, static fn($m) => ($m['role'] ?? '') === 'user'));
    foreach ($users as $i => $m) {
        $t = mb_strtolower((string) ($m['content'] ?? ''));
        $msgStrong = '';
        if (preg_match($neg, $t)) { $msgStrong = 'pedestrian'; }
        $t = (string) preg_replace($neg, ' ', $t);
        $truck = (bool) preg_match('/트럭|화물차|덤프|대형\s*차|버스|지게차|중장비|레미콘|탑차|트레일러|굴삭기|포크레인/u', $t);
        $tons = preg_match_all('/(\d+(?:\.\d+)?)\s*톤/u', $t, $tm) ? array_map('floatval', $tm[1]) : [];
        foreach ($tons as $ton) { if ($ton >= 3) { $truck = true; } }
        if ($truck) {
            $msgStrong = 'truck';
        } elseif ($tons || preg_match('/승용차|자동차|자가용|suv|택시|오토바이|차량\s*(이|도|은|는)?\s*' . $freq . '(다니|다녀|지나|들어|올라|통행|출입)|차량\s*통행|차\s*(가|도|는|들이)?\s*' . $freq . '(다니|다녀|지나|들어|올라|통행|출입)/u', $t)) {
            $msgStrong = 'car';   // '가끔'·'거의 안'이라도 차량이 다니면 차량(안전 쪽)
        } elseif ($msgStrong === '' && preg_match('/사람만|사람\s*만\s*다|보행자\s*(전용|만)|보행\s*전용|도보\s*전용|(사람|보행자)\s*(이랑|하고|과|와)\s*(자전거|유모차|휠체어)\s*만/u', $t)) {
            $msgStrong = 'pedestrian';
        }
        if ($msgStrong !== '') {
            $strong = $msgStrong;
            $lastStrong = $i === count($users) - 1;
        }
        if (preg_match('/차량|주차|차도|(?<!보)도로|진입로/u', $t)) { $weakVehicle = true; }
        if (preg_match('/보행|도보|주방|부엌|식당|화장실|욕실|실내|베란다|발코니|옥상|인도|보도(?!\s*블)|공원|산책로|놀이터|정원|복도|매장\s*안|가게\s*안|집\s*안|건물\s*안/u', $t)) { $weakPed = true; }
    }
    if ($strong !== '') {
        return ['class' => $strong, 'strength' => 'strong', 'last_strong' => $lastStrong];
    }
    if ($weakVehicle) {
        return ['class' => 'car', 'strength' => 'weak', 'last_strong' => false];
    }
    return ['class' => $weakPed ? 'pedestrian' : '', 'strength' => $weakPed ? 'weak' : '', 'last_strong' => false];
}

/** 품목 이름에 붙은 길이를 제품 1개 길이로 볼 최대값(mm) — 관 6m 까지. 더 길면('길이 10m 그레이팅') 설치 길이일 수 있어 서버가 정하지 않는다 */
const RAG_PRODUCT_LENGTH_MAX_MM = 6000;
/** 관이 아닌 품목(그레이팅·수로관·경계석 등)의 1개 길이로 볼 최대값(mm) — 등록 규격 대부분 1~2.5m. 넘으면 설치 길이일 수 있어 확인 질문 */
const RAG_PRODUCT_LENGTH_MAX_MM_GENERAL = 3000;

/**
 * 고객 말에서 분명히 확인되는 검색 조건 (순수 함수, 2026-11-11 · 2026-11-12 모호한 말 구분 추가) — 서버가 GPT 검색 입력을 바로잡을 때만 쓴다(말하지 않은 조건은 만들지 않음).
 *  width_mm          '폭 500mm'·'폭은 400으로'·'50센테 폭'·'W500'(단위 없으면 mm)
 *  product_length_mm 제품 1개 길이 — '길이 1m 그레이팅'·'길이는 2m인 제품'·'제품 길이 1000'·'길이 2m짜리'·'L1000'
 *  length_m          설치 총 길이 — '설치 구간이 총 20m'·'총 20m'·'연장 50m'·'20m 구간'·'20m 설치'·'20m 필요해'
 *  상대 변경         '길이만 두 배로'·'폭을 절반으로' — 앞서 말한 값이 하나로 정해질 때만 곱한다(제품 길이와 설치 길이가 둘 다 있거나 없으면 모호)
 * 고객 말 순서대로 읽어 나중 값이 이긴다('폭은 400으로 바꾸고' → 400). last: 마지막 고객 말에서 말한 칸. widths: 말한 폭 전부.
 * 마지막 고객 말만 따로 본다(확인 질문 근거):
 *  ambiguous  어느 길이인지 말에 없음(length_unclear: '길이는 10m'·'10미터길이에') · 1개 길이로 보기엔 너무 긴 '짜리'(piece_too_long: '길이 10m짜리 그레이팅')
 *             · 상대 변경 대상이 모호(relative_length: 제품 길이·설치 길이가 둘 다 있거나 없음)
 *  unlabeled  치수 이름 없이 말한 숫자(mm) — '500짜리 수로관'(폭인지 깊이인지 말에 없음)
 * @return array{cond: array<string,float>, released: array<string,bool>, last: list<string>, widths: list<float>,
 *               ambiguous: list<array{kind:string, text:string, value_m?:float, factor?:float}>, unlabeled: list<float>}
 */
function rag_explicit_conditions(array $messages): array
{
    $num   = '(\d+(?:\.\d+)?)';
    $uAll  = '\s*(mm|㎜|밀리|cm|㎝|센티|센치|센테|미터|m)?';
    $uM    = '\s*(미터|m)';
    $noun  = '(?:제품|자재|그레이팅|수로관|덮개|뚜껑|트렌치|경계석|블록|블럭|플륨관|커버|관)';
    $pats = [
        'width_mm'          => ['/(?:폭|너비)\s*(?:은|는|이|가|:)?\s*(?:약\s*)?' . $num . $uAll . '/u', '/' . $num . $uAll . '\s*(?:짜리\s*)?(?:폭|너비)/u',
                                '/(?<![a-z])w\s*=?\s*' . $num . $uAll . '/iu'],   // W500(규격 표기 — 폭)
        'product_length_mm' => ['/(?:제품|1\s*개|한\s*개|개당|하나|낱개)\s*(?:의\s*)?길이\s*(?:는|가|이|:)?\s*(?:약\s*)?' . $num . $uAll . '/u',
                                '/길이\s*(?:는|가|이|:)?\s*(?:약\s*)?' . $num . $uAll . '\s*(?:인|짜리|의|되는)?\s*' . $noun . '/u',
                                '/길이\s*(?:는|가|이|:)?\s*' . $num . $uAll . '\s*짜리/u',
                                '/(?<![a-z])l\s*=?\s*' . $num . $uAll . '(?![a-z])/iu',   // L1000(규격 표기 — 길이)
                                '/(?<![\d.])' . $num . $uM . '\s*짜리/u',   // '1m짜리 그레이팅'·'2미터짜리 수로관'(1개 길이 — 길면 확인)
                                // '폭 400 길이 1m'처럼 폭과 붙여 말한 길이 = 제품 크기(3m 이하만 — '폭 500이고 길이는 10m'는 설치 길이일 수 있어 확인)
                                '/(?:폭|너비)\s*(?:은|는|이|가|:)?\s*\d+(?:\.\d+)?\s*(?:mm|㎜|cm|㎝|센티|센치|센테|미터|m)?\s*(?:이고|에|,|·|x|×|\*)?\s*길이\s*(?:는|가|이|:)?\s*(?:약\s*)?' . $num . $uAll . '/u'],
        'length_m'          => ['/(?:설치|시공)\s*(?:구간|길이|연장|거리)?\s*(?:이|은|는|가|:)?\s*(?:총\s*)?(?:약\s*)?' . $num . $uM . '/u',
                                '/(?:총|전체)\s*(?:길이|연장|구간|거리)?\s*(?:이|은|는|가|:)?\s*(?:약\s*)?' . $num . $uM . '/u',
                                '/(?:구간|연장)\s*(?:이|은|는|가|:)?\s*(?:총\s*)?(?:약\s*)?' . $num . $uM . '/u',
                                '/' . $num . $uM . '\s*(?:구간|연장)/u',
                                '/' . $num . $uM . '\s*(?:정도|쯤|가량|내외)?\s*(?:를|을|가|이)?\s*(?:설치|시공|깔|놓|필요|들어)/u'],
    ];
    $rel = ['width_mm' => '/(?:폭|너비)\s*(?:은|는|조건은)?\s*(?:상관\s*(?:없|없이)|무관|아무거나)/u', 'product_length_mm' => '/(?:제품\s*)?길이\s*(?:은|는|조건은)?\s*(?:상관\s*(?:없|없이)|무관|아무거나)/u'];
    // '배' 다음이 '로·만큼·정도'·띄어쓰기·끝일 때만 배수 — '폭 300 배수로'의 '배수로'를 300배로 읽어 폭 90000mm 가 되던 문제(2026-11-12 운영 #233)
    $mulRe = '/(폭|너비|길이)\s*(?:만|을|를|은|는|도)?\s*(?:(두|세|네|\d+(?:\.\d+)?)\s*배(?=로|만큼|정도|$|[\s.,!?])|(절반|반\s*으로))/u';
    $factor = static fn(string $a, string $b): float => $b !== '' ? 0.5 : (float) (['두' => 2, '세' => 3, '네' => 4][$a] ?? (float) $a);
    $cond = $released = [];
    $widths = [];
    $last = [];
    $ambiguous = [];
    $unlabeled = [];
    $users = array_values(array_filter($messages, static fn($m) => ($m['role'] ?? '') === 'user'));
    foreach ($users as $i => $m) {
        $t = (string) ($m['content'] ?? '');
        $isLast = $i === count($users) - 1;
        // 품목 이름에 붙은 길이를 1개 길이로 볼 최대값 — 관(흄관·PE관 등)은 6m, 그 밖(그레이팅·수로관·경계석 등)은 3m
        $maxPiece = preg_match('/흄관|이중벽관|다중벽관|pe\s*관|배수관|하수관|우수관|파이프|관경/iu', $t) ? RAG_PRODUCT_LENGTH_MAX_MM : RAG_PRODUCT_LENGTH_MAX_MM_GENERAL;
        $hits = [];   // [offset, key, value, text]
        $spans = [];  // 칸을 정한 말의 위치(모호한 말 찾기에서 뺌)
        foreach ($pats as $k => $list) {
            foreach ($list as $re) {
                if (!preg_match_all($re, $t, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) { continue; }
                foreach ($mm as $x) {
                    $n = (float) $x[1][0];
                    $u = mb_strtolower((string) ($x[2][0] ?? ''));
                    $v = match ($k) {
                        'width_mm'          => ai_parse_mm($x[1][0] . $u),
                        'product_length_mm' => $u === '' ? ($n <= 10 && !preg_match('/^l/iu', $x[0][0]) ? round($n * 1000, 1) : round($n, 1)) : ai_parse_mm($x[1][0] . $u),
                        'length_m'          => $n > 0 ? $n : null,
                    };
                    if ($k === 'product_length_mm' && preg_match('/^(폭|너비)/u', $x[0][0]) && ($v === null || $v > RAG_PRODUCT_LENGTH_MAX_MM_GENERAL)) { continue; }   // 폭과 붙인 긴 길이는 칸을 정하지 않음(모호한 길이로)
                    if ($k === 'width_mm' && $u === '' && $n < 100) {   // '폭 30'(단위 없음) — 30mm 인지 30cm 인지 말에 없음(등록 폭은 대부분 100mm 이상) → 확인
                        $spans[] = [$x[0][1], $x[0][1] + strlen($x[0][0])];
                        if ($isLast) { $ambiguous[] = ['kind' => 'unit_unclear', 'text' => trim($x[0][0]), 'value_m' => $n / 1000]; }
                        continue;
                    }
                    $spans[] = [$x[0][1], $x[0][1] + strlen($x[0][0])];
                    // 품목 이름에 붙은 긴 길이('길이 10m짜리 그레이팅')는 1개 길이인지 설치 길이인지 말로 확인되지 않음 → 넣지 않고 확인 질문 근거로
                    if ($k === 'product_length_mm' && $v !== null && $v > $maxPiece && !preg_match('/제품|개|개당|하나|낱개/u', mb_substr($x[0][0], 0, 6))) {
                        if ($isLast) { $ambiguous[] = ['kind' => 'piece_too_long', 'text' => trim($x[0][0]), 'value_m' => round($v / 1000, 3)]; }
                        continue;
                    }
                    if ($v !== null && $v > 0) { $hits[] = [$x[0][1], $k, (float) $v, $x[0][0]]; }
                }
            }
        }
        foreach ($rel as $k => $re) {
            if (preg_match($re, $t, $rm, PREG_OFFSET_CAPTURE)) { $hits[] = [$rm[0][1], $k, null, $rm[0][0]]; }
        }
        if (preg_match_all($mulRe, $t, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $x) {
                $hits[] = [$x[0][1], in_array($x[1][0], ['폭', '너비'], true) ? 'mul:width' : 'mul:length', $factor((string) ($x[2][0] ?? ''), (string) ($x[3][0] ?? '')), $x[0][0]];
                $spans[] = [$x[0][1], $x[0][1] + strlen($x[0][0])];
            }
        }
        usort($hits, static fn($a, $b) => $a[0] <=> $b[0]);
        foreach ($hits as [, $k, $v, $txt]) {
            if (str_starts_with($k, 'mul:')) {   // 상대 변경: 대상이 하나로 정해질 때만
                $onlyOne = (isset($cond['product_length_mm']) xor isset($cond['length_m']));
                $target = $k === 'mul:width' ? (isset($cond['width_mm']) ? 'width_mm' : '')
                    : ($onlyOne ? (isset($cond['product_length_mm']) ? 'product_length_mm' : 'length_m') : '');
                if ($target === '') {
                    if ($isLast) { $ambiguous[] = ['kind' => $k === 'mul:width' ? 'relative_width' : 'relative_length', 'text' => trim($txt), 'factor' => $v]; }
                    continue;
                }
                $cond[$target] = round($cond[$target] * $v, 3);
                if ($target === 'width_mm') { $widths[] = $cond[$target]; }
                if ($isLast) { $last[$target] = true; }
                continue;
            }
            if ($v === null) { unset($cond[$k]); $released[$k] = true; }
            else { $cond[$k] = $v; unset($released[$k]); if ($k === 'width_mm') { $widths[] = $v; } }
            if ($isLast) { $last[$k] = true; }
        }
        if (!$isLast) { continue; }
        $free = static function (int $off) use ($spans): bool {
            foreach ($spans as [$a, $b]) { if ($off >= $a && $off < $b) { return false; } }
            return true;
        };
        // 어느 길이인지 말에 없는 길이('길이는 10m', '10미터길이에')
        foreach (['/길이\s*(?:는|가|이|:)?\s*(?:약\s*)?' . $num . $uM . '/u', '/' . $num . $uM . '\s*길이/u'] as $re) {
            if (!preg_match_all($re, $t, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) { continue; }
            foreach ($mm as $x) {
                if ($free($x[1][1])) { $ambiguous[] = ['kind' => 'length_unclear', 'text' => trim($x[0][0]), 'value_m' => (float) $x[1][0]]; }
            }
        }
        // 치수 이름 없이 말한 숫자('500짜리 수로관') — 앞에 폭·높이·직경 같은 이름이나 D·Ø·W 같은 표기가 없을 때만
        if (preg_match_all('/(?<![\d.])(\d{2,4})\s*(mm|㎜|밀리|cm|㎝|센티|센치|센테)?\s*(?:짜리|인\s*' . $noun . '|' . $noun . ')/u', $t, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $x) {
                $before = substr($t, max(0, $x[1][1] - 24), min(24, $x[1][1]));
                if (!$free($x[1][1]) || preg_match('/(폭|너비|길이|높이|두께|깊이|직경|지름|내경|외경|관경|호칭|규격|[a-zA-Zφ∅Ø])\s*(?:은|는|이|가|:|=)?\s*(?:약\s*)?$/u', $before)) { continue; }
                $unlabeled[] = (float) $x[1][0] * (preg_match('/^(cm|㎝|센티|센치|센테)$/u', (string) ($x[2][0] ?? '')) ? 10 : 1);   // '50센치짜리' → 500mm
            }
        }
        // 기준 없는 상대 변경('좀 더 넓은 거'·'조금 더 짧은 걸로') — 얼마나 바꿀지 말에 없음 → 앞 조건 그대로 두고 확인
        if (preg_match('/(?:좀|조금|약간|살짝|훨씬)?\s*더\s*(넓|좁|길|짧|크|작|두껍|얇)(?:은|게|었|던|ㄴ|운)/u', $t, $vm)) {
            $ambiguous[] = ['kind' => 'relative_vague', 'text' => trim($vm[0]), 'dim' => in_array($vm[1], ['넓', '좁'], true) ? 'width' : (in_array($vm[1], ['길', '짧'], true) ? 'length' : 'size')];
        }
    }
    $seen = [];
    $ambiguous = array_values(array_filter($ambiguous, static function (array $a) use (&$seen): bool {   // 같은 말이 여러 형태에 걸리면 한 번만
        $key = $a['kind'] . '|' . ($a['value_m'] ?? $a['factor'] ?? '');
        if (isset($seen[$key])) { return false; }
        $seen[$key] = true;
        return true;
    }));
    return ['cond' => $cond, 'released' => $released, 'last' => array_keys($last), 'widths' => $widths, 'ambiguous' => $ambiguous, 'unlabeled' => array_values(array_unique($unlabeled))];
}

/** 검색어의 품목 종류 (순수 함수) — 조건 유지(이전 표와 같은 품목인지) 판단용. 모르면 '' */
/** 품목의 쓰는 곳(용도) 말 — 같은 품목 상담에서 검색어에 유지한다(수로 덮개 ↔ 집수정 덮개 구분) */
const RAG_USE_WORD = '/수로|배수로|측구|트렌치|맨홀|집수정/u';

/**
 * 고객 말의 제품 형태 말 후보 (순수 함수, 2026-11-11) — '날개형은 안돼??' → ['날개형']. ○○형·○○무늬만, 조사는 뗀다.
 * 크기·종류를 뜻하는 말(대형·중형·소형·유형 등)은 뺀다. 카탈로그에 실제로 있는 말인지는 rag_process 가 확인(ai_missing_terms_registered).
 * @return list<string>
 */
function rag_form_terms(string $msg): array
{
    $out = [];
    foreach (preg_split('/[^가-힣A-Za-z]+/u', $msg) ?: [] as $tok) {
        $tok = (string) preg_replace('/(으로|이나|이요|로|은|는|이|가|을|를|도|만|요)$/u', '', (string) $tok);
        if (mb_strlen($tok) < 2 || preg_match('/^(대형|중형|소형|초대형|유형|모형|형태|정형|변형|체형|기형|어떤형)$/u', $tok)) { continue; }
        if (preg_match('/(형|무늬)$/u', $tok)) { $out[$tok] = true; }
    }
    return array_slice(array_keys($out), 0, 3);
}

/** '과한 제품 같은데'·'오버스펙'·'너무 튼튼한' — 직전 제품이 필요 이상이라는 말인지 (순수 함수) */
function rag_wants_lighter(string $msg): bool
{
    return preg_match('/과한|과하|과해|과잉|오버\s*스펙|필요\s*이상|너무\s*(튼튼|무겁|무거운|강한|센)/u', $msg) === 1;
}

/** 통행 조건 낱말 목록(rag_traffic_info)에 없는 설치 장소를 고객이 말했는지 (순수 함수, 12-23) — 말했으면 GPT 가 장소로 판단한 보행자 조건을 그대로 둔다 */
function rag_place_hint(array $messages): bool
{
    $t = implode(' ', array_map(static fn($m) => ($m['role'] ?? '') === 'user' ? (string) ($m['content'] ?? '') : '', $messages));
    return preg_match('/카페|병원|학교|유치원|어린이집|매장|상가|사무실|현관|계단|마당|테라스|수영장|샤워|탈의|옥외\s*데크|데크|캠핑|펜션|텃밭|화단/u', $t) === 1;
}

/** 직전 표 제품이 모두 가장 낮은 하중 등급(상품명 등급 — 보행자용)인지 (순수 함수 — 행은 ai_rows_by_ids) */
function rag_all_lowest_grade(array $rows): bool
{
    return $rows !== [] && !array_filter($rows, static fn($r) => ai_load_class_of($r) !== 'pedestrian');
}

/** 직전 표가 이미 가장 낮은 하중 등급이라는 안내 (순수 함수) — 고객에게 그대로 전하는 문장 */
function rag_already_lowest_note(array $names): string
{
    $names = array_values(array_unique(array_filter(array_map('strval', $names))));
    return '직전에 보여 드린 ' . implode(', ', array_slice($names, 0, 4)) . '은(는) 모두 상품명에 하중 등급(중하중·안전중하중) 표기가 없는 가장 낮은 하중 등급(보행자용) 제품입니다.';
}

/**
 * 대체품 표(도구 substitute)인데 답에 '찾은 품목이 아니다'는 말이 없으면 안내 문장을 둘째 문단에 넣는다 (순수 함수, 2026-11-11 — 운영 상담 #193).
 * 프롬프트로도 시키지만 GPT 가 빠뜨리면 고객은 표의 제품을 찾은 품목(수로용)으로 알게 되고 다음 턴 안내와 어긋난다.
 * @param list<array{searched?:string, note?:string}> $subs 이번 턴 search_products 의 substitute
 */
function rag_substitute_note(string $text, array $subs): string
{
    if (!$subs) { return $text; }
    $sub = end($subs);
    $note = trim((string) ($sub['note'] ?? ''));
    if ($note === '' || trim($text) === '') { return $text; }
    // 2026-11-12: GPT 가 같은 내용을 덜 구체적으로 따로 말하면(예: "'그레이팅 수로용'은 안전중하중 등급 이상이라 제외되었습니다") 중복 — 그 문장은 빼고 서버 안내 한 번만
    $text = rag_drop_substitute_sentences($text, (string) ($sub['searched'] ?? ''));
    if (mb_strpos($text, $note) !== false) { return $text; }
    $paras = array_values(array_filter(preg_split('/\n{2,}/u', trim($text)) ?: [], static fn($p) => trim((string) $p) !== ''));
    $at = ($paras && !preg_match('/^\s*[-•]/u', (string) $paras[0])) ? 1 : 0;   // 첫 문단이 제품 목록이면 맨 앞에
    array_splice($paras, $at, 0, [$note]);
    return implode("\n\n", $paras);
}

/**
 * 유사 제품 표(도구 similar)인 턴의 답 — 첫 문장을 AI_SIMILAR_LEAD('요청하신 조건과 일치하는 상품이 없어 대안으로 상품을 안내해 드립니다.' — 톤 가이드 5-2)로 고정하고,
 * GPT 가 따로 쓴 '…제품이 없습니다·찾을 수 없습니다·보여드리지 않았습니다' 문장은 뺀다 (순수 함수, 사용자 요청 2026-11-26).
 * 무엇이 다른지(detail)는 둘째 줄에 한 번. 제품 줄('- ')은 건드리지 않는다.
 */
function rag_similar_lead(string $text, array $similars, string $style = 'quick'): string
{
    if (!$similars) { return $text; }
    $sim    = end($similars);
    $lead   = trim((string) ($sim['lead'] ?? ''));
    $detail = trim((string) ($sim['detail'] ?? ''));
    if ($lead === '') { return $text; }
    // 한 단계 높은 하중 등급 대안: 일반 상담은 한 문장으로(톤 가이드 5-2, 마스터님 12-17), 빠른 상담은 대안 문장 + '요청하신 등급보다 한 단계 높은 상품입니다.'
    if ($style !== 'quick' && $detail === AI_HIGHER_GRADE_DETAIL) {
        $text   = str_replace($detail, '', $text);
        $lead   = AI_HIGHER_GRADE_LEAD_GENERAL;
        $detail = '';
    }
    $lines = preg_split('/\n/u', trim($text)) ?: [];
    $keep  = [];
    foreach ($lines as $ln) {
        $t = trim($ln);
        if ($t !== '' && !preg_match('/^\s*[-•]/u', $t)
            && preg_match('/(제품|규격|상품|등급)[^.\n]{0,30}(없습니다|없어요|없어\s|찾을 수 없|찾지 못|등록되어 있지 않|보여\s*드리지 않|추천하지 않)|유사한 (?:제품|상품)을 (?:추천|안내)|대안으로|가장 가까운/u', $t) === 1) {
            continue;   // 서버 안내와 같은 말(없음·대신) — 한 번만
        }
        $keep[] = $ln;
    }
    $body = implode("\n", $keep);
    if ($detail !== '') { $body = str_replace($detail, '', $body); }   // 무엇이 다른지(detail)는 서버가 둘째 줄에 한 번만 — 모델이 따로 쓴 같은 문장은 뺀다(gpt-6-luna 시험 12-10)
    $body = trim((string) preg_replace('/\n{3,}/u', "\n\n", (string) preg_replace('/^[ \t]+$/mu', '', $body)));
    return $lead . ($detail !== '' ? "\n" . $detail : '') . ($body !== '' ? "\n\n" . $body : '');
}

/**
 * 일치하는 상품이 없는 턴의 답 — 고정 문장(AI_NO_MATCH_TEXT)으로 시작하고, GPT 가 따로 쓴 '없습니다·찾지 못했습니다·등록되어 있지 않습니다'
 * 문장과 같은 뜻의 되묻기는 뺀다 (순수 함수, 톤 가이드 5-2 — 마스터님 12-17: 검색어 나열·'등록' 표현 없이 두 상담 같은 문장).
 */
function rag_no_match_lead(string $text): string
{
    $fixed = AI_NO_MATCH_TEXT;
    $body  = str_replace($fixed, '', $text);
    $sents = preg_split('/(?<=[.?!])\s+|\n/u', trim($body)) ?: [];
    $keep  = [];
    foreach ($sents as $t) {
        $t = trim((string) $t);
        if ($t === '') { continue; }
        if (preg_match('/(제품|상품|규격|품목)[^.?!\n]{0,40}(없습니다|없어요|없네요|찾지 못|찾을 수 없|등록되어 있지 않|등록되지 않|확인되지 않)|다시 찾아\s*드릴(?:까요|게요)|다시 찾아드릴|바꿔\s*(?:다시|말씀)/u', $t) === 1) {
            continue;
        }
        $keep[] = $t;
    }
    $rest = trim(implode(' ', $keep));
    return $fixed . ($rest !== '' ? "\n\n" . $rest : '');
}

/**
 * 대체품 표의 답에서 '찾은 품목이 없다·제외됐다·대체품이다'를 GPT 가 따로 말한 문장을 뺀다 (순수 함수, 2026-11-12 — 운영 상담 #227 중복).
 * 제품 줄('- '로 시작)은 건드리지 않는다. 찾은 품목 말(용도 말 '수로용' 등, 없으면 검색어)과 제외·대체 말이 함께 있는 문장만.
 */
function rag_drop_substitute_sentences(string $text, string $searched): string
{
    $keys = preg_match_all('/\S*(?:수로|배수로|측구|트렌치|맨홀|집수정)\S*/u', $searched, $m) ? $m[0] : [];
    if (!$keys) { $keys = [str_replace(' ', '', $searched)]; }
    $keys = array_values(array_filter(array_map(static fn($k) => (string) preg_replace("/['\"]/u", '', str_replace(' ', '', (string) $k)), $keys)));
    if (!$keys) { return $text; }
    $out = [];
    foreach (explode("\n", $text) as $line) {
        if (preg_match('/^\s*[-•]/u', $line)) { $out[] = $line; continue; }
        $kept = [];
        foreach (preg_split('/(?<=[.!?])\s+/u', $line) ?: [$line] as $sen) {
            $c = (string) preg_replace("/[\s'\"]/u", '', (string) $sen);
            $hit = false;
            foreach ($keys as $k) {
                if (mb_strpos($c, $k) !== false && preg_match('/없|아닌|아니|아닙|않|대신|대체|대안|제외|뺐|빼|빠|이상이라|과잉|높은\s*(하중\s*)?등급/u', (string) $sen)) { $hit = true; break; }
            }
            // 검색어를 줄여 말한 문장('보행자용 수로 그레이팅과 일치하는 상품이 없습니다')·'대안으로 …'도 서버 안내와 같은 말(마스터님 12-23 — 같은 안내 한 번만)
            if (!$hit && preg_match('/일치하는\s*(?:상품|제품)(?:은|이|을)?\s*(?:없|찾)|대안(?:으로|\s*상품)/u', (string) $sen)) { $hit = true; }
            if (!$hit) { $kept[] = $sen; }
        }
        $out[] = implode(' ', $kept);
    }
    return trim((string) preg_replace('/\n{3,}/u', "\n\n", implode("\n", $out)));
}

/**
 * 장소로 통행 조건을 짐작한 상식 문장 걸러내기 (순수 함수, 2026-11-12 — 운영 상담 #224·#226 '식당 주방은 보행자 전용 구역이므로').
 * 프롬프트로도 금지하지만 지켜지지 않아 서버가 뺀다: '(장소)은 보행자 (전용) 구역이므로,' 같은 앞부분만 지우고 뒤 문장은 둔다.
 * 문장 전체가 그 판단뿐이면('주방은 보행자 전용 구역입니다') 그 문장을 뺀다.
 */
function rag_strip_place_inference(string $text): string
{
    $place = '(?:식당\s*)?(?:주방|부엌|화장실|실내|베란다|인도|공원|마당|정원|사무실|가게|매장|복도|옥상)';
    $zone  = '(?:(?:일반적으로|보통|주로)\s*)?(?:보행자\s*(?:전용\s*)?(?:구역|공간|장소|지역)|사람만\s*다니는\s*(?:곳|구역|공간)|차량이?\s*(?:다니지|통행하지|들어오지)\s*않는\s*(?:곳|구역|공간|장소))';
    $lead  = "/{$place}[^.!?\n]{0,12}?(?:은|는|이|의 경우)\s*{$zone}\s*(?:이므로|이라서|이라|이니|이기\s*때문에|으로\s*(?:간주|분류|보)(?:되|아야\s*하|아)?(?:므로|기\s*때문에|어서))\s*,?\s*/u";
    $text = (string) preg_replace($lead, '', $text);
    // 문장 전체가 장소 판단뿐: '주방은 보행자 전용 구역입니다'·'식당 주방에 사용할 배수관 뚜껑이라면 보행자 전용 구역으로 분류해야 합니다'(#197)
    $whole = "/[^.!?\n]*{$place}[^.!?\n]{0,30}?{$zone}\s*(?:입니다|이에요|으로\s*(?:간주|분류)(?:됩니다|해야\s*합니다|할\s*수\s*있습니다))[.!]?\s*/u";
    return trim((string) preg_replace($whole, '', $text));
}

/**
 * 제조사 자료 출처를 답 글에서 빼기 (순수 함수, 2026-11-12 사용자 요청 — 출처는 화면 하단 '참고 자료: 제조사 제품 자료'로만).
 * '(주)가야스틸 자료에 따르면,'·'가야스틸의 설명에 따르면'·'제조사 자료에 따르면' 같은 앞말만 지운다(내용은 그대로).
 * @param list<string> $makers 이번 답에 쓰인 제조사 이름(material_sources)
 */
function rag_strip_source_phrases(string $text, array $makers): string
{
    $names = ['제조사'];
    foreach ($makers as $m) {
        $core = trim((string) preg_replace('/\(주\)|㈜|주식회사|\s+/u', '', (string) $m));
        if ($core !== '') { $names[] = preg_quote($core, '/'); }
    }
    $re = '/(?:(?:\(주\)|㈜|주식회사)\s*)?(?:' . implode('|', array_unique($names)) . ')(?:\(주\)|㈜)?(?:의)?\s*(?:제품\s*|공개\s*)?(?:자료|설명|안내|소개|카탈로그)(?:에서|에|를)?\s*(?:따르면|의하면|보면)\s*,?\s*/u';
    return (string) preg_replace($re, '', $text);
}

/** 답의 한 문장에 찾은 품목(용도 말, 없으면 검색어)과 '없다·아니다·대신' 말이 함께 있는지 (순수 함수) */
function rag_mentions_substitute(string $text, string $searched): bool
{
    $keys = preg_match_all('/\S*(?:수로|배수로|측구|트렌치|맨홀|집수정)\S*/u', $searched, $m) ? $m[0] : [];
    if (!$keys) { $keys = [str_replace(' ', '', $searched)]; }
    foreach (preg_split('/(?<=[.!?])\s+|\n+/u', $text) ?: [] as $sen) {
        $c = str_replace(' ', '', (string) $sen);
        foreach ($keys as $k) {
            $k = str_replace(' ', '', (string) $k);
            if ($k !== '' && mb_strpos($c, $k) !== false && preg_match('/없|아닌|아니|않|대신|대체/u', (string) $sen) === 1) { return true; }
        }
    }
    return false;
}

/**
 * 표에 없는 형태 말(날개형 등)의 등록 규격이 답에 없으면 한 문장을 둘째 문단에 넣는다 (순수 함수, 2026-11-11 — 운영 상담 #199:
 * 도구는 '플륨관용(날개형U-TYPE) 185·285·295·385mm'를 넘겼는데 GPT 가 '다른 폭을 가질 수 있습니다'로 흐림).
 * @param array<string,string> $registered [형태 말 => 등록 규격 글('플륨관용(날개형U-TYPE) 185·285·295·385mm')]
 */
function rag_registered_note(string $text, array $registered): string
{
    if (trim($text) === '') { return $text; }
    $add = [];
    foreach ($registered as $term => $reg) {
        $reg = trim((string) $reg);
        if ($reg === '' || !preg_match('/\d+/u', $reg, $m) || mb_strpos($text, $m[0]) !== false) { continue; }   // 등록 치수 숫자가 이미 답에 있으면 그대로
        $add[] = "'{$term}' 제품은 {$reg} 규격만 등록되어 있습니다.";
    }
    if (!$add) { return $text; }
    $paras = preg_split('/\n{2,}/u', trim($text)) ?: [trim($text)];
    array_splice($paras, 1, 0, [implode(' ', $add)]);
    return implode("\n\n", $paras);
}

/**
 * 같은 평가('가장 경제적'·'가장 저렴')를 제품 줄과 마지막 문단에서 두 번 말하면 제품 줄 쪽 문장을 뺀다 (순수 함수, 2026-11-11 — 운영 상담 #199).
 * 평가는 마지막 추천 문단에 한 번만(사용자 요청). 제품 줄('- '로 시작)에서 그 문장만 빼고 나머지 설명·수량·금액은 그대로.
 */
function rag_dedupe_evaluation(string $text): string
{
    $eval = '/가장\s*(경제적|저렴)/u';
    $lines = explode("\n", $text);
    $hasFinal = false;
    foreach ($lines as $ln) {
        if (!preg_match('/^\s*[-•]/u', $ln) && preg_match($eval, $ln)) { $hasFinal = true; break; }
    }
    if (!$hasFinal) { return $text; }
    foreach ($lines as $i => $ln) {
        if (!preg_match('/^\s*[-•]/u', $ln) || !preg_match($eval, $ln)) { continue; }
        $parts = preg_split('/(?<=[.!?])\s+/u', $ln) ?: [$ln];
        $kept = array_values(array_filter($parts, static fn($p) => !preg_match($eval, (string) $p)));
        if ($kept) { $lines[$i] = rtrim(implode(' ', $kept)); }
    }
    return implode("\n", $lines);
}

/**
 * 검색 없이 답하면 안 되는 턴인지 (순수 함수, 2026-11-12 — 운영 상담 #228 '날개형은 안돼??'·#233 '마당에 폭 300 배수로 20m 덮개').
 * ① 직전 표가 있고 고객이 카탈로그에 있는 형태 말(날개형 등)을 새로 말함 ② 고객이 이번 말에 폭·제품 길이를 말하고 품목(그레이팅·수로관·관 등)을 알 수 있음.
 * 이런 턴에 GPT 가 검색하지 않고 '등록되어 있지 않다'·'특수 제작' 등으로 답하면 rag_process 가 search_products 를 한 번 강제한다.
 * '과한' 등 서버가 검색하지 말라고 안내한 턴($noSearch)은 제외.
 */
function rag_must_search(string $lastUser, array $explicit, array $formTerms, bool $hasRecent, string $recentQuery, bool $noSearch): bool
{
    if ($noSearch) { return false; }
    if ($hasRecent && $formTerms) { return true; }
    $dims = array_intersect((array) ($explicit['last'] ?? []), ['width_mm', 'product_length_mm']);
    return $dims !== [] && (rag_product_family($lastUser) !== '' || rag_product_family($recentQuery) !== '');
}

/**
 * 바로 묻는 질문인지 (순수 함수, 마스터님 결정 2026-12-22) — 품목 이름과 함께 있는지·파는지·가격·단가·얼마·몇 m짜리·길이가 몇인지를 물음.
 * 예: '흄관 300mm 있어요? 길이는 몇 미터짜리예요?'·'PE 이중벽관 200 가격 알려 주세요'·'파형강관 600 파나요?'.
 * '찾고 있어요'처럼 '~고 있다'는 묻는 말이 아니다. 이런 턴은 필수 항목(설치 장소·길이 등)을 되묻기 전에 search_products 를 먼저 부른다(rag_process). '경계석 찾고 있어요'·'추천해 주세요'는 해당 없음.
 */
function rag_direct_inquiry(string $text): bool
{
    if (rag_inquiry_family($text) === '' && !(ai_model_code_enabled() && ai_model_codes_in($text))) { return false; }   // 품목 이름 없이 모델명만('NS-03 있어요?')도
    return preg_match('/(?<!고)(?<!고\s)있(?:어요|어\s*\?|나요|습니까|는지|을까요|냐|니)|파(?:나요|시나요|세요|는지)|판매\s*(?:하|되|중)|가격|얼마|단가|몇\s*(?:m|미터|메타)\s*짜리|길이(?:는|가)\s*(?:몇|얼마)/u', $text) === 1;
}

/** 바로 묻는 질문의 품목 (순수 함수) — rag_product_family 에 관류·측구 이름을 더함(검색 강제 판단에만 씀, rag_product_family 는 그대로) */
function rag_inquiry_family(string $text): string
{
    if (($f = rag_product_family($text)) !== '') { return $f; }
    $q = str_replace(' ', '', $text);
    if (preg_match('/측구|플륨/u', $q) === 1) { return '수로관'; }
    if (preg_match('/PE관|PVC관|유공관|파형강관|강관|우수관|하수관|THP관|HDPE관/iu', $q) === 1) { return '관'; }
    if (preg_match('/보도블[록럭]|인터로킹|점토블[록럭]|잔디블[록럭]|경계블[록럭]|연석/u', $q) === 1) { return '블록'; }
    return '';
}

/**
 * 길이로 까는 자재(그레이팅·수로관·관)에 면적(㎡)을 묻는 문장 바로잡기 (순수 함수, 2026-11-12 — 운영 상담 #224·#226 '배수관 뚜껑의 면적(㎡) 또는 수량').
 * 프롬프트로도 고쳤지만 남으면 '면적(㎡) (또는 수량)'을 그 자재의 치수(폭·설치 길이 / 관경·총 길이)로 바꾼다. 블록·포장재 등은 그대로.
 */
function rag_fix_area_question(string $text, string $categoryKey): string
{
    $dims = match ($categoryKey) {
        'grating', 'culvert' => '폭(mm)과 설치 길이(m)',
        'pe_pipe'            => ai_install_runs_enabled() ? '관경(mm)과 설치 길이(m)' : '관경(mm)과 총 길이(m)',
        'curb'               => '설치 길이(m)',   // 경계석만 상담(블록 없이) — 길이로 까는 자재(2026-11-26)
        default              => '',
    };
    if ($dims === '' || !preg_match('/면적/u', $text)) { return $text; }
    $out = [];
    foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [$text] as $sen) {
        if (preg_match('/알려|말씀|확인/u', (string) $sen)) {
            $sen = (string) preg_replace('/(?:필요한\s*)?면적\s*\(?\s*㎡\s*\)?\s*(?:(?:이나|또는|과|와|및|,)\s*수량\s*(?:\(\s*개\s*\))?)?\s*(?:을|를|이나|과|와)?/u', $dims . '를', (string) $sen, 1);
        }
        $out[] = $sen;
    }
    return implode(' ', $out);
}

/** 답이 고객에게 정보를 묻는 글인지 (순수 함수) — '?' 또는 '알려 주세요·알려주세요·말씀해 주세요' */
function rag_is_question_reply(string $text): bool
{
    return preg_match('/\?|？|알려\s*주세요|말씀해\s*주세요|알려\s*주시면/u', $text) === 1;
}

/** 검색어가 경계석(연석)인지 — 포장 블록 말 없이 (순수 함수, 2026-11-26) */
function rag_is_curb_query(string $q): bool
{
    return preg_match('/경계석|경계블[록럭]|연석/u', $q) === 1
        && preg_match('/보도블[록럭]|인터로킹|포장블[록럭]|점토블[록럭]|투수블[록럭]|잔디블[록럭]|인조화강블|판석/u', $q) !== 1;
}

/** 고객이 경계석만 상담하는지(포장 블록 말 없이) (순수 함수, 2026-11-26) — 경계석에 면적을 묻는 문장 바로잡기용 */
function rag_is_curb_only(array $messages): bool
{
    $t = implode(' ', array_map(static fn($m) => ($m['role'] ?? '') === 'user' ? (string) ($m['content'] ?? '') : '', $messages));
    return preg_match('/경계석|경계블[록럭]|연석/u', $t) === 1 && preg_match('/보도블[록럭]|인터로킹|포장블[록럭]|점토블[록럭]|투수블[록럭]|잔디블[록럭]|인조화강블|판석|면적|㎡|평/u', $t) !== 1;
}

/**
 * 답이 [L번호] 표시 없이 법령 근거를 쓴 경우 그 근거 id (순수 함수, 2026-11-12 — 운영 상담 #235 '80mm 이상'·#237 '보행안전법 … 1.5m').
 * 이번 질문에 넣은 근거($legalDocs, 고객 말과 태그가 맞은 것)만 본다: 법령 이름이 답에 있거나, 답의 수치(mm·m·%·t 등)가 그 근거 원문에 있으면 인용한 것으로 본다.
 * @return list<int>
 */
function rag_legal_implicit_ids(string $text, array $legalDocs): array
{
    $norm = static fn(string $x): string => (string) preg_replace('/[\s·ㆍ・「」『』\'"]/u', '', $x);
    $c = $norm($text);
    preg_match_all('/\d+(?:\.\d+)?\s*(?:mm|cm|m|%|t|톤|대|세대|도)(?![a-z])/u', $text, $mm);
    $figs = array_values(array_unique(array_map(static fn($f) => str_replace(' ', '', (string) $f), $mm[0])));
    $byName = $byFig = [];
    foreach ($legalDocs as $d) {
        $name = trim((string) preg_replace('/\s*\(.*$/u', '', (string) ($d['source_name'] ?? '')));
        $first = (string) (preg_split('/\s+/u', $name)[0] ?? '');
        $nameHit = ($name !== '' && str_contains($c, $norm($name)))
            || (mb_strlen($norm($first)) >= 3 && !in_array($first, ['도로의', '도로와'], true) && str_contains($c, $norm($first)));
        $content = $norm((string) ($d['content'] ?? ''));
        $figHit = (bool) array_filter($figs, static fn($f) => $f !== '' && str_contains($content, $f));
        if ($figHit) { $byFig[] = (int) $d['id']; }
        if ($nameHit) { $byName[] = (int) $d['id']; }
    }
    // 답의 수치가 원문에 있는 근거가 있으면 그것만(같은 법령의 다른 조항까지 붙지 않게), 없으면 이름이 나온 근거
    return array_values(array_unique($byFig ?: $byName));
}

/**
 * 가격 문의(0원) 표에서 금액 비교 문장 빼기 (순수 함수, 2026-11-12 — 상용콘크리트 전환 직후 전 상품 가격 0원).
 * '가장 저렴·경제적·싼', '더 저렴한', '경제적인 선택' 문장만 뺀다(제품 설명·수량 문장은 그대로). 문장이 모두 빠지는 줄은 그 줄을 남기지 않는다.
 */
function rag_strip_price_claims(string $text): string
{
    $re = '/가장\s*(저렴|경제적|싸|싼)|더\s*(저렴|싸|싼)|경제적인\s*(선택|제품)|비용(을|이)?\s*(절감|줄이|아끼)/u';
    $out = [];
    foreach (explode("\n", $text) as $line) {
        if (!preg_match($re, $line)) { $out[] = $line; continue; }
        $parts = preg_split('/(?<=[.!?])\s+/u', $line) ?: [$line];
        $kept = array_values(array_filter($parts, static fn($p) => !preg_match($re, (string) $p)));
        if ($kept) { $out[] = rtrim(implode(' ', $kept)); }
    }
    return trim((string) preg_replace('/\n{3,}/u', "\n\n", implode("\n", $out)));
}

/** 근거 없는 효과·성능 주장 (자료에 없는 말 — 사용자 요청 11-27) */
const RAG_CLAIM_RE = '/신뢰성이\s*(?:높|좋|뛰어|우수)|신뢰할\s*수\s*있|내구성이\s*(?:높|좋|뛰어|우수|강)|내구성(?:이|도)?\s*뛰어|튼튼(?:합니다|하여|해서|한\s*제품|하고)|오래\s*(?:사용|쓰실|쓸)\s*수|균열을?\s*(?:방지|막)|품질이\s*(?:우수|뛰어|좋)|안심하고/u';
/** 하중·차량 통행 적합 주장 — 상품 자료(load_check)로 확인되지 않았을 때만 뺀다. 두께·규격 숫자(80T 등 사내 기준)를 말하는 문장은 그대로 */
const RAG_LOAD_CLAIM_RE = '/견딜\s*수|견딥니다|견디는|하중에\s*(?:강|적합)|차량(?:이|의)?\s*(?:진입|통행|지나가는|다니는)?[^.!?\n]{0,20}(?:적합|문제\s*없)|(?:차도|도로|차량용)에?\s*(?:적합|알맞)/u';

/**
 * 성능 주장 → 같은 뜻의 근거 문장 모양(마스터님 12-17 '근거 문장 대조'). 이번 턴 material_info 의 제조사 원문(by_product)에
 * 같은 뜻의 문장이 있고 답 문장이 그 제품을 가리킬 때만 성능 문장을 남긴다. 여기 없는 주장(신뢰성·신뢰할 수 있·안심하고 등)은 근거가 있어도 항상 뺀다.
 * 하중·차량 통행(RAG_LOAD_CLAIM_RE)은 이 표를 쓰지 않고 기존 load_check 규칙 그대로. 토목몰이 쓴 category_desc 는 근거로 보지 않는다.
 */
const RAG_CLAIM_EVIDENCE = [
    // [답 문장의 주장 모양, 근거 원문에 있어야 할 모양]
    ['/내구성이\s*(?:높|좋|뛰어|우수|강)|내구성(?:이|도)?\s*뛰어|오래\s*(?:사용|쓰실|쓸)\s*수/u', '/내구(?:성|력)?[^.!?\n]{0,12}(?:높|좋|뛰어|우수|강)|수명[^.!?\n]{0,8}(?:길|깁)|오래\s*(?:사용|쓸)/u'],
    ['/튼튼(?:합니다|하여|해서|한\s*제품|하고)/u', '/튼튼|견고/u'],
    ['/균열을?\s*(?:방지|막)/u', '/균열[^.!?\n]{0,15}(?:방지|막|억제|줄|적)/u'],
    ['/품질이\s*(?:우수|뛰어|좋)/u', '/품질[^.!?\n]{0,10}(?:우수|뛰어|좋|높)/u'],
];

/**
 * 성능 주장 문장에 이번 턴 제조사 원문 근거가 있는지 (순수 함수). $evidence = material_info by_product 목록([product, statements]).
 * 근거 제품이 하나뿐이면 그 제품, 여럿이면 답 문장에 제품 이름이 있어야 함(다른 제품 문장을 옮겨 말하지 않게). 모든 주장이 근거와 맞아야 true.
 */
function rag_claim_supported(string $sen, array $evidence): bool
{
    if (!$evidence) { return false; }
    $need = [];
    $rest = $sen;
    foreach (RAG_CLAIM_EVIDENCE as [$claim, $proof]) {
        if (preg_match($claim, $sen) === 1) { $need[] = $proof; $rest = (string) preg_replace($claim, '', $rest); }
    }
    if (!$need || preg_match(RAG_CLAIM_RE, $rest) === 1) { return false; }   // 표에 없는 주장(신뢰성·안심하고 등)이 남으면 뺌
    $flat = static fn(string $x): string => (string) preg_replace('/\s+/u', '', $x);
    $senFlat = $flat($sen);
    $prods = array_values(array_filter($evidence, static fn($e) => is_array($e) && !empty($e['statements'])));
    foreach ($prods as $e) {
        $name = trim((string) ($e['product'] ?? ''));
        if (count($prods) > 1 && ($name === '' || !str_contains($senFlat, $flat($name)))) { continue; }
        $text = implode(' ', array_map('strval', (array) $e['statements']));
        if (!array_filter($need, static fn($re) => preg_match($re, $text) !== 1)) { return true; }
    }
    return false;
}

/** 경계석 답에 붙는 포장 블록 두께 기준 문장(권장 기준 충족·80T·두께 기준) — rag_strip_unsupported_claims(curb) */
const RAG_CURB_THICK_CLAIM_RE = '/권장\s*기준|\d+\s*T\s*(?:이상|기준)|두께[^.!?\n]{0,30}(?:기준|충족)/u';

/**
 * 근거 없는 효과·성능 문장 빼기 (순수 함수, 사용자 요청 2026-11-27 — 운영 시험 '하중을 견딜 수 있는 제품들입니다'·'신뢰성이 높습니다').
 * 'KS … 대상 종류이므로 신뢰성이 높습니다'처럼 앞부분이 사실이면 '…종류입니다'로 앞만 남긴다. $loadVerified = 이번 표에 하중이 상품 자료로 확인된 제품이 있음.
 * $evidence = 이번 턴 material_info 제조사 원문(by_product) — 성능 문장은 같은 뜻의 원문이 있을 때만 남김(12-17, rag_claim_supported). 비면 기존처럼 모두 뺌.
 */
function rag_strip_unsupported_claims(string $text, bool $loadVerified, bool $curb = false, array $evidence = []): string
{
    // 경계석만 이야기하는 상담: 포장 블록 두께 기준(80T·권장 기준)을 경계석에 대지 않는다 — 숫자가 있어도 뺌(운영 시험 11-27 '두께가 120mm로 … 권장 기준을 충족합니다')
    $hit = static fn(string $sen): bool => (preg_match(RAG_CLAIM_RE, $sen) === 1 && !rag_claim_supported($sen, $evidence))
        || ($curb && preg_match(RAG_CURB_THICK_CLAIM_RE, $sen) === 1)
        || (!$loadVerified && preg_match(RAG_LOAD_CLAIM_RE, $sen) === 1 && preg_match('/\d+\s*(?:T\b|mm|㎜)/u', $sen) !== 1);
    $out = [];
    foreach (explode("\n", $text) as $line) {
        $sens = preg_split('/(?<=[.!?])\s+/u', $line) ?: [$line];
        if (!array_filter($sens, static fn($x) => $hit((string) $x))) { $out[] = $line; continue; }
        $kept = [];
        foreach ($sens as $sen) {
            $sen = (string) $sen;
            if (!$hit($sen)) { $kept[] = $sen; continue; }
            // 앞부분 사실 + 'X이므로/이라서 (주장)' → 앞부분만 '…입니다.'
            if (preg_match('/^(.*?[가-힣A-Za-z0-9)])\s*(?:이므로|이라서|이어서|이기\s*때문에)\s+/u', $sen, $m) === 1 && !$hit($m[1]) && mb_strlen($m[1]) >= 8) {
                $kept[] = $m[1] . '입니다.';
            }
        }
        $line2 = rtrim(implode(' ', $kept));
        if ($line2 !== '' && !preg_match('/^\s*-\s*$/u', $line2)) { $out[] = $line2; }
    }
    return trim((string) preg_replace('/\n{3,}/u', "\n\n", implode("\n", $out)));
}

/** 답 글의 치수 말('길이 1m'·'상단 높이 300mm'·'두께 80T') — 설치·총·연장 길이는 빼고 본다. 1 = 치수 말 전체, 2 = 숫자, 3 = 단위 */
const RAG_DIM_PHRASE_RE = '/(?<![가-힣])(?:(?:상단|하단|상부|하부|윗면|밑면|바닥)\s*)?(?:폭|너비|가로|세로|길이|높이|두께|지름|직경|내경|외경|깊이|상부폭|하부폭)\s*(?:은|는|이|가|:)?\s*(?:약\s*)?(\d[\d,]*(?:\.\d+)?)\s*(mm|㎜|cm|m|미터|T)(?![A-Za-z²㎡])/u';

/** 글 속 숫자를 mm 값 목록으로 (순수 함수) — 단위 m·미터 ×1000, cm ×10, mm·T·단위 없음은 그대로(단위 없는 10 이하 숫자는 m 로도 봄 — 개거 등 m 규격) */
function rag_dim_numbers_mm(string $text): array
{
    $out = [];
    preg_match_all('/(\d[\d,]*(?:\.\d+)?)\s*(mm|㎜|cm|m(?![a-z㎡²])|미터|T)?/u', $text, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        $n = (float) str_replace(',', '', $x[1]);
        $u = $x[2] ?? '';
        $v = match ($u) { 'm', '미터' => $n * 1000, 'cm' => $n * 10, default => $n };
        $out[(string) round($v, 1)] = true;
        if ($u === '' && $n > 0 && $n <= 10) { $out[(string) round($n * 1000, 1)] = true; }
    }
    return $out;
}

/**
 * 표에 없는 치수 빼기 (순수 함수, 사용자 요청 2026-11-27 — 운영 상담 #380 경계석 120×120×120 에 '길이 1m'를 덧붙임).
 * 답 글 줄마다 이름이 나온 표 제품(가장 긴 이름)의 규격·치수·수량 근거 숫자, 고객이 말한 숫자에 없는 치수 말('길이 1m')을 뺀다(이름 없는 줄은 그대로).
 * 'A, 길이 1m, B' → 'A, B', 다른 치수와 이어지지 않으면 그 문장을 뺀다(줄 앞 '- 제품명:'은 남김). 이번 표가 없으면 그대로.
 * 설치 길이('설치 길이 15m'·'총 길이')는 보지 않는다.
 */
function rag_strip_unlisted_dims(string $text, array $cards, array $messages): string
{
    if (!$cards) { return $text; }
    $norm = static fn(string $s): string => (string) preg_replace('/\s+/u', '', $s);
    $byName = [];
    foreach ($cards as $c) {
        $name = $norm((string) ($c['name'] ?? ''));
        if ($name === '') { continue; }
        $src = implode(' ', array_map(static fn($v) => is_array($v) ? implode(' ', array_map('strval', $v)) : (string) $v,
            array_intersect_key($c, array_flip(['name', 'spec', 'spec_label', 'size', 'qty_basis', 'run_basis', 'guide', 'category_name']))));
        $byName[$name] = ($byName[$name] ?? []) + rag_dim_numbers_mm($src);
    }
    if (!$byName) { return $text; }
    $said = rag_dim_numbers_mm(implode(' ', array_map(static fn($m) => ($m['role'] ?? '') === 'user' ? (string) ($m['content'] ?? '') : '', $messages)));
    $out = [];
    foreach (explode("\n", $text) as $line) {
        $flat = $norm($line);
        $best = '';
        foreach (array_keys($byName) as $nm) {
            if (str_contains($flat, (string) $nm) && mb_strlen((string) $nm) > mb_strlen($best)) { $best = (string) $nm; }
        }
        if ($best === '') { $out[] = $line; continue; }   // 표 제품 이름이 없는 줄(앞 대화 제품·일반 안내)은 건드리지 않음
        $ok = $byName[$best] + $said;
        $bad = [];
        if (preg_match_all(RAG_DIM_PHRASE_RE, $line, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $x) {
                $pre = substr($line, max(0, $x[0][1] - 12), min(12, $x[0][1]));
                if (preg_match('/(설치|총|연장|시공|구간)\s*$/u', $pre)) { continue; }
                $n = (float) str_replace(',', '', $x[1][0]);
                $v = match ($x[2][0]) { 'm', '미터' => $n * 1000, 'cm' => $n * 10, default => $n };
                if (!isset($ok[(string) round($v, 1)])) { $bad[] = $x[0][0]; }
            }
        }
        foreach (array_unique($bad) as $ph) {
            $q = preg_quote($ph, '/');
            $new = preg_replace('/' . $q . '\s*,\s*/u', '', $line, 1, $cnt);
            if (!$cnt) { $new = preg_replace('/\s*,\s*' . $q . '/u', '', $line, 1, $cnt); }
            if (!$cnt) {   // 다른 치수와 이어지지 않음 → 그 문장을 뺀다(줄 앞 '- 제품명:' 은 남김)
                $sens = preg_split('/(?<=[.!?])\s+/u', $line) ?: [$line];
                $keep = [];
                foreach ($sens as $sen) {
                    if (!str_contains((string) $sen, $ph)) { $keep[] = $sen; continue; }
                    if (preg_match('/^(\s*-\s*[^:：]{1,40}[:：])/u', (string) $sen, $pm) === 1 && !$keep) { $keep[] = $pm[1]; }
                }
                $new = rtrim(implode(' ', $keep));
            }
            $line = (string) $new;
        }
        if ($bad && preg_match('/^\s*-?\s*$/u', $line)) { continue; }
        $out[] = $line;
    }
    return implode("\n", $out);
}

/**
 * 여러 줄 설치의 줄별 수량 기준 한 줄 (순수 함수, 사용자 요청 2026-11-27 — '10m 4본 + 15m 6본' 을 답에 꼭).
 * 이번 표 제품의 qty_basis(줄마다 올림 계산, 서버 값 그대로)를 제품 1개 길이별로 묶어 '수량 기준(줄별)' 한 문단으로. 답에 이미 줄별 수량이 있으면 그대로.
 * 지금은 rag_process 가 부르지 않음(12-01 — 두 상담 모두 수량 안내 레이어로). 되돌릴 때 다시 부른다.
 */
function rag_runs_basis_line(string $text, array $cards, ?array $runs): string
{
    if (!$runs || count((array) ($runs['runs'] ?? [])) < 2) { return $text; }
    $groups = [];
    foreach ($cards as $c) {
        $b = (string) ($c['qty_basis'] ?? '');
        if ($b === '' || !str_contains($b, '+') && !str_contains($b, '×') || str_contains($b, '㎡')) { continue; }
        $b = trim((string) preg_replace('/\(줄 끝은 잘라 쓰고[^)]*\)/u', '', $b));
        $b = (string) preg_replace('/^[^:]+:\s*/u', '', $b);   // 앞의 줄 구성('10m·15m:')은 머리에 한 번만
        $groups[$b][] = (string) ($c['name'] ?? '');
        if (count($groups) >= 3) { break; }
    }
    if (!$groups) { return $text; }
    // 답에 줄별 수량이 이미 있으면(예: '10m 4본', '한 줄 10m ÷') 넣지 않는다
    foreach (array_keys($groups) as $b) {
        if (preg_match('/^(\d+(?:\.\d+)?m\s+\d+\S+)/u', $b, $m) === 1 && str_contains($text, $m[1])) { return $text; }
        if (str_contains($text, $b)) { return $text; }
    }
    $head = install_runs_label($runs, array_sum($runs['runs']));
    $line = count($groups) === 1
        ? "수량 기준(줄별 {$head}): " . array_key_first($groups) . ' — 줄마다 끝을 잘라 쓰는 기준입니다.'
        : "수량 기준(줄별 {$head}, 제품 1개 길이에 따라 다름): " . implode(' / ', array_map(static fn($b, $ns) => implode('·', array_slice(array_unique($ns), 0, 2)) . ' ' . $b, array_keys($groups), $groups)) . '.';
    // 첫 제품 줄('- ') 앞 문단으로, 제품 줄이 없으면 첫 문단 뒤에
    $lines = explode("\n", $text);
    foreach ($lines as $i => $l) {
        if (preg_match('/^\s*-\s/u', $l) === 1) {
            array_splice($lines, $i, 0, [$line, '']);
            return implode("\n", $lines);
        }
    }
    $parts = preg_split('/\n\n/u', $text, 2) ?: [$text];
    return $parts[0] . "\n\n" . $line . (isset($parts[1]) ? "\n\n" . $parts[1] : '');
}

/** 답이 검색 없이 '등록되지 않음·취급하지 않음'을 단정하는지 (순수 함수, 2026-11-27 운영 시험 — 도구 없이 '그레이팅 수로용은 등록되지 않은 상태') */
function rag_is_unregistered_claim(string $text): bool
{
    return preg_match('/등록(?:되어\s*있지|되지|된\s*(?:제품|상품)이)\s*(?:않|없)|(?:제품|상품)[은는이]?\s*아직\s*없|확인되는\s*(?:\x27[^\x27]*\x27\s*)?(?:제품|상품)이\s*없|취급하지\s*않|판매하지\s*않|찾을\s*수\s*없|없는\s*제품/u', $text) === 1;
}

/**
 * 경계석 상담: 설치 장소(차량이 닿는 곳인지)를 아직 모르면 검색 전에 장소부터 묻는 고정 질문 (사용자 요청 2026-11-27 — 두 상담).
 * 경계석만 말하고 설치하려는 말(길이·필요·추천·설치·견적)이 있을 때만. 장소·차량을 이미 말했거나 다른 자재를 함께 말했으면 null.
 */
function rag_curb_place_question(array $messages, bool $vehicleKnown): ?string
{
    if (!rag_is_curb_only($messages)) { return null; }
    $t = quick_fq_user_text($messages);
    if ($vehicleKnown || quick_fq_has_place($t)) { return null; }
    if (preg_match('/그레이팅|수로관|흄관|배수관|맨홀|집수정|이중벽관|다중벽관|유공관/u', $t) === 1) { return null; }
    if (quick_fq_length($t) === null && preg_match('/필요|추천|설치|깔|시공|견적|사려|구매|찾/u', $t) !== 1) { return null; }
    return quick_first_question('curb', $messages, false);
}

function rag_product_family(string $query): string
{
    $q = str_replace(' ', '', $query);
    foreach (['그레이팅' => '그레이팅', '트렌치' => '그레이팅', '덮개' => '그레이팅', '뚜껑' => '그레이팅', '수로관' => '수로관', '플륨관' => '수로관',
              '맨홀' => '맨홀', '집수정' => '맨홀', '경계석' => '경계석', '블록' => '블록', '블럭' => '블록', '흄관' => '관', '배수관' => '관', '이중벽관' => '관', '다중벽관' => '관'] as $k => $f) {
        if (str_contains($q, $k)) { return $f; }
    }
    return '';
}

/**
 * GPT 검색 입력을 고객이 분명히 말한 조건으로 바로잡기 (순수 함수, 2026-11-11) — [입력, 바꾼 내용 목록].
 *  ① 칸을 잘못 넣은 값: 고객이 제품 길이로 말한 값을 설치 길이(length_m)로(또는 반대로) 넘기면 옮기고, 폭·제품 길이로 말한 숫자를 spec_mm 으로 넘기면 그 칸으로.
 *  ② 마지막 고객 말의 조건: GPT 가 빠뜨렸거나 다르게 넘겼으면 고객 값으로('폭은 400으로 바꾸고' → 400).
 *  ③ 앞선 말의 조건: GPT 가 빠뜨렸을 때만, 같은 품목 검색일 때만 채운다('길이는 그대로' — 바꾸지 않은 조건 유지).
 *  ④ '상관없어'로 지운 조건은 뺀다. 고객이 말하지 않은 조건은 만들지 않는다.
 */
function rag_apply_explicit(array $input, array $explicit, bool $sameFamily): array
{
    $c = $explicit['cond'] ?? [];
    $fills = [];
    $mm = static fn($v): ?float => ai_parse_mm($v);
    $gil = (float) ($input['length_m'] ?? 0);
    $gpl = $mm($input['product_length_mm'] ?? null);
    if (isset($c['product_length_mm']) && $gil > 0 && abs($gil * 1000 - $c['product_length_mm']) < 0.5 && !(isset($c['length_m']) && abs($c['length_m'] - $gil) < 0.001)) {
        unset($input['length_m']);
        $fills[] = "length_m {$gil}m → 제품 길이(고객: 제품 1개 길이 " . spec_axis_num($c['product_length_mm']) . 'mm)';
        if ($gpl === null) { $input['product_length_mm'] = $c['product_length_mm']; }
    }
    if (isset($c['length_m']) && $gpl !== null && abs($gpl - $c['length_m'] * 1000) < 0.5 && !(isset($c['product_length_mm']) && abs($c['product_length_mm'] - $gpl) < 0.5)) {
        unset($input['product_length_mm']);
        $fills[] = 'product_length_mm ' . spec_axis_num($gpl) . "mm → 설치 길이(고객: 설치 총 길이 {$c['length_m']}m)";
        if ((float) ($input['length_m'] ?? 0) <= 0) { $input['length_m'] = $c['length_m']; }
    }
    $gs = (float) ($input['spec_mm'] ?? 0);
    if ($gs > 0 && empty($input['spec_strict'])) {
        $asWidth = array_filter($explicit['widths'] ?? [], static fn($w) => abs($w - $gs) < 0.5);
        if ($asWidth || (isset($c['product_length_mm']) && abs($c['product_length_mm'] - $gs) < 0.5)) {
            unset($input['spec_mm']);
            $fills[] = "spec_mm {$gs} → " . ($asWidth ? '폭' : '제품 길이') . '(고객이 그 치수로 말함)';
            if (!$asWidth && $mm($input['product_length_mm'] ?? null) === null) { $input['product_length_mm'] = $c['product_length_mm']; }
            if ($asWidth && $mm($input['width_mm'] ?? null) === null) { $input['width_mm'] = $c['width_mm'] ?? $gs; }
        }
    }
    foreach (['width_mm' => '폭', 'product_length_mm' => '제품 길이', 'length_m' => '설치 길이'] as $k => $label) {
        if (!empty($explicit['released'][$k]) && isset($input[$k])) {
            unset($input[$k]);
            $fills[] = "{$label} 조건 뺌(고객: 상관없음)";
            continue;
        }
        if (!isset($c[$k])) { continue; }
        $inLast = in_array($k, $explicit['last'] ?? [], true);
        $cur = $k === 'length_m' ? ((float) ($input[$k] ?? 0) ?: null) : $mm($input[$k] ?? null);
        $unit = $k === 'length_m' ? 'm' : 'mm';
        if ($cur === null && ($inLast || $sameFamily)) {
            $input[$k] = $c[$k];
            $fills[] = "{$label} " . spec_axis_num($c[$k]) . "{$unit} " . ($inLast ? '반영(고객 말)' : '유지(앞서 고객이 말한 조건)');
        } elseif ($cur !== null && $inLast && abs($cur - $c[$k]) > ($k === 'length_m' ? 0.001 : 0.5)) {
            $fills[] = "{$label} " . spec_axis_num($cur) . "{$unit} → " . spec_axis_num($c[$k]) . "{$unit}(고객이 마지막에 말한 값)";
            $input[$k] = $c[$k];
        }
    }
    return [$input, $fills];
}

/**
 * 고객이 말한 여러 줄 설치로 도구 입력 바로잡기 (순수 함수, 2026-11-26 B안) — [입력, 바꾼 내용 목록].
 *  '10m씩 2줄'인데 GPT 가 length_m 10(한 줄)이나 20(합계)만 넘기면 runs_m [10,10]·length_m 20 으로.
 *  '총 30m 3줄'(줄마다 길이 모름)이면 length_m 30·run_count 3 — 줄마다 나눠 짐작하지 않는다.
 *  이번 말에서 줄을 말했으면 GPT 값과 관계없이 고객 말대로, 앞선 말이면 GPT 가 같은 길이(합계·한 줄 길이)를 넘겼을 때만(다른 자재의 다른 길이는 건드리지 않음).
 *  같은 품목이 아니고 GPT 가 길이를 넘기지 않았으면 채우지 않는다(맨홀처럼 길이로 세지 않는 자재). $cart = update_cart(수량 맞춤) 입력.
 * @param null|array{runs: list<float>, total: float, count: int, split_known: bool, text: string, last?: bool} $runs
 */
function rag_apply_runs(array $input, ?array $runs, bool $sameFamily, bool $cart = false): array
{
    if ($runs === null) { return [$input, []]; }
    $fixLen = [];
    // GPT 가 줄 길이·합계를 제품 1개 길이로 넘김('10m씩 2줄' → product_length_mm 10000): 제품 길이 조건이 아니라 설치 길이(운영 시험 11-27 — 그 길이 제품이 없다며 '등록 안 됨')
    $gpl = ai_parse_mm($input['product_length_mm'] ?? null);
    if (!$cart && $gpl !== null && (abs($gpl - $runs['total'] * 1000) < 0.5 || array_filter($runs['runs'], static fn($r) => abs($gpl - $r * 1000) < 0.5))) {
        unset($input['product_length_mm']);
        $fixLen[] = 'product_length_mm ' . spec_axis_num($gpl) . 'mm → 설치 길이';
        if ((float) ($input['length_m'] ?? 0) <= 0) { $input['length_m'] = $gpl / 1000; }
    }
    $gil = (float) ($input['length_m'] ?? 0);
    $same = $gil > 0 && (abs($gil - $runs['total']) < 0.001 || array_filter($runs['runs'], static fn($r) => abs($r - $gil) < 0.001));
    $last = !empty($runs['last']);
    if (!($same || ($last && ($gil > 0 || $sameFamily || $cart)) || ($gil <= 0 && $sameFamily && !$cart))) { return [$input, $fixLen]; }
    if ($cart && $gil <= 0 && (float) ($input['area_m2'] ?? 0) > 0) { return [$input, []]; }   // 면적으로 맞추는 요청
    $before = $gil > 0 ? spec_axis_num($gil) . 'm' : '없음';
    $input['length_m'] = $runs['total'];
    if ($runs['split_known']) {
        $input['runs_m'] = $runs['runs'];
        unset($input['run_count']);
    } else {
        $input['run_count'] = $runs['count'];
        unset($input['runs_m']);
    }
    $got = $runs['split_known'] ? implode('·', array_map(static fn($v) => spec_axis_num($v) . 'm', $runs['runs'])) : "총 {$runs['total']}m {$runs['count']}줄(줄마다 길이 모름)";
    return [$input, array_merge($fixLen, ["설치 길이 {$before} → {$got}(고객: '{$runs['text']}')"])];
}

/** 수량을 묻는 말인지 (순수 함수) — '몇 개 필요해?'·'수량'·'얼마나 사야' */
function rag_wants_quantity(string $msg): bool
{
    return preg_match('/몇\s*(개|장|본|조|m|미터|ea)|수량|얼마나\s*(필요|들|사야)|몇\s*개나/iu', $msg) === 1;
}

/** 앞서 추천·표시한 제품을 가리키는 말인지 (순수 함수) — '앞에 추천했던 제품들'·'아까 보여준 거'·'처음 추천한 제품' */
function rag_wants_previous(string $msg): bool
{
    return preg_match('/(앞에서?|앞서|아까|이전에?|전에|처음에?)\s*(추천|보여|봤|본|나온|나왔|말한|알려)/u', $msg) === 1;
}

/** '아까 그거 다시 보여줘'·'제외했던 거 다시 보여줘' — 앞서 뺀(제외한) 제품을 다시 보길 원하는 말인지 (순수 함수). '다시 추천'(다른 제품)은 아님 */
function rag_wants_reshow(string $msg): bool
{
    return preg_match('/다시\s*(보여|볼\s*수|보고\s*싶|띄워)|(제외|뺐|뺀|빼)(했던|던|한|었던)?\s*(거|것|제품|걸).{0,8}(다시|보여|포함)/u', $msg) === 1;
}

/** '더 튼튼한 거'·'더 강한 제품'·'하중이 더 큰' — 앞 제품보다 하중 등급이 높은 제품을 원하는 말인지 (순수 함수) */
function rag_wants_stronger(string $msg): bool
{
    return preg_match('/(더|좀\s*더|훨씬|조금\s*더)\s*(튼튼|강한|강하|단단|견고|하중이?\s*(큰|높은|센|강한))|하중\s*(등급)?\s*(이|가)?\s*더\s*(높은|큰|센|강한)|하중\s*등급이?\s*(높은|큰)/u', $msg) === 1;
}

/** '비슷한 규격의 다른 제품'·'같은 크기로' — 앞 표 제품과 같은 치수를 원하는 말인지 (순수 함수) */
function rag_wants_similar(string $msg): bool
{
    return preg_match('/(비슷한|같은|동일한)\s*(규격|크기|사이즈|치수)/u', $msg) === 1;
}

/** '이 제품 써도 돼?'·'이거 차량 다니는데 괜찮아?' — 지금 표의 제품이 조건에 맞는지 묻는 말인지 (순수 함수) */
function rag_wants_suitability(string $msg): bool
{
    return preg_match('/(이|그|저)\s*(제품|거|것|걸|자재)|이걸|이거|그거/u', $msg) === 1
        && preg_match('/(써도|사용해도|설치해도|깔아도|놓아도)\s*(돼|되|될|괜찮)|(괜찮|적합|맞)(아|나|을까|한가|해|은가|는지|나요|습니까)/u', $msg) === 1
        && !rag_wants_previous($msg);
}

/**
 * 앞 표 제품들의 공통 확인 치수 (순수 함수) — '비슷한 규격' 기준. 구조화 치수 칸(채운 기준 원문 = 지금 규격)만 쓴다(숫자 자리로 추측하지 않음).
 * 모두 같은 폭·길이면 ['w' => …, 'l' => …](있는 것만), 제품마다 다르면 ['ambiguous' => true], 확인된 치수가 없으면 [].
 */
function rag_common_dims(array $rows): array
{
    $vals = ['w' => [], 'l' => []];
    foreach ($rows as $r) {
        if (!spec_axes_row_fresh($r)) { continue; }
        foreach (['w' => 'dim_w', 'l' => 'dim_l'] as $a => $col) {
            if (($r[$col] ?? null) !== null && $r[$col] !== '') { $vals[$a][] = (float) $r[$col]; }
        }
    }
    $out = [];
    foreach ($vals as $a => $vs) {
        $u = array_values(array_unique($vs));
        if (count($u) > 1) { return ['ambiguous' => true]; }
        if ($u) { $out[$a] = $u[0]; }
    }
    return $out;
}

/** 표의 제품끼리 비교를 원하는 말인지 (순수 함수) — '비교해줘'·'뭐가 나아?'·'어느 게 좋아?' */
function rag_wants_compare(string $msg): bool
{
    return preg_match('/비교|뭐가\s*(더\s*)?(나아|좋아|낫)|어느\s*(게|것|쪽|제품)/u', $msg) === 1;
}

/**
 * '더 저렴한 제품'의 금액 기준 (순수 함수, 2026-11-11) — 직전 표와 비교할 수 있을 때만 기준을 준다(조건이 바뀐 뒤 옛 금액을 다시 쓰지 않게).
 *  같은 설치 길이·면적·폭·제품 길이·통행 조건이고 직전 표에 예상 자재비가 있으면 ['max_est_cost' => 최저 예상 자재비]
 *  설치 길이·면적이 없고 폭·제품 길이가 같으면(같은 규격) 같은 판매 단위의 최저 단가 ['max_unit_price', 'price_unit']
 *  그 밖에는 ['cheaper_incomparable' => 이유] — 금액 기준 없이 이번 조건에서 낮은 금액 순. 이유: no_table(직전 표·조건 기록 없음) ·
 *  condition(폭·제품 길이·설치 길이·면적·통행이 바뀜) · unit(설치 길이 없이 판매 단위가 섞임 — 개·M) · no_basis(같은 조건이지만 비교할 금액·규격 기준 없음)
 */
function rag_cheaper_bound(array $recentCards, array $recentCond, array $input): array
{
    $same = static function (string $k) use ($recentCond, $input): bool {
        $a = $recentCond[$k] ?? null;
        $b = $input[$k] ?? null;
        if ($a === null || $a === '' || (is_numeric($a) && (float) $a == 0.0)) { $a = null; }
        if ($b === null || $b === '' || (is_numeric($b) && (float) $b == 0.0)) { $b = null; }
        return ($a === null && $b === null) || ($a !== null && $b !== null && (is_numeric($a) ? abs((float) $a - (float) $b) < 0.5 : (string) $a === (string) $b));
    };
    if (!$recentCards || !$recentCond) {
        return ['cheaper_incomparable' => 'no_table'];
    }
    $sameSize = $same('width_mm') && $same('product_length_mm') && $same('spec_mm') && $same('traffic');
    if (!$sameSize || !$same('length_m') || !$same('area_m2')) {
        return ['cheaper_incomparable' => 'condition'];
    }
    if (isset($recentCond['length_m']) || isset($recentCond['area_m2'])) {
        $est = rag_recent_min_est($recentCards);
        return $est > 0 ? ['max_est_cost' => $est] : ['cheaper_incomparable' => 'no_basis'];
    }
    if (!isset($recentCond['width_mm'], $recentCond['product_length_mm'])) {
        return ['cheaper_incomparable' => 'no_basis'];
    }
    $byUnit = [];
    foreach ($recentCards as $rc) {
        if (($rc['price'] ?? null) !== null && (string) ($rc['unit'] ?? '') !== '') { $byUnit[(string) $rc['unit']][] = (int) $rc['price']; }
    }
    if (count($byUnit) !== 1) {
        return ['cheaper_incomparable' => $byUnit ? 'unit' : 'no_basis'];
    }
    $u = (string) array_key_first($byUnit);
    return ['max_unit_price' => min($byUnit[$u]), 'price_unit' => $u];
}

/**
 * 고객이 직전 추천표와 '다른 제품'을 원하는지 (순수 함수) — 'A 말고', '다른 자재 추천', '다시 추천', '딴 거', '앞에 추천한 제품은 제외해줘',
 * '좀 더 저렴한 제품'(rag_wants_cheaper). '다른 규격·다른 수량'처럼 같은 제품의 조건만 바꾸는 말, '저렴한 제품부터'(순서)는 해당하지 않는다.
 */
function rag_wants_alternative(string $msg): bool
{
    return preg_match('/(?<!하지|담지|넣지|사지|하지 |담지 |넣지 |사지 )말고|다른\s*(제품|자재|상품|거|것|걸|종류|모델|브랜드|추천|대안|그레이팅)|딴\s*(거|것|걸|제품)|다시\s*추천|재\s*추천|바꿔\s*(서\s*)?추천|대안|대체\s*(품|제품|자재)|(제품|자재|상품|거|것|건|걸|표)[은는을를]?\s*(빼고|빼\s*줘|빼\s*주세요|제외)/u', $msg) === 1
        || rag_wants_cheaper($msg);
}

/** 고객이 직전 추천표보다 '더 저렴한 제품'을 원하는지 (순수 함수) — '좀 더 저렴한 제품', '더 싼 거 없어?', '저렴한 거 있어?'. '저렴한 제품부터'(정렬)는 아님 */
function rag_wants_cheaper(string $msg): bool
{
    return preg_match('/(더|좀\s*더|훨씬|조금\s*더)\s*(저렴|싼|싸|값싼)|(저렴|(?<!비)싼|값싼)\s*(한\s*)?(거|것|걸|제품|자재)?\s*(는\s*)?(없|있)|가격(이|을)?\s*(더\s*)?(낮은|낮춘)/u', $msg) === 1;
}

/** 직전 추천표의 가장 낮은 예상 자재비(현재 단가 × 권장 수량, 비교 가능한 것만) — '더 저렴한 제품' 기준. 없으면 0 (순수 함수) */
function rag_recent_min_est(array $recentCards): int
{
    $est = array_filter(array_map(static fn($c) => ($c['price'] ?? null) !== null && ($c['qty'] ?? null) !== null ? (int) $c['price'] * (int) $c['qty'] : null, $recentCards), static fn($v) => $v !== null && $v > 0);
    return $est ? (int) min($est) : 0;
}

/**
 * 동률 최저가 안내 (순수 함수) — 담은 상품이 예상 자재비 최저 동률(2개 이상) 중 하나이고 답에 '같은 금액' 언급이 없으면 다른 동률 상품 이름을 알리는 한 줄.
 * $turnCards: 이번 턴 검색 카드(cost_lowest 표시), $recent: 직전 추천표(rag_recent_cards — price·qty 로 예상 금액 계산). 해당 없으면 ''.
 */
function rag_tie_note(string $text, array $addedIds, array $turnCards, array $recent): string
{
    if (!$addedIds || preg_match('/같은\s*(예상\s*자재비|금액|가격)|동일한\s*(금액|가격)|가격이\s*같|금액이\s*같|자재비가\s*같/u', $text)) { return ''; }
    $tied = [];
    $low = array_values(array_filter($turnCards, static fn($c) => !empty($c['cost_lowest'])));
    if (count($low) > 1) {
        foreach ($low as $c) { $tied[(int) $c['id']] = (string) $c['name']; }
    } else {
        $est = [];
        foreach ($recent as $c) { if ($c['price'] !== null && $c['qty'] !== null) { $est[(int) $c['id']] = [$c['price'] * $c['qty'], (string) $c['name']]; } }
        if ($est) {
            $min = min(array_column($est, 0));
            foreach ($est as $id => [$v, $n]) { if ($v === $min) { $tied[$id] = $n; } }
        }
    }
    if (count($tied) < 2) { return ''; }
    foreach ($addedIds as $id) {
        if (isset($tied[$id])) {
            $others = array_values(array_unique(array_diff_key($tied, [$id => true])));
            $others = array_values(array_diff($others, [$tied[$id]])) ?: $others;   // 같은 이름(색상만 다름)이면 이름 그대로
            return "\n\n참고: 예상 자재비가 동일한 " . implode(', ', $others) . '도 있습니다. 바꾸시려면 말씀해 주세요.';
        }
    }
    return '';
}

/**
 * 확인되지 않은 KS 번호·강도 수치 표시 (순수 함수) — 답에 나온 'KS F 4009'·'24MPa' 같은 번호·수치가 확인된 글($known: 프롬프트·도구 결과·고객 발화)에 없으면
 * 본문은 그대로 두고 끝에 '확인된 자료에 없는 번호' 안내 1줄을 붙인다(GPT 가 비슷한 번호를 지어내는 경우 고객이 그대로 믿지 않게).
 * @return array{text:string, unknown:list<string>}
 */
function rag_guard_unverified_ks(string $text, string $known): array
{
    $norm = static fn(string $x): string => strtoupper((string) preg_replace('/[\s\-]+/u', '', $x));
    $k = $norm($known);
    preg_match_all('/KS\s*([A-Z])\s*-?\s*(\d{4})(?:\s*-\s*(\d{1,2}))?/u', $text, $m, PREG_SET_ORDER);
    $unknown = [];
    foreach ($m as $x) {
        $ref = "KS {$x[1]} {$x[2]}" . (isset($x[3]) && $x[3] !== '' ? "-{$x[3]}" : '');
        if (!str_contains($k, $norm("KS{$x[1]}{$x[2]}"))) { $unknown[$ref] = true; }
    }
    // 강도 수치(24MPa·240kgf/㎠·N/㎟)도 같은 방식 — 제품 사양 수치를 일반 지식으로 지어내는 경우
    preg_match_all('/(\d+(?:\.\d+)?)\s*(MPa|N\/㎟|N\/mm2|N\/mm²|kgf\/㎠|kgf\/cm2)/iu', $text, $m2, PREG_SET_ORDER);
    foreach ($m2 as $x) {
        if (!preg_match('/(?<![\d.])' . preg_quote($x[1], '/') . '\s*' . preg_quote($x[2], '/') . '/iu', $known)) { $unknown[$x[1] . $x[2]] = true; }
    }
    $unknown = array_keys($unknown);
    if (!$unknown) { return ['text' => $text, 'unknown' => []]; }
    return ['text' => rtrim($text) . "\n\n※ 답변의 " . implode(', ', $unknown) . ' 은(는) 확인된 자료에 없는 번호·수치입니다. 정확한 규격·인증·강도는 제조사 자료로 확인해 주세요.', 'unknown' => $unknown];
}

/**
 * 답에 실제로 쓴 기본 정보만 고르기 (순수 함수) — 국가표준은 번호(띄어쓰기 무시)가, 등록 상품은 이름이 답에 있을 때만,
 * 공공조달 등록 현황은 답에 '조달'이 있을 때 그 자재 이름(괄호 앞)도 답에 있으면(없으면 첫 항목만).
 * @param list<array{standards:list<array>, products:list<array>, procurement?:list<array>}> $basicsList material_info·search_products 결과의 basics 들
 * @return array{standards:list<array>, products:list<array>, procurement:list<array>}
 */
function rag_basic_sources_used(string $text, array $basicsList): array
{
    $flat = strtoupper((string) preg_replace('/\s+/u', '', $text));
    $out = ['standards' => [], 'products' => [], 'procurement' => []];
    $seen = [];
    $procAll = [];
    foreach ($basicsList as $b) {
        foreach ($b['procurement'] ?? [] as $pc) {
            $procAll[(string) ($pc['name'] ?? '')] ??= $pc;
        }
        foreach ($b['standards'] ?? [] as $st) {
            $k = strtoupper((string) preg_replace('/\s+/u', '', (string) ($st['ref'] ?? '')));
            if ($k !== '' && !isset($seen[$k]) && str_contains($flat, $k)) {
                $seen[$k] = true;
                $out['standards'][] = ['ref' => (string) $st['ref'], 'name' => (string) ($st['name'] ?? ''), 'url' => (string) ($st['url'] ?? '')];
            }
        }
        foreach ($b['products'] ?? [] as $p) {
            $k = strtoupper((string) preg_replace('/\s+/u', '', (string) ($p['name'] ?? '')));
            if ($k !== '' && !isset($seen[$k]) && str_contains($flat, $k)) {
                $seen[$k] = true;
                $out['products'][] = ['name' => (string) $p['name'], 'count' => (int) ($p['count'] ?? 0)];
            }
        }
    }
    if ($procAll && str_contains($flat, '조달')) {
        $named = array_values(array_filter($procAll, static function ($pc) use ($flat) {
            $base = strtoupper((string) preg_replace('/\s+|\(.*$/u', '', (string) ($pc['name'] ?? '')));
            return $base !== '' && str_contains($flat, $base);
        }));
        foreach (array_slice($named ?: [reset($procAll)], 0, 2) as $pc) {
            $out['procurement'][] = ['name' => (string) $pc['name'], 'items' => (int) ($pc['items'] ?? 0), 'as_of' => (string) ($pc['as_of'] ?? '')];
        }
    }
    return $out;
}

/** 도구 결과 요약 (순수 함수) — 시험 결과 문서에 남겨 실제 GPT 답과 도구가 준 근거를 바로 대조하기 위함 */
function rag_tool_summary(string $name, array $d): string
{
    if ($name === 'search_products') {
        $cards = $d['products'] ?? [];
        $cs = $d['cost_summary'] ?? null;
        return '상품 ' . count($cards) . '건' . ($cards ? '(' . implode(', ', array_map(static fn($c) => trim(($c['name'] ?? '') . ' ' . (preg_match('/규격:\s*([^|]+)/u', (string) ($c['spec'] ?? ''), $mm) ? trim($mm[1]) : '')) . (isset($c['suggested_qty']) ? " ×{$c['suggested_qty']}" : '') . (isset($c['est_cost']) ? ' ≈' . number_format((int) $c['est_cost']) . '원' : ''), array_slice($cards, 0, 4))) . ')' : '')
            . (!empty($d['note']) ? ' · note: ' . mb_substr((string) $d['note'], 0, 60) : '') . (!empty($d['alternatives']) ? ' · alternatives: ' . implode(', ', (array) $d['alternatives']) : '')
            . ($cs ? ' · cost_summary 있음' : '');
    }
    if ($name === 'material_info') {
        $b = $d['basics'] ?? ['standards' => [], 'products' => []];
        return '제조사 문장 ' . count($d['facts'] ?? []) . '개' . (($d['facts'] ?? []) ? '(' . implode(', ', array_unique(array_column($d['facts'], 'maker'))) . ')' : '')
            . ' · 국가표준 ' . (implode(', ', array_column($b['standards'] ?? [], 'ref')) ?: '없음') . ' · 등록 상품 ' . count($b['products'] ?? []) . '종'
            . (!empty($b['procurement']) ? ' · 조달 현황 ' . implode(', ', array_column($b['procurement'], 'name')) : '');
    }
    if ($name === 'add_to_cart' || $name === 'update_cart') {
        $ok = !empty($d['success']) || !empty($d['ok']);
        $label = $name === 'add_to_cart' ? '담기' : (!empty($d['removed']) ? '빼기' : '수량 변경');
        return ($ok ? "{$label} 성공" : "{$label} 실패: " . mb_substr((string) ($d['error'] ?? json_encode($d, JSON_UNESCAPED_UNICODE)), 0, 60))
            . ($ok ? rag_quote_summary($d) : '');
    }
    if ($name === 'get_cart') {
        return '견적서 ' . (int) ($d['count'] ?? 0) . '개' . rag_quote_summary($d);
    }
    return mb_substr(json_encode($d, JSON_UNESCAPED_UNICODE) ?: '', 0, 80);
}

/** 견적 카드 요약(도구 로그용) — 지역·운임 상태 (순수 함수) */
function rag_quote_summary(array $d): string
{
    $q = $d['quote'] ?? null;
    if (!is_array($q)) { return ''; }
    return ' · 지역 ' . ($q['region'] ?? '없음') . ' · 운임 ' . (string) ($q['freight_text'] ?? '')
        . (!empty($d['region_error']) ? ' · 지역 해석 실패' : '');
}

/** 견적 카드(quote_draft) 이벤트는 마지막 것만 남긴다 (순수 함수) */
function rag_last_quote_only(array $events): array
{
    $last = null;
    foreach ($events as $i => $ev) { if (($ev['type'] ?? '') === 'quote_draft') { $last = $i; } }
    if ($last === null) { return $events; }
    return array_values(array_filter($events, static fn($ev, $i) => ($ev['type'] ?? '') !== 'quote_draft' || $i === $last, ARRAY_FILTER_USE_BOTH));
}

/** 답변이 '제품을 찾아/검색해 드리겠다'는 약속으로 끝나는지 (순수 함수) — 도구 호출 없이 끝나면 손님이 결과 없이 기다리게 됨 */
function rag_is_search_promise(string $text): bool
{
    $tail = mb_substr(trim($text), -80);
    if (preg_match('/(주시면|주신다면|알려\s*주세요|말씀해\s*주세요)[^.!?]{0,40}(드릴게요|드리겠습니다|드릴께요|볼게요|보겠습니다)\s*[.!]?\s*$/u', $tail)) {
        return false;   // '면적을 알려 주시면 찾아 드리겠습니다' — 고객 답을 기다리는 조건부 안내(지금 검색할 수 없음)
    }
    return preg_match('/(찾아|검색해|보여|알아봐)\s*(드릴게요|드리겠습니다|드릴께요|볼게요|보겠습니다)|잠시만\s*기다려/u', $tail) === 1;
}

/**
 * 답변 글 형식 정리 (순수 함수) — 상담 말풍선은 글자 그대로 표시하므로 마크다운 기호가 남지 않게.
 * 굵게(**…**)·제목(#) 기호 제거, 문장 끝 콜론('…제품입니다:')은 마침표로. 목록의 '- 제품명: 설명' 처럼 줄 중간 콜론은 그대로.
 * 화면(public/assets/chat-ai.js cleanChatText)과 같은 규칙.
 */
function rag_clean_answer_format(string $text): string
{
    $t = (string) preg_replace('/\*\*([^*\n]+?)\*\*/u', '$1', $text);
    $t = str_replace('**', '', $t);
    $t = (string) preg_replace('/^[ \t]*#{1,6}[ \t]+/mu', '', $t);
    return (string) preg_replace('/([다요죠])[ \t]*[:：][ \t]*$/mu', '$1.', $t);
}

/**
 * 어색한 번역투 표현을 쇼핑몰에서 쓰는 말로(순수 함수, 마스터님 12-09 — '동일한 예상 자재비를 갖고 있습니다' → '예상 자재비가 동일합니다'). 두 상담 공통
 */
function rag_natural_phrases(string $text): string
{
    // 받침이 있으면 '이'(가격이·금액이), 없으면 '가'(자재비가·단가가)
    $subj = static function (string $noun): string {
        $code = mb_ord(mb_substr($noun, -1, 1, 'UTF-8'), 'UTF-8');
        $jong = ($code >= 0xAC00 && $code <= 0xD7A3) && (($code - 0xAC00) % 28) !== 0;
        return $noun . ($jong ? '이' : '가');
    };
    // '동일한 예상 자재비를 갖고 있습니다' → '예상 자재비가 동일합니다'
    return (string) preg_replace_callback(
        '/(?:같은|동일한)\s*(예상\s*자재비|가격|금액|단가)(?:을|를)\s*(?:갖고|가지고)\s*있(습니다|어요|으며|고)/u',
        static fn(array $m): string => $subj($m[1]) . ' ' . ['습니다' => '동일합니다', '어요' => '같아요', '으며' => '동일하며', '고' => '동일하고'][$m[2]],
        $text);
}

/**
 * 제품 추천이 약한 턴인지(순수 함수, 12-09): 제품 검색을 했는데 표가 비었거나, 맞는 규격이 없어 유사 제품 표·대체품 표를 보였을 때.
 * 화면은 이 때 답 아래에 카카오톡 채널 1:1 상담 안내를 띄운다(로그인 계정만 — 비회원은 안내 스크립트가 없음, A3).
 */
function rag_weak_match(bool $searched, int $cards, int $similars, int $substitutes): bool
{
    return $searched && ($cards === 0 || $similars > 0 || $substitutes > 0);
}

/**
 * 빠른 상담 추천 표(12-09)가 보이는 답 글 다듬기(순수 함수): 표가 제품을 보여 주므로 글의 제품 나열 줄('- 제품명: …'·'1. …')과
 * 마침표 없이 2줄 넘게 이어진 조각 줄('500㎡ 기준 블록 약 25,380장 필요' 반복), '원하시는 제품을 선택해 주세요' 같은 끝맺음을 뺀다.
 * 다 빠지면 '조건에 맞는 제품을 찾았습니다.' 한 줄.
 */
function rag_quick_pick_tidy(string $text): string
{
    $lines = explode("\n", $text);
    $keep  = [];
    $frag  = [];
    $flush = static function () use (&$frag, &$keep): void {
        if (count($frag) === 1) { $keep[] = $frag[0]; }   // 한 줄짜리는 그대로(2줄 이상 나열만 뺌)
        $frag = [];
    };
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') { $flush(); $keep[] = ''; continue; }
        if (preg_match('/^(?:[-•*·]|\d+[.)])\s*/u', $t)) { $flush(); continue; }
        if (!preg_match('/[.!?)]$|(?:니다|세요|어요|아요|해요|까요)$/u', $t)) { $frag[] = $t; continue; }
        $flush();
        $keep[] = $t;
    }
    $flush();
    // 권장 수량·필요 개수 문장은 표의 '권장 N개'가 보여 주므로 뺀다(마스터님 12-09 — '권장 수량은 총 20개입니다.')
    $qty = '/권장\s*수량|수량[^.!?]*\d[\d,]*\s*(?:개|본|장|매|세트|EA)|(?:\d[\d,]*(?:\.\d+)?\s*(?:개|본|장|매|㎡|m²|m2|세트|EA)\s*(?:정도|가량)?\s*(?:가|이)?\s*(?:필요|사용|들어))/u';
    foreach ($keep as $k => $line) {
        if ($line === '') { continue; }
        $sents = preg_split('/(?<=[.!?])\s+/u', $line) ?: [$line];
        $keep[$k] = trim(implode(' ', array_filter($sents, static fn(string $x): bool => !preg_match($qty, $x))));
    }
    // 문장만 남은 줄들은 한 문단으로 붙인다('…있습니다.\n\n사람만 다니는 …' → 한 문단, 마스터님 12-09)
    $joined = [];
    foreach ($keep as $line) {
        if ($line === '') { continue; }
        $last = count($joined) - 1;
        if ($last >= 0 && preg_match('/[.!?]$/u', $joined[$last]) && preg_match('/[.!?]$/u', $line) && !preg_match('/^\s*(?:[-*•·]|\d+[.)])\s/u', $line)) {
            $joined[$last] .= ' ' . $line;
        } else {
            $joined[] = $line;
        }
    }
    $out = implode("\n", $joined);
    $out = (string) preg_replace('/\s*(?:원하시는\s*제품을\s*선택해\s*주세요|선택이\s*필요하시(?:면|다면)\s*(?:알려|말씀해)\s*주세요)[.!]?/u', '', $out);
    $out = trim((string) preg_replace("/\n{3,}/", "\n\n", $out));
    return $out !== '' ? $out : '조건에 맞는 제품을 찾았습니다.';
}

/**
 * 답 글에서 배송 지역(시·도)·운임 계산을 묻는 문장을 뺀다(순수 함수, 마스터님 요청 2026-12-09 — 대화는 상품 추천만, 운반비는 견적 목록·견적 요청 화면에서).
 * 예: '현재 상품 금액만 계산되었으며, 정확한 운임 계산을 위해 배송 지역(시·도)을 알려 주시면 좋겠습니다.' 문장째 뺀다.
 * 지역·운임을 함께 말하며 알려 달라는 문장, '상품 금액만 (먼저) 계산' 문장만 — 배송 일정 안내(담당자 연락) 문장은 그대로. 다 빠지면 원문 그대로.
 */
function rag_strip_region_ask(string $text): string
{
    $lines = [];
    foreach (explode("\n", $text) as $line) {
        $sentences = preg_split('/(?<=[.!?])\s+/u', $line) ?: [$line];
        $kept = array_filter($sentences, static fn(string $sen): bool => !(
            preg_match('/상품\s*금액만/u', $sen)
            || (preg_match('/운임|운반비|배송비/u', $sen) && preg_match('/시\s*·\s*도|시도|지역/u', $sen) && preg_match('/알려|말씀/u', $sen))
        ));
        if ($kept || trim($line) === '') { $lines[] = trim(implode(' ', $kept)); }
    }
    $out = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    return $out !== '' ? $out : $text;
}

/** 상품 카드가 없는 답의 끝 '원하시는 제품을 선택해 주세요.' 제거 (순수 함수) — 고를 카드가 없는데 선택하라는 안내가 붙지 않게 */
function rag_strip_dangling_choice(string $text, array $events): string
{
    if (in_array('product_cards', array_column($events, 'type'), true)) {
        return $text;
    }
    $out = rtrim((string) preg_replace('/\s*원하시는\s*제품을\s*선택해\s*주세요\.?\s*$/u', '', $text));
    return $out !== '' ? $out : $text;   // 그 문장뿐이면 빈 답변이 되지 않게 그대로
}

/**
 * OpenAI Tool Use 루프 — AJAX 응답용 (SSE 없음)
 *
 * @return array{ok:bool, text:string, events:list<array>, error?:string}
 */
/**
 * 답 글의 제품 길이(L) mm → m (순수 함수, 사용자 요청 11-26 — A14): '길이 1000mm'·'길이 L 2,500mm'·'길이(L): 500mm'·'1000mm 길이' → 1m·2.5m·0.5m.
 * '길이'라는 말이 붙은 값만 바꾼다(폭·높이·두께 mm 와 규격 표기 300×1000×32 는 그대로).
 */
function rag_length_m_text(string $text): string
{
    $num = '(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d+))?\s*(?:mm|㎜)(?![a-zA-Z])';
    $toM = static function (string $int, string $frac): string {
        $mm = (float) (str_replace(',', '', $int) . ($frac !== '' ? '.' . $frac : ''));
        return ai_len_m($mm) . 'm';
    };
    $text = (string) preg_replace_callback('/(길이\s*(?:\(L\)|L)?\s*(?:은|는|이|가|:|：)?\s*(?:약\s*)?)' . $num . '/u',
        static fn(array $m) => (float) str_replace(',', '', $m[2]) > 0 ? $m[1] . $toM($m[2], $m[3] ?? '') : $m[0], $text);
    return (string) preg_replace_callback('/(?<![\d.,×*xX])' . $num . '(\s*(?:짜리\s*)?길이)/u',
        static fn(array $m) => (float) str_replace(',', '', $m[1]) > 0 ? $toM($m[1], $m[2] ?? '') . $m[3] : $m[0], $text);
}

function rag_process(array $messages, string $sid, string $style = 'consult'): array
{
    global $config;

    $member  = function_exists('consult_cta_visible_now') && consult_cta_visible_now();   // 세션을 닫기 전에(실패 문구 끝말 — 로그인 계정만 카카오톡 안내)
    $started = microtime(true);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $apiKey = $config['openai']['api_key'] ?? '';
    $model  = $config['openai']['model']   ?? 'gpt-4o-mini';
    if (!$apiKey) {
        return rag_fail('no_key', 'config openai.api_key 비어 있음', $member);
    }

    // 프롬프트·근거 생성(rag_build_prompt) — 내용은 분리 전과 동일
    $recentCards = rag_recent_cards($sid);
    $prompt      = rag_build_prompt($messages, $recentCards, $style);
    $system      = $prompt['system'];
    $categoryKey = $prompt['categoryKey'];
    $legalDocs   = $prompt['legalDocs'];

    $explicit    = rag_explicit_conditions($messages);
    $system     .= rag_clarify_hint($explicit);   // 이번 고객 말이 모호하면(어느 길이인지·어느 치수인지) 확인 질문 근거 — 해당 턴에만 붙음
    $oaiMessages = array_merge([['role' => 'system', 'content' => $system]], $messages);
    $responseText = '';
    $events       = [];
    $maxIter      = 3;
    $toolUsed     = false;
    $forceSearch  = false;   // '찾아 드릴게요'만 하고 끝난 응답 → 1회 검색 재요청
    $forceAdd     = false;   // 빠른 견적 창: 찾고도 담지 않고 '골라 주세요'로 끝난 응답 → 1회 담기 재요청
    $forcedAdd    = false;
    $cartTouched  = false;   // 이번 턴에 빼기·수량 바꾸기(update_cart)를 했는지
    $addedIds     = [];      // 이번 턴에 add_to_cart 로 담은 상품 id
    $chatUrl      = $config['openai']['chat_url'] ?? 'https://api.openai.com/v1/chat/completions';
    $answered     = false;   // 도구 없이 끝난(최종 답을 받은) 응답이 있었는지
    $promised     = '';      // 검색 약속 문장(강제 검색 재요청 때 버림 — 도구가 안 불리면 되살림)
    $toolLog      = [];      // 부른 도구 이름·인자·결과 요약(시험 결과 기록용 — chat.php 는 화면에 보내지 않음)
    $turnCards    = [];      // 이번 턴 검색 결과 카드(동률 최저가 안내용)
    $gradeMix     = '';      // 등급이 섞인 그레이팅 표 안내(마스터님 12-23)
    $formAlt      = '';      // 없는 형태의 수로관 안내(마스터님 12-23)
    $missingRegs  = [];      // 표에 없는 형태 말(날개형 등)의 등록 규격 — 답에 없으면 한 문장으로 넣음
    $similars     = [];      // 이번 턴 유사 제품 표(맞는 규격 없음) — 답 첫 문장을 AI_SIMILAR_LEAD 로
    $noMatch      = false;   // 이번 턴 검색이 '일치하는 상품 없음' 고정 문장을 돌려줌(톤 가이드 5-2)
    $substitutes  = [];      // 이번 턴 대체품 표(찾은 품목이 없어 넓힌 검색) — 답에 그 사실이 없으면 안내 문장을 넣음
    $preToolText  = '';      // 도구 호출과 함께 온 중간 글(최종 답이 없을 때만 사용)
    $claimEvidence = [];     // 이번 턴 material_info 제조사 원문(by_product) — 성능 문장 근거 대조(rag_claim_supported, 12-17)
    $basicsSeen   = [];      // material_info·search_products 가 준 확인된 기본 정보(국가표준·등록 상품) — 답에 실제로 쓴 것만 출처 카드로
    $known        = $system . ' ' . implode(' ', array_map(static fn($m) => (string) ($m['content'] ?? ''), $messages));   // 답에 나올 수 있는 확인된 글(KS 번호 대조용)
    // 검색 입력 보완(GPT 가 빠뜨려도 서버가 지킴): 고객이 말한 통행 조건(하중 등급), '다른 제품' 요청이면 직전 추천표 상품 제외
    $lastUser = '';
    foreach (array_reverse($messages) as $m) {
        if (($m['role'] ?? '') === 'user') { $lastUser = (string) ($m['content'] ?? ''); break; }
    }
    $wantsAlt    = $recentCards && rag_wants_alternative($lastUser);
    // '과한 제품'인데 직전 표가 이미 가장 낮은 하중 등급(보행자용) — 빼고 다시 찾지 않고 그 사실을 근거로 알린다(운영 상담 #194)
    $alreadyLowest = $recentCards && rag_wants_lighter($lastUser) && rag_all_lowest_grade(ai_rows_by_ids(array_column($recentCards, 'id')));
    $lowestNote    = $alreadyLowest ? rag_already_lowest_note(array_column($recentCards, 'name')) : '';
    if ($alreadyLowest) {
        $system .= "\n\n=== 이번 고객 말 확인 ===\n- 고객이 직전 제품이 과하다고 했지만, {$lowestNote} 하중 등급을 더 낮춘 제품은 없다. 이 사실을 먼저 전한다. 앞 대화에 없던 사실(예: 앞 제품이 과한 등급이었다)을 만들지 않는다.\n"
            . ($wantsAlt
                ? "- 고객이 다른 제품도 원했으므로 검색 결과(note)를 이어서 전한다.\n"
                : "- 다른 제품을 찾지 않는다(search_products 를 다시 부르지 않음). 금액이 부담인지(더 저렴한 제품) 크기·규격이 문제인지 한 가지만 묻는다.\n");
        $oaiMessages[0]['content'] = $system;
    }
    // 고객이 이번에 말한 형태 말 중 카탈로그에 실제로 있는 것(날개형 등) — 검색어에 없으면 서버가 더함
    $formTerms = ($ft = rag_form_terms($lastUser)) ? array_keys(ai_missing_terms_registered($ft)) : [];
    // 빠른 견적 창: 고객이 품명+규격을 직접 말했고 같은 상품이 있으면(아직 목록에 없을 때) 케이토목처럼 그 상품을 바로 담는다(A11, 운영 시험 11-24)
    $namedRow = null;
    if ($style === 'quick') { quick_turn_state($lastUser); }   // 바꿔 담기 판단용(같은 턴에 함께 담은 줄·'같이 넣어줘'는 빼지 않음)
    if ($style === 'quick' && ($named = quick_match_named($lastUser)) !== null) {
        $namedRow = quick_match_find($named['name'], $named['spec']);
        if ($namedRow && isset(cart_session_read()[(int) $namedRow['id']])) { $namedRow = null; }
    }
    // 빠른 견적 창: 개수 없이 설치 길이·면적만 말함('10미터쯤 설치할거야') → 목록의 수량 미정 줄을 권장 수량으로(사용자 피드백 11-24)
    //   이번 말에 자재 이름이 있으면('그레이팅 폭 300 20m') 다른 제품 이야기일 수 있어 서버가 정하지 않는다(GPT 가 프롬프트대로)
    $qInstall  = $style === 'quick' && rag_detect_category([['role' => 'user', 'content' => $lastUser]]) === '' && quick_match_named($lastUser) === null ? quick_install_amount($lastUser) : null;
    $forcedQty = false;
    $forceUpdate = false;
    // 품목은 앞선 말에만 있어도('그레이팅 필요해요' → '폭 320 10m씩 2줄 승용차') 치수를 말하면 검색(운영 시험 11-27 — 검색 없이 '등록 안 됨')
    $mustSearch = rag_must_search($lastUser, $explicit, $formTerms, (bool) $recentCards, (string) (($recentCards ? rag_recent_cond($sid) : [])['query'] ?? '') ?: quick_fq_user_text($messages), $alreadyLowest && !$wantsAlt);
    $forcedMust = false;
    // 바로 묻는 질문('흄관 300mm 있어요?'·'가격 알려 주세요') — 필수 항목을 되묻기 전에 검색 먼저(마스터님 결정 12-22). 되물은 답은 표가 비었을 때 쓰려고 남긴다
    $directAsk   = ai_direct_inquiry_enabled() && !($alreadyLowest && !$wantsAlt) && rag_direct_inquiry($lastUser);
    $directAskQ  = '';   // 검색 전에 GPT 가 쓴 되묻는 답
    $directFallback = false;
    $wantsCheap  = $recentCards && rag_wants_cheaper($lastUser);
    $trafficInfo = rag_traffic_info($messages);
    $recentCond  = $recentCards ? rag_recent_cond($sid) : [];
    $runsCtx     = ai_install_runs_enabled() ? install_runs_from_messages($messages) : null;   // 여러 줄 설치('10m씩 2줄'·'10m, 15m'·'총 30m 3줄') — 마지막으로 설치 길이를 말한 고객 말 기준(2026-11-26)
    $searchCtx   = [
        'explicit'     => $explicit,
        'channel_size' => rag_channel_size($messages),
        'model_code' => rag_said_model($messages),
        'place_hint'   => rag_place_hint($messages),
        'said_channel' => (bool) preg_match('/수로|측구|트렌치|플륨/u', implode(' ', array_map(static fn($m) => ($m['role'] ?? '') === 'user' && is_string($m['content'] ?? null) ? $m['content'] : '', $messages))),
        'runs'         => $runsCtx,
        'traffic'      => $trafficInfo,
        'recent_cards' => $recentCards,
        'recent_cond'  => $recentCond,
        'exclude'      => $wantsAlt ? (rag_session_shown_ids($sid) ?: array_column($recentCards, 'id')) : [],   // 이 상담에서 보인 제품 전체(최근 30개)
        'already_lowest' => $alreadyLowest && !$wantsAlt,   // '과한'만 말함 → GPT 가 넘긴 제외도 뺌. '다시 추천'·'다른 거'를 함께 말하면 제외 검색은 그대로(안내만 앞에)
        'form_terms'   => $formTerms,
        'cheaper'      => $wantsCheap,
        // 수량·최종 비교, 설치 길이만 새로 말함('설치 구간은 총 20m야'), '이 제품 써도 돼?' → 직전 표 제품으로(앞서 뺀 제품을 다시 꺼내지 않게)
        'only_recent'  => $recentCards && !$wantsAlt && (rag_wants_quantity($lastUser) || rag_wants_compare($lastUser) || $explicit['last'] === ['length_m'] || (!empty($runsCtx['last']) && array_diff($explicit['last'], ['length_m']) === []) || rag_wants_suitability($lastUser)),
        'stronger'     => $recentCards && rag_wants_stronger($lastUser),   // '더 튼튼한 거' → 확인된 하중 등급이 더 높은 제품만
        'reshow'       => !$wantsAlt && rag_wants_reshow($lastUser),   // '아까 그거 다시 보여줘' → 앞서 뺀 제품 제외를 풀어 줌(고객의 최신 요청 우선)
        'similar_dims' => $recentCards && rag_wants_similar($lastUser) ? rag_common_dims(ai_rows_by_ids(array_column($recentCards, 'id'))) : [],
        'recheck'      => $recentCards && !$wantsAlt && $trafficInfo['last_strong'] && in_array($trafficInfo['class'], ['car', 'truck'], true),   // 차량 조건을 이번에 말함 → 앞서 보인 제품 재확인
        'recheck_ids'  => $recentCards && rag_wants_previous($lastUser) ? array_slice(rag_session_shown_ids($sid), 0, 12) : [],   // '앞에 추천했던 제품들' → 직전 표만이 아니라 이 상담에서 보인 제품
    ];

    // 경계석: 설치 장소(차량이 닿는지)를 아직 모르면 검색·추천 전에 장소부터 묻는다(사용자 요청 11-27 — 운영 시험 '경계석 15m'에 바로 추천). 두 상담 같은 질문
    if (ai_install_runs_enabled() && !$recentCards
        && ($cq = rag_curb_place_question($messages, ($trafficInfo['class'] ?? '') !== '' && ($trafficInfo['strength'] ?? '') === 'strong')) !== null) {
        return ['ok' => true, 'text' => function_exists('quick_reply_units') ? quick_reply_units($cq) : $cq, 'events' => [], 'category' => $categoryKey, 'tools' => [], 'unverified_ks' => []];
    }

    for ($iter = 0; $iter < $maxIter; $iter++) {
        $payload = [
            'model'       => $model,
            'stream'      => false,
            'tools'       => ai_tool_definitions(),
            'tool_choice' => $forceSearch ? ['type' => 'function', 'function' => ['name' => 'search_products']]
                : ($forceAdd ? ['type' => 'function', 'function' => ['name' => 'add_to_cart']]
                : ($forceUpdate ? ['type' => 'function', 'function' => ['name' => 'update_cart']] : 'auto')),
            'messages'    => $oaiMessages,
        ];
        $forceSearch = false;
        $forceAdd    = false;
        $forceUpdate = false;

        // 턴 전체 시간 한도(RAG_TIME_BUDGET) 안에서만 기다림 — 화면이 먼저 끊겨 관리자 기록 없이 사라지지 않게
        $left = (int) floor(RAG_TIME_BUDGET - (microtime(true) - $started));
        $failExtra = ['text' => $responseText, 'events' => $events, 'tools' => $toolLog, 'category' => $categoryKey];
        if ($left < 8) {
            return rag_fail('time_budget', ($iter + 1) . '번째 AI 요청 전 남은 시간 ' . max(0, $left) . '초', $member,
                ['step' => $iter + 1, 'elapsed' => round(microtime(true) - $started, 1)], $failExtra);
        }
        $curlInfo = [];
        $raw = rag_chat_call($chatUrl, $payload, $apiKey, $curlInfo, min(45, $left));
        $failCtx = $curlInfo + ['step' => $iter + 1, 'elapsed' => round(microtime(true) - $started, 1)];
        if ($raw === false) {
            [$fc, $fd] = rag_fail_from_curl($curlInfo);
            return rag_fail($fc, $fd, $member, $failCtx, $failExtra);
        }

        $resp = json_decode($raw, true);
        if (!$resp || isset($resp['error'])) {
            return $resp
                ? rag_fail('api_error', (string) ($resp['error']['message'] ?? '') . ' [' . (string) ($resp['error']['type'] ?? $resp['error']['code'] ?? '') . ']', $member, $failCtx, $failExtra)
                : rag_fail('bad_response', 'HTTP ' . ($curlInfo['http'] ?? 0) . ' — ' . mb_substr((string) $raw, 0, 120), $member, $failCtx, $failExtra);
        }

        $choice       = $resp['choices'][0]     ?? [];
        $message      = $choice['message']       ?? [];
        $finishReason = $choice['finish_reason'] ?? 'stop';
        $content      = rag_model_text_clean((string) ($message['content'] ?? ''));
        $toolCalls    = $message['tool_calls']   ?? [];

        $noTool = empty($toolCalls);   // 도구를 지정해 강제로 부르면 finish_reason 이 'stop' 으로 온다 — 도구 호출이 있으면 실행
        if ($noTool && $promised !== '' && ($content === '' || $content === null)) {
            $content = $promised;   // 강제 검색에도 도구를 안 부르면 버렸던 안내 문장이라도 돌려준다(빈 답변 방지)
        }
        $promised = '';
        // 검색하겠다고만 하고 도구 없이 끝난 응답: 손님은 결과 없이 기다리게 된다 → 그 문장은 버리고 search_products 를 1회 강제 호출
        if ($noTool && !$toolUsed && $maxIter === 3 && rag_is_search_promise((string) $content)) {
            $promised = (string) $content;
            $oaiMessages[] = ['role' => 'assistant', 'content' => (string) $content];
            $oaiMessages[] = ['role' => 'system', 'content' => '방금 제품을 찾아 드리겠다고 했다. 지금 search_products 를 호출하고, 결과 안내만 한다(같은 안내 문장 반복 금지).'];
            $forceSearch = true;
            $maxIter++;
            continue;
        }
        // 검색 없이 답한 턴인데 검색이 필요한 말(카탈로그의 형태 말·폭/길이 + 품목)이면 그 답은 버리고 search_products 를 1회 강제(운영 상담 #228·#233)
        if ($noTool && !$toolUsed && !$forcedMust && ($mustSearch || $directAsk
                || (rag_is_unregistered_claim((string) $content) && rag_product_family(quick_fq_user_text($messages)) !== ''))) {   // 검색 없이 '등록되지 않음'이라고 단정한 답도(운영 시험 11-27)
            $forcedMust = true;
            if ($directAsk && !$mustSearch && rag_is_question_reply((string) $content)) { $directAskQ = (string) $content; }
            $promised = (string) $content;   // 강제해도 도구를 안 부르면 이 답이라도 돌려준다
            $oaiMessages[] = ['role' => 'system', 'content' => '고객이 말한 조건(품목·폭·길이·형태)으로 지금 search_products 를 호출해 등록 여부와 규격을 확인한 뒤 그 결과로 답한다. 검색 없이 등록되지 않았다·특수 제작이 필요하다고 단정하지 않는다.'];
            $forceSearch = true;
            $maxIter++;
            continue;
        }

        // 빠른 견적 창(케이토목 1분 자동견적 그대로 — A9·A11): 찾은 제품을 담지 않고 '원하시는 제품을 선택해 주세요'로 끝난 답은 버리고
        // add_to_cart 를 1회 강제(운영 상담 #260). 확인 질문('?')으로 끝난 답(안전 필수 조건 묻기)은 그대로 둔다.
        // 추천 표·직접 담기(FEATURE_AI_QUICK_PICK_TABLE, 12-09)가 켜져 있으면 강제로 담지 않는다 — 고객이 표의 [담기]로 담음
        if ($noTool && $style === 'quick' && !ai_quick_pick_table_enabled() && !$forcedAdd && $namedRow && !in_array((int) $namedRow['id'], $addedIds, true) && !$cartTouched) {
            // 고객이 말한 품명·규격 그대로의 상품 — 확인 질문('?')으로 끝났어도 먼저 수량 0(또는 말한 수량)으로 담고, 질문은 담은 뒤에
            $forcedAdd = true;
            $promised  = (string) $content;
            $label     = $namedRow['name'] . ' ' . quick_match_spec_text((string) $namedRow['spec']);
            $oaiMessages[] = ['role' => 'system', 'content' => "빠른 견적 창이다. 고객이 직접 말한 품명·규격과 같은 상품(id {$namedRow['id']}, {$label})을 지금 add_to_cart 로 담는다(product_id {$namedRow['id']}, quantity = 고객이 말한 개수, 설치 길이만 말했으면 그 길이로 계산한 개수, 없으면 0). 담은 뒤 '말씀하신 규격으로 우선 목록에 담았습니다' 한 줄, 그리고 안전에 꼭 필요한 조건(차량 통행 등)이 아직 없으면 그 하나만 한 줄로 묻는다(조건에 맞지 않으면 맞는 제품으로 바꿔 드린다고)."];
            $forceAdd = true;
            $maxIter++;
            continue;
        }
        if ($noTool && $style === 'quick' && !ai_quick_pick_table_enabled() && !$forcedAdd && $turnCards && !$cartTouched && !$similars   // 유사 제품 표(요청 규격 아님)는 담기를 강제하지 않음
            && !array_intersect(array_map(static fn($c) => (int) ($c['id'] ?? 0), $turnCards), $addedIds) && !str_contains((string) $content, '?')) {
            $forcedAdd = true;
            $promised  = (string) $content;   // 강제해도 도구를 안 부르면 이 답이라도 돌려준다
            $oaiMessages[] = ['role' => 'system', 'content' => '빠른 견적 창이다. 고객에게 고르라고 하지 말고, 방금 찾은 제품 중 고객 조건에 가장 알맞은 1개를 지금 add_to_cart 로 담는다(quantity = 고객이 말한 개수, 설치 길이·면적만 말했으면 suggested_qty, 수량 정보가 없으면 0). 담은 뒤 빠른 견적 창 답변 방식대로 짧게 답한다.'];
            $forceAdd = true;
            $maxIter++;
            continue;
        }

        // 빠른 견적 창: 고객이 개수 없이 설치 길이·면적만 말했는데 수량을 맞추지 않고 답함 → update_cart(length_m·area_m2)를 1회 강제(사용자 피드백 11-24)
        if ($noTool && $qInstall && !$forcedQty && !$cartTouched && !$addedIds && !$trafficInfo['last_strong'] && !$turnCards && ($qTargets = quick_qty_targets(cart_session_read()))) {
            $forcedQty = true;
            $promised  = (string) $content;
            [$qk, $qv] = [array_key_first($qInstall), spec_axis_num((float) reset($qInstall))];
            $what = $qk === 'length_m' ? '설치 길이 ' . quick_install_what($qInstall) : "면적 {$qv}㎡";
            $runsArg = isset($qInstall['runs_m']) ? ', runs_m [' . implode(', ', array_map('spec_axis_num', $qInstall['runs_m'])) . ']' : (isset($qInstall['run_count']) ? ", run_count {$qInstall['run_count']}" : '');
            $oaiMessages[] = ['role' => 'system', 'content' => "빠른 견적 창이다. 고객이 개수 없이 {$what}만 말했다. 목록의 수량을 정할 제품(product_id " . implode(', ', $qTargets) . ")을 지금 update_cart 에 product_id 와 {$qk} {$qv}{$runsArg} 로 넣어 권장 수량으로 맞춘다(quantity 는 넣지 않음, 제품마다 한 번씩). "
                . "그다음 결과 qty_basis 로 '{$what}이면 ○○ N개 정도 필요합니다. 수량을 맞춰 두었습니다' 한 줄로 답하고 개수를 다시 묻지 않는다. 계산할 수 없다는 결과면 그 제품만 개수를 묻는다."];
            $forceUpdate = true;
            $maxIter++;
            continue;
        }

        // 도구 호출과 함께 온 글('찾아볼게요·잠시만요', 검색 전 추측성 종류 설명, '오류가 발생' 등)은 최종 답이 오면 버린다 — 손님에게는 도구 결과를 본 뒤의 답만.
        // 최종 답이 끝내 비면 이 글을 대신 쓴다(빈 답변 방지).
        if ($content !== '' && $content !== null) {
            if ($noTool) {
                $responseText .= ($responseText !== '' ? "\n" : '') . $content;
            } else {
                $preToolText .= ($preToolText !== '' ? "\n" : '') . $content;
            }
        }

        if ($noTool) { $answered = true; break; }

        $toolUsed = true;
        $oaiMessages[] = $message;

        foreach ($toolCalls as $tc) {
            $input    = json_decode($tc['function']['arguments'] ?? '{}', true) ?? [];
            $rawInput = $input;   // GPT 가 실제로 넘긴 값(시험·검증용 기록 — 서버 보완 전)
            $fills    = [];
            $clarify  = '';
            if (($tc['function']['name'] ?? '') === 'search_products' && is_array($input)) {
                [$input, $fills, $clarify] = rag_prepare_search_input($input, $searchCtx);
            }
            if (($tc['function']['name'] ?? '') === 'update_cart' && is_array($input) && !isset($input['quantity'])) {
                [$input, $fills] = rag_apply_runs($input, $runsCtx, true, true);   // 설치 길이로 수량 맞춤 — 고객이 말한 줄 구성대로
            }
            $output   = ai_tool_dispatch($tc['function']['name'] ?? '', $input, $sid);
            if (($tc['function']['name'] ?? '') === 'update_cart') { $cartTouched = true; }
            if (($tc['function']['name'] ?? '') === 'add_to_cart') { $addedIds[] = (int) ($input['product_id'] ?? 0); }
            $toolData = json_decode($output, true) ?? [];
            if ($clarify !== '') { $toolData['clarify'] = $clarify; }   // 모호한 고객 말 — GPT 가 확인 질문을 하게(서버가 해석을 정하지 않음)
            if (($tc['function']['name'] ?? '') === 'search_products') {
                if (!empty($toolData['substitute'])) { $substitutes[] = $toolData['substitute']; }
                if (!empty($toolData['similar'])) { $similars[] = $toolData['similar']; }   // 맞는 규격이 없어 유사 제품 표(2026-11-26)
                if (str_contains((string) ($toolData['note'] ?? ''), AI_NO_MATCH_TEXT)) { $noMatch = true; }   // 일치하는 상품 없음 고정 문장(12-17)
                $gradeMix    = (string) ($toolData['grade_mix'] ?? '');   // 등급이 섞인 그레이팅 표 안내(12-23)
                $formAlt     = (string) ($toolData['form_alt'] ?? '');    // 없는 형태의 수로관 안내(12-23)
                $missingRegs = (array) ($toolData['missing_registered'] ?? []);   // 이번 턴 마지막 검색의 표에 없는 형태 말 등록 규격
                if ($lowestNote !== '') { $toolData['note'] = trim($lowestNote . ' ' . (string) ($toolData['note'] ?? '')); }
            }
            $toolLog[] = ['name' => (string) ($tc['function']['name'] ?? ''), 'input' => $input, 'raw_input' => $rawInput, 'fills' => $fills, 'clarify' => $clarify,
                          'result_ids' => array_values(array_map(static fn($p) => (int) ($p['id'] ?? 0), (array) ($toolData['products'] ?? []))),
                          'summary' => rag_tool_summary((string) ($tc['function']['name'] ?? ''), $toolData)];
            $known   .= ' ' . $output;
            if (($tc['function']['name'] ?? '') === 'material_info') { $claimEvidence = array_merge($claimEvidence, (array) ($toolData['by_product'] ?? [])); }   // 성능 문장 근거 = 제조사 원문(12-17)
            if (in_array($tc['function']['name'] ?? '', ['material_info', 'search_products'], true) && !empty($toolData['basics'])) { $basicsSeen[] = $toolData['basics']; }   // 검색 결과의 국가표준도 답에 쓰면 출처 카드
            if (($tc['function']['name'] ?? '') === 'search_products') { $turnCards = array_merge($turnCards, (array) ($toolData['products'] ?? [])); }

            foreach ($toolData['_sse'] ?? [] as $sseEvent) {
                $events[] = $sseEvent;
            }
            unset($toolData['_sse']);

            $oaiMessages[] = [
                'role'         => 'tool',
                'tool_call_id' => $tc['id'],
                'content'      => json_encode($toolData, JSON_UNESCAPED_UNICODE),
            ];
        }
    }

    // 도구 호출만 하다 반복 한도에 닿으면 최종 답 없이 끝난다(빈 답변) → 도구 없이 답만 1회 더 요청
    if (!$answered) {
        $left = (int) floor(RAG_TIME_BUDGET - (microtime(true) - $started));
        $curlInfo = [];
        $raw = $left < 8 ? false : rag_chat_call($chatUrl, ['model' => $model, 'stream' => false, 'tools' => ai_tool_definitions(), 'tool_choice' => 'none', 'messages' => $oaiMessages],
            $apiKey, $curlInfo, min(45, max(1, $left)));
        $final = $raw === false ? null : json_decode($raw, true);
        $content = rag_model_text_clean((string) ($final['choices'][0]['message']['content'] ?? ''));
        if ($content !== '') {
            $responseText .= ($responseText !== '' ? "\n" : '') . $content;
        } elseif ($responseText === '' && $preToolText === '') {
            $why = $left < 8 ? '마지막 요청 전 남은 시간 ' . max(0, $left) . '초'
                : ($raw === false ? implode(' — ', rag_fail_from_curl($curlInfo)) : (string) ($final['error']['message'] ?? '빈 답변'));
            return rag_fail('no_answer', $why, $member, $curlInfo + ['elapsed' => round(microtime(true) - $started, 1)],
                ['events' => $events, 'tools' => $toolLog, 'category' => $categoryKey]);
        }
    }

    // 빠른 견적 창: 강제해도 수량을 맞추지 않았으면 서버가 맞추고 한 줄을 앞에(같은 계산 — 개수를 묻는 문장은 뺌, 사용자 피드백 11-24)
    if ($qInstall && !$cartTouched && !$addedIds && !$trafficInfo['last_strong'] && !$turnCards && ($qTargets = quick_qty_targets(cart_session_read()))) {
        $qa = tool_quick_install_qty($qTargets, $qInstall, $sid);
        if ($qa['text'] !== '') {
            $responseText = $qa['text'] . "\n" . (string) preg_replace('/[^.?!\n]*(?:몇\s*개|수량|개수)[^.?!\n]*(?:알려|말씀|필요하신|정해)[^.?!\n]*[.?!]\s*/u', '', $responseText);
            array_push($events, ...$qa['events']);
            $toolLog[] = ['name' => 'update_cart', 'input' => $qInstall + ['product_ids' => $qTargets], 'raw_input' => [], 'fills' => ['server_install_qty'], 'clarify' => '', 'result_ids' => [], 'summary' => '서버 수량 맞춤: ' . $qa['text']];
        }
    }

    $events = rag_last_quote_only($events);   // 한 턴에 여러 개 담으면 견적 카드는 마지막(모두 담긴 상태) 하나만

    // 바로 묻는 질문으로 검색을 먼저 했는데 표가 비었으면(일치 없음·유사·대체 표도 없음) '일치 없음'이라고 단정하지 않고 처음에 되물은 답으로(12-22)
    if ($directAskQ !== '' && !$turnCards && !$similars && !$substitutes
        && !array_filter($events, static fn($e) => in_array($e['type'] ?? '', ['product_cards', 'quote_draft'], true))) {
        $responseText   = $directAskQ;
        $noMatch        = false;
        $directFallback = true;
    }

    if (trim($responseText) === '' && $preToolText !== '') {
        $responseText = $preToolText;
    }
    // 실제로 인용한 법령 근거만 출처로 표시(지어낸 번호는 버리고 표시는 본문에서 제거)
    $cit = rag_extract_legal_citations($responseText, $legalDocs);
    if (!$cit['sources'] && $legalDocs && ($implicit = rag_legal_implicit_ids($cit['text'], $legalDocs))) {   // [L번호] 없이 근거를 쓴 답에도 출처 카드(운영 상담 #235·#237)
        $cit = rag_extract_legal_citations($cit['text'] . implode('', array_map(static fn($id) => " [L{$id}]", $implicit)), $legalDocs);
    }
    $responseText = rag_strip_dangling_choice(rag_clean_answer_format($cit['text']), $events);   // ** 굵게·끝 콜론 정리 — 화면·저장·로그 모두 정리된 글
    if ($cit['sources']) {
        $events[] = ['type' => 'legal_sources', 'sources' => $cit['sources']];
    }
    // '제일 저렴한 것'을 담았는데 같은 금액 제품이 또 있으면 그 사실을 한 줄로(실제 GPT-4o 3차까지 안내 누락 — 프롬프트만으로는 일정하지 않음)
    $added = array_map(static fn($t) => (int) ($t['input']['product_id'] ?? 0), array_values(array_filter($toolLog, static fn($t) => $t['name'] === 'add_to_cart')));
    $responseText .= rag_tie_note($responseText, $added, $turnCards, $recentCards);
    $responseText = rag_strip_place_inference($responseText);
    $responseText = rag_fix_area_question($responseText, $categoryKey === 'pavement' && ai_install_runs_enabled() && rag_is_curb_only($messages) ? 'curb' : (string) $categoryKey);   // 길이로 까는 자재에 면적(㎡)을 물으면 그 자재 치수로(운영 상담 #224·#226)   // '식당 주방은 보행자 전용 구역이므로' 같은 장소 상식 근거(운영 상담 #224·#226)
    $responseText = rag_substitute_note($responseText, $substitutes);   // 대체품 표: GPT 가 따로 말한 '수로용 제외' 문장은 빼고 서버 안내를 한 번만(운영 상담 #193·#227)
    $responseText = rag_similar_lead($responseText, $similars, $style);   // 유사 제품 표: 첫 문장 고정(사용자 요청 11-26, 문장 = 톤 가이드 5-2)
    if ($noMatch && !$turnCards && !$similars && !$substitutes) {
        $responseText = rag_no_match_lead($responseText);   // 일치하는 상품 없음: 고정 문장을 서버가 글자 그대로(톤 가이드 5-2, 마스터님 12-17)
    }
    $matMakers = [];
    foreach ($events as $ev) { if (($ev['type'] ?? '') === 'material_sources') { $matMakers = array_merge($matMakers, array_column((array) ($ev['sources'] ?? []), 'maker')); } }
    if ($matMakers) { $responseText = rag_strip_source_phrases($responseText, $matMakers); }   // 제조사 출처는 화면 하단에만(2026-11-12)
    if ($turnCards && !$similars && !$substitutes) {   // 서버 안내는 맨 앞에 한 번만(마스터님 12-23) — 바로 묻는 질문의 없는 형태 안내는 이 두 문장이 답 전부
        if ($gradeMix !== '')    { $responseText = $directAsk ? $gradeMix : rag_single_lead($responseText, $gradeMix, RAG_GRADE_MIX_DROP); }
        elseif ($formAlt !== '') { $responseText = $directAsk ? $formAlt : rag_single_lead($responseText, $formAlt, RAG_FORM_ALT_DROP); $missingRegs = []; }
    }
    $responseText = rag_registered_note($responseText, $missingRegs);   // 없는 형태 말의 등록 규격을 빠뜨렸으면(운영 상담 #199)
    $responseText = rag_dedupe_evaluation($responseText);
    $responseText = rag_length_m_text($responseText);   // 제품 길이(L)는 항상 m(사용자 요청 11-26, A14) — '길이 1000mm' → '길이 1m'
    if (ai_install_runs_enabled()) {
        // 근거 없는 효과·성능 문장('하중을 견딜 수 있는'·'신뢰성이 높습니다') 빼기, 여러 줄 설치면 줄별 수량 기준 한 줄(사용자 요청 11-27)
        $responseText = rag_strip_unsupported_claims($responseText, (bool) array_filter($turnCards, static fn($c) => ($c['load_check'] ?? '') === 'verified' || isset($c['load_grade'])), rag_is_curb_only($messages), $claimEvidence);
        // 줄별 수량 기준 문단(rag_runs_basis_line)은 답변 글에 넣지 않는다 — 두 상담 모두 '권장 N개' 수량 안내 레이어로(기존 상담 표 11-30, 빠른 상담 견적 목록 12-01)
        $responseText = rag_strip_unlisted_dims($responseText, $turnCards, $messages);   // 표에 없는 치수('길이 1m')를 덧붙이지 않음(사용자 요청 11-27)
    }
    // 빠른 상담: 도구 없이 질문만 한 답 → 기존 상담과 같은 필수 항목 질문(폭·설치 길이 줄 구성·차량 등, 이미 말한 항목 빼고)으로 고정(사용자 요청 11-26)
    if ($style === 'quick' && ai_install_runs_enabled() && ((!$toolLog && !$events) || $directFallback) && rag_is_question_reply($responseText)) {
        $fqCat = $categoryKey === 'pavement' && rag_is_curb_only($messages) ? 'curb' : (string) $categoryKey;
        if (($fq = quick_first_question($fqCat, $messages, ($trafficInfo['class'] ?? '') !== '' && ($trafficInfo['strength'] ?? '') === 'strong')) !== null) { $responseText = $fq; }
    }
    // 두 상담 같은 단위 규칙(사용자 결정 11-26, A14): 길이·설치 길이만 m, 폭·높이·두께 등은 mm('폭 0.3m' → '폭 300mm'), 예시 붙은 질문의 '(mm)' 표시 빼기
    if (function_exists('quick_reply_units')) { $responseText = quick_reply_units($responseText); }
    if ($style === 'quick') { $responseText = quick_reply_tidy($responseText); }
    $responseText = rag_natural_phrases($responseText);
    if (ai_tone_guide_enabled()) { $responseText = rag_tone_terms($responseText); }   // '예상 운임' → '예상 운반비'(톤 가이드 표준 용어, 12-17)   // '동일한 예상 자재비를 갖고 있습니다' → '예상 자재비가 동일합니다'(12-09)
    if (ai_quick_pick_table_enabled()) { $responseText = rag_strip_region_ask($responseText); }
    if ($style === 'quick' && ai_quick_pick_table_enabled() && in_array('product_cards', array_column($events, 'type'), true)) { $responseText = rag_quick_pick_tidy($responseText); }   // 추천 표가 보이면 글의 제품 나열 빼기(12-09)   // 답 글의 배송 지역·운임 묻기 빼기(마스터님 12-09, 두 상담)   // '견적서는 화면에 이미 표시되고 있으며' 같은 화면 안내 말 빼기(운영 시험 11-24)
    if ($turnCards && !array_filter($turnCards, static fn($c) => (int) ($c['price_member'] ?? $c['price_b2c'] ?? 0) > 0)) {
        $responseText = rag_strip_price_claims($responseText);   // 표가 모두 가격 문의(0원)면 '가장 저렴·경제적' 같은 금액 비교 문장을 뺀다(2026-11-12 상용콘크리트)
    }               // '가장 경제적'을 제품 줄·마지막 문단에서 두 번 말하면 제품 줄 쪽을 뺌
    $basicSrc = rag_basic_sources_used($responseText, $basicsSeen);
    if ($basicSrc['standards'] || $basicSrc['products'] || $basicSrc['procurement']) {
        $events[] = ['type' => 'basic_sources'] + $basicSrc;
    }
    // 확인된 자료(프롬프트·도구 결과·고객 발화)에 없는 KS 번호 → 답 끝에 확인 필요 안내(본문은 고치지 않음)
    $ks = rag_guard_unverified_ks($responseText, $known);
    $responseText = $ks['text'];
    // 제품을 제대로 찾지 못한 턴(검색했는데 표가 없음·맞는 규격 없어 유사 제품·찾은 품목이 없어 대체품) → 답 아래 카카오톡 1:1 상담 안내(마스터님 12-09, 로그인 계정만 화면에 보임 — A3)
    if (rag_weak_match(in_array('search_products', array_column($toolLog, 'name'), true), count($turnCards), count($similars), count($substitutes))) {
        $events[] = ['type' => 'weak_match'];
    }

    return ['ok' => true, 'text' => $responseText, 'events' => $events, 'category' => $categoryKey, 'tools' => $toolLog, 'unverified_ks' => $ks['unknown']];
}
