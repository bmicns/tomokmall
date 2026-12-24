<?php
declare(strict_types=1);
/**
 * 기능 스위치 (app/features.php) — 새 기능을 운영에 반영한 뒤 아쉬우면 이 파일의 값만 false 로 바꿔
 * 반영 전 동작으로 바로 되돌린다(파일 1개 원격 배포 또는 FileZilla 업로드, DB 변경 없음). 사용자 요청 2026-11-23.
 *
 * 금지: 시크릿·환경별 값 넣기(.env 사용). 스위치를 끈 상태에서 기존 동작과 달라지는 코드를 넣지 않는다.
 */

// AI 상담 견적 카드(A8, B안) — false: 반영 전처럼(담기 전 묻기·배송 지역·update_cart·견적 카드·견적 요청 화면 지역 미리 선택 모두 없음)
const FEATURE_AI_QUOTE_CARD = true;

/**
 * AI 상담 견적 카드 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다.
 */
function ai_quote_card_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_QUOTE_CARD;
}

// 우측 하단 'AI 빠른 견적' 창(케이토목 1분 자동견적과 비슷한 짧은 상담 — 지금 AI 상담과 비교용, 사용자 결정 2026-11-23)
// 'off' = 안 보임 | 'staff' = 관리자·직원만 | 'all' = 모든 방문자. 견적 카드 스위치(FEATURE_AI_QUOTE_CARD)가 꺼져 있으면 보이지 않는다.
// 2026-11-26 사용자 결정: 기존 AI 상담과 함께 쓰기로 — 비로그인·개인·기업회원 모두에게(되돌리려면 'staff')
const FEATURE_AI_QUICK_CHAT = 'all';

/**
 * 이 사용자에게 우측 하단 빠른 견적 창을 보여 줄지. 테스트는 $setMode 로 이 요청 동안만 바꿀 수 있다.
 */
function ai_quick_chat_visible(?array $user, ?string $setMode = null): bool
{
    static $override = null;
    if ($setMode !== null) { $override = $setMode; }
    $mode = $override ?? FEATURE_AI_QUICK_CHAT;
    if (!ai_quote_card_enabled()) { return false; }
    return match ($mode) {
        'all'   => true,
        'staff' => in_array((string) ($user['role'] ?? ''), ['staff', 'admin'], true),
        default => false,
    };
}

// 빠른 견적 창 '견적서 사진 첨부'(A10, 사용자 결정 2026-11-24 — 안내·동의 후 사진을 OpenAI 로 보내 품목만 읽음, 사진 저장 안 함)
// false: 창에 사진 첨부 버튼이 안 보이고 서버도 사진을 받지 않는다(글 질문은 그대로)
const FEATURE_AI_QUICK_PHOTO = true;

/**
 * 빠른 견적 창 사진 첨부 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다.
 */
function ai_quick_photo_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_QUICK_PHOTO;
}

// 비교견적(마스터님 결정 2026-12-07~09, 시안 'CompareQuoteAfter') — '비교견적 해보기' 사진을 CLOVA OCR(표 추출)+gpt-4o-mini 로 읽어
// 품목·규격·수량·단가를 토목몰 회원가와 비교(같은 제품·대안·부가세 기준 맞추기), 로그인 회원만. 담기는 표의 [+]로 고객이 직접.
// false: 예전 사진 올리기(A10 — gpt-4o 로 품목만 읽어 견적 목록에 바로 담기, 비회원도)로 돌아간다.
// 켜 두어도 CLOVA 키(CLOVA_OCR_URL·CLOVA_OCR_SECRET)가 없는 서버에서는 예전 사진 올리기로 동작한다
const FEATURE_AI_COMPARE_QUOTE = true;

/**
 * 비교견적 켜짐 여부(사진 첨부 FEATURE_AI_QUICK_PHOTO 가 켜져 있을 때만 의미). 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다.
 */
function ai_compare_quote_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? (FEATURE_AI_COMPARE_QUOTE && trim((string) getenv('CLOVA_OCR_URL')) !== '' && trim((string) getenv('CLOVA_OCR_SECRET')) !== '');
}

// 설치 길이·질문 방식 개선(사용자 결정 2026-11-26 B안) — 여러 줄 설치 읽기('10m씩 2줄'·'10m, 15m'·'총 30m 3줄')·줄마다 수량 계산,
// 공통 질문 방식 구역(안내형 질문·단위와 예시·한 번에 묻기), 경계석 = 설치 길이·흄관 = 관류 질문. 기존 AI 상담·빠른 상담 공통.
// false: 반영 전처럼(한 줄 합계 계산, 반영 전 프롬프트 문장 — app/install_runs_legacy.php). 가격·단가 계산은 켜고 끄는 것과 관계없이 그대로
const FEATURE_AI_INSTALL_RUNS = true;

/**
 * 설치 길이 개선 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다.
 */
function ai_install_runs_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_INSTALL_RUNS;
}

// 맞는 규격이 없을 때 유사 제품 표(사용자 요청 2026-11-26) — 폭·길이가 다르면 가장 가까운 등록 치수, 반드시 지킬 규격(spec_strict, 포장 블록 두께 제외)이 없으면
// 같은 품목의 다른 규격, 필요한 하중 등급이 없으면 한 단계 높은 등급을 '요청하신 조건과 일치하는 상품이 없어 대안으로 상품을 안내해 드립니다.'(톤 가이드 5-2, 12-17)와 함께 표로.
// 차량용 포장 블록 두께(80T·공공 차도 100T)보다 얇은 제품·낮은 하중 등급은 유사 제품으로도 보이지 않는다(안전 규칙 그대로).
// false: 반영 전처럼 표 없이 안내만. 가격·단가·계산식은 관계없이 그대로
const FEATURE_AI_SIMILAR_PRODUCTS = true;

/** 유사 제품 표 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다. */
function ai_similar_products_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_SIMILAR_PRODUCTS;
}

// 빠른 상담 추천 제품 표·직접 담기(마스터님 요청 2026-12-09) — 대화에서 제품을 추천하면 답 아래 추천 제품 표를 보이고,
// 고객이 줄마다 [담기]를 눌러 견적 목록에 담는다(AI 가 바로 담지 않음 — 고객이 '담아 줘'라고 할 때만). 답 글에서 배송 지역(운임)을 묻지 않음(두 상담 공통).
// 견적서 사진(비교견적)은 그대로 읽은 품목을 바로 담는다. false: 반영 전처럼(AI 가 1개를 바로 담고 글만, 배송 지역 묻는 한 줄)
const FEATURE_AI_QUICK_PICK_TABLE = true;

/** 빠른 상담 추천 표·직접 담기 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다. */
function ai_quick_pick_table_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_QUICK_PICK_TABLE;
}

// AI 상담 톤앤매너 가이드(마스터님 12-17, docs/03-analysis/ai-tone/) — 두 상담 프롬프트에 말투 기준 구역(브랜드 성격·상담별 톤·표준 용어·정해진 문장)을 붙이고
// 어긋나는 옛 지시 문장을 바꾼다(app/rag.php RAG_TONE_*), 답 글의 '예상 운임' → '예상 운반비'. false: 프롬프트·답 글 후처리는 반영 전 그대로
// (서버가 넣는 고정 문장 — 일치 없음·대안·비교견적·사진 오류·첫 인사 — 은 스위치와 관계없이 새 문장). 가격·수량·하중 판정·안전 규칙은 관계없이 그대로
const FEATURE_AI_TONE_GUIDE = true;

/** 톤앤매너 가이드 프롬프트 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다. */
function ai_tone_guide_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_TONE_GUIDE;
}

// 바로 묻는 질문은 상품 표 먼저(마스터님 결정 2026-12-22, 모델 gpt-6-luna 유지) — '흄관 300mm 있어요?'·'PE 이중벽관 200 가격 알려 주세요'처럼
// 품목 이름과 함께 있는지·가격·단가·몇 m짜리를 물으면 설치 장소·길이를 되묻기 전에 search_products 를 먼저 부르게 한다(두 상담 공통, app/rag.php rag_direct_inquiry).
// 검색해도 표가 비면 예전처럼 필요한 정보를 묻는 답으로 돌아간다. false: 반영 전처럼(필수 항목을 모두 확인한 뒤 검색). 가격·검색 조건·안전 규칙은 관계없이 그대로
const FEATURE_AI_DIRECT_INQUIRY = true;

/** 바로 묻는 질문 상품 표 먼저 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다. */
function ai_direct_inquiry_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_DIRECT_INQUIRY;
}

// 그레이팅 등급별 표·수로관 규격 읽기(마스터님 2026-12-23, 두 상담 공통):
//  ① 고객이 차량 조건을 말하지 않았으면 그레이팅을 보행자용·승용차용·대형차용 모두 한 표에 보여 주고, 등급 안내는 서버가 한 번만 넣는다.
//  ② 수로관 '300x300'은 폭×깊이(셋째 숫자가 있으면 길이)로 읽고, 없는 형태(U형 등)는 수로관 종류의 규격만 두 문장으로 안내한다.
// false: 반영 전처럼. 가격·수량 계산·고객이 말한 차량 조건의 안전 규칙은 스위치와 관계없이 그대로
const FEATURE_AI_GRADE_SIZE_GUIDE = true;

// 모델명·관경으로 찾기(마스터님 2026-12-24, 두 상담 공통): 고객이 말한 모델명('NS-03')이 등록된 상품이면 그 모델만 찾고, 'D300'·'Ø300'은 폭이 아니라 관경으로 찾는다.
// false: 반영 전처럼(모델명 숫자를 빼고 이름으로만 검색). 가격·수량 계산·하중 안전 규칙은 그대로
const FEATURE_AI_MODEL_CODE = true;

/** 모델명·관경으로 찾기 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다. */
function ai_model_code_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_MODEL_CODE;
}

/** 등급별 표·수로관 규격 읽기 켜짐 여부. 테스트는 $set 으로 이 요청 동안만 바꿀 수 있다. */
function ai_grade_size_guide_enabled(?bool $set = null): bool
{
    static $override = null;
    if ($set !== null) { $override = $set; }
    return $override ?? FEATURE_AI_GRADE_SIZE_GUIDE;
}

// 확정 견적서 온라인 결제(포트원 V2·KG이니시스, 사용자 결정 2026-12-02) — 'off' = 안 보임 | 'staff' = 관리자·직원만(테스트 단계)
// | 'all' = 로그인 회원 전체(실결제 전환 후). 키(/app/.env)·DB 칸(orders.estimate_id)이 없으면 스위치와 관계없이 안 보인다(app/payment.php)
// 2026-12-03 마스터님 요청: 이니시스 심사 — 일반(개인)·기업회원에게도 결제 칸을 보임(되돌리려면 'staff')
const FEATURE_PAYMENT = 'all';

/** 이 사용자에게 결제 기능을 열지(스위치만). 테스트는 $setMode 로 이 요청 동안만 바꿀 수 있다. */
function payment_feature_allows(?array $user, ?string $setMode = null): bool
{
    static $override = null;
    if ($setMode !== null) { $override = $setMode; }
    $mode = $override ?? FEATURE_PAYMENT;
    if ($user === null) { return false; }
    if ($mode !== 'off' && payment_review_user($user)) { return true; }
    return match ($mode) {
        'all'   => true,
        'staff' => in_array((string) ($user['role'] ?? ''), ['staff', 'admin'], true),
        default => false,
    };
}

/**
 * 결제사 심사용 회원 계정인지 — 운영 /app/.env PAYMENT_EXTRA_USER_IDS=12,34 (12-03 마스터님 요청).
 * 이 계정은 테스트 단계에서도 결제가 보이고, 담당자 발송을 기다리지 않고 요청한 견적(접수됨)을 바로 결제할 수 있다.
 */
function payment_review_user(?array $user): bool
{
    if ($user === null) { return false; }
    $ids = array_filter(array_map('intval', explode(',', (string) getenv('PAYMENT_EXTRA_USER_IDS'))));
    return in_array((int) ($user['id'] ?? 0), $ids, true);
}
