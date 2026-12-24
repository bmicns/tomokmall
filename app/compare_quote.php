<?php
declare(strict_types=1);
/**
 * 비교견적 (app/compare_quote.php) — AI 빠른 상담 창 '비교견적 해보기'(마스터님 결정 2026-12-07~09, 시안 'CompareQuoteAfter')
 *
 * 흐름: 다른 업체 견적서 사진 → CLOVA OCR(General, 표 추출) → AI 1회(config openai.compare_model — gpt-6-luna, 2026-12-10 이전 gpt-4o-mini)로 품목·규격·수량·단가·부가세 표기·합계를 JSON 으로
 *       → 부가세 기준 맞추기(우리 가격 = 부가세 별도) → 같은 상품 찾기(app/quick_match.php) → 회원가(개인·기업)로 비교 + 대안.
 * 부가세(12-09 결정): ① 견적서 글자(부가세 포함/별도) ② 없으면 ×1.1 계산(품목 합계 ↔ 공급가액·합계) ③ 그래도 모르면 고객에게 묻는다.
 * 대안(12-08·09 결정):
 *   - 같은 제품이 있는 줄: 견적서 단가보다 싼 것만 — 같은 규격 다른 업체(먼저) → 하중 등급 낮음(나중, 그레이팅·덮개류만 — 등급을 확실히 아는 품목).
 *   - 같은 제품이 없는 줄: 싼 것으로 거르지 않고 유사 제품 규칙 — 가장 가까운 규격 → 하중 등급 높음 → 낮음(그레이팅·덮개류만). 합계에는 넣지 않는다.
 *   - 하중 등급 낮은 대안에는 등급별 사용 장소 문구(화면 ⓘ·담기 확인 창).
 * 보도블록 '두께가 얇은 상품' 대안(마스터님 12-10 결정 — docs/03-analysis/compare-quote-2026-12-09.md 9장):
 *   - 같은 종류(포장 블록)·같은 가로세로·같은 투수/불투수·같은 판매 단위이고 견적서 단가보다 싼, 더 얇은 블록. 일치 상품이 없는 줄(100T 등)에도 같다.
 *   - 두께만으로 쓸 수 있는 곳을 정하지 않는다: 상품에 적힌 용도 표기(보도용·차도용·소형차로용…)를 읽고, 없으면 '확인되지 않음'.
 *     비교 표는 사용 장소를 묻지 않고 바로 보여 주고, 고객이 그 대안을 담을 때 사용 장소를 고른다(맞을 때만 담김 — 화면).
 * 판매 단위(12-10): 견적서 단위와 우리 상품 단위(개·m²·m…)가 다르면 가격을 비교하지 않는다 — 같은 상품 줄·모든 대안 공통.
 * 지키는 것: 사진·OCR 원문은 저장·로그하지 않는다(요청 메모리에서만). OCR 글에서 전화·이메일·사업자번호 모양은 지우고 AI 에 보낸다.
 *       가격은 읽기만(우리 가격 = app/pricing.php effective_unit_price — 회원 등급별), 어떤 가격 값도 바꾸지 않는다(P0-4).
 */

require_once __DIR__ . '/quick_photo.php';
require_once __DIR__ . '/ai_tools.php';

const CMP_MAX_ITEMS = 10;
const CMP_PREFIX    = '[비교견적 사진]';
const CMP_TIP = [
    'pedestrian' => '사람만 다니는 곳(인도, 주방, 실내 등)에 쓰는 보행자용 제품입니다. 차량이 지나가는 곳에는 사용할 수 없습니다.',
    'car'        => '승용차, SUV가 지나가는 곳까지 쓸 수 있는 제품입니다. 트럭, 버스 등 대형 차량이 다니는 곳에는 사용할 수 없습니다.',
];
/** 얇은 블록 대안의 ⓘ 안내(일반 기준 — 참고용. 국토교통부 「보도 설치 및 관리 지침」 표 4.1, KDS 44 50 25) */
const CMP_TIP_THIN = '국토교통부 기준으로 보행자만 다니는 보도는 두께 60mm, 차량이 드나드는 보도는 80mm 이상, 도로 차도는 100mm 이상입니다. 실제 사용 가능 여부는 제품과 현장 조건에 따라 다릅니다.';
/** 두께가 얇은 대안을 찾는 포장 블록(분류 이름·품명) — 점자블록·경계·옹벽류는 아니다 */
const CMP_PAVING_RE     = '/인터로킹|인조화강블[록럭]|블랜딩블[록럭]|점토블[록럭]|잔디블[록럭]|보도블[록럭]|소형고압블[록럭]|투수블[록럭]/u';
const CMP_PAVING_NOT_RE = '/점자|장애인|경계|옹벽|보강토|축조|호안|집게|몰드/u';
const CMP_PROMPT = "아래는 건축·토목 자재 견적서 사진을 OCR 로 읽은 글과 표다. 품목 줄만 골라 JSON 으로 답한다: "
    . "{\"items\":[{\"name\":\"품명\",\"spec\":\"규격(치수·등급 그대로)\",\"qty\":수량 숫자 또는 null,\"unit\":\"단위\",\"unit_price\":단가(원, 숫자) 또는 null,\"unclear\":읽기 애매하면 true}],"
    . "\"vat_phrase\":\"견적서에 적힌 부가세 포함·별도 문구 그대로 또는 빈 글자\",\"supply_total\":공급가액 합계 숫자 또는 null,\"tax_total\":부가세(세액) 숫자 또는 null,\"grand_total\":총 합계 숫자 또는 null}. "
    . "vat_phrase 는 견적서에 '부가세 포함'·'VAT 포함'·'부가세 별도'·'VAT 별도' 처럼 단가·금액이 부가세를 포함하는지 적은 글이 있을 때만 그 글을 그대로 옮긴다. 부가세 금액 줄(세액·부가세 219,400 등)만 있으면 빈 글자. supply_total·tax_total·grand_total 은 견적서에 적힌 숫자만(직접 더하거나 계산하지 않는다, 없으면 null). "
    . "단가 칸이 없고 금액만 있으면 unit_price 는 금액÷수량. 운반비·운임·배송비·할인 줄은 품목이 아니다(빼기). "
    . "사람 이름·상호·회사명·전화번호·주소·이메일·사업자번호·계좌는 절대 적지 않는다. 숫자의 쉼표는 빼고 숫자로. 품목은 " . CMP_MAX_ITEMS . "개까지.";

/**
 * 손글씨·OCR 이 자주 잘못 읽는 표기 → 바른 표기 [정규식, 바꿀 글] (마스터님 12-09 — 잘못 읽은 줄을 모아 반복되는 것을 여기에 더함,
 * 관리자 '비교견적 점검' 화면·주 1회 분석). 상품 용어로 뜻이 하나뿐인 것만 넣는다(추측해 채우지 않음).
 */
const CMP_READ_FIX_NAME = [
    ['/벤체/u', '벤치'],                         // 손글씨 '치'→'체'(12-09 시험 견적서 4: '벤치1종' → '벤체종')
    ['/벤치\s*[lI|]\s*종/u', '벤치1종'],        // 숫자 1 을 l·I·| 로
];
const CMP_READ_FIX_SPEC = [
    ['/[øΦφ∅]/u', 'Ø'],
    ['/(^|[\s*×xX(])[0$]([1-9]\d{2,3})(?!\d)/u', '$1Ø$2'],   // 손글씨 Ø 를 0·$ 로(앞자리 0 인 치수는 없음 — 12-01 실측)
];

/** 품명·규격의 잘못 읽은 표기를 바로잡음 (순수 함수) → [품명, 규격, 바꾼 것이 있으면 원래 '품명 | 규격'] */
function cmp_read_fix(string $name, string $spec): array
{
    $n = $name;
    foreach (CMP_READ_FIX_NAME as [$re, $to]) { $n = (string) preg_replace($re, $to, $n); }
    $s = $spec;
    foreach (CMP_READ_FIX_SPEC as [$re, $to]) { $s = (string) preg_replace($re, $to, $s); }
    return [$n, $s, $n === $name && $s === $spec ? '' : trim($name . ' | ' . $spec, ' |')];
}

// ─────────────────────────────────────────────────────────── 사진 읽기

/** CLOVA OCR 응답 JSON → 줄 글 + 표(행마다 칸 글) (순수 함수). 개인정보 모양은 지운다. */
function cmp_clova_text(string $json): ?array
{
    $d = json_decode($json, true);
    $img = is_array($d) ? ($d['images'][0] ?? null) : null;
    if (!is_array($img) || ($img['inferResult'] ?? 'SUCCESS') !== 'SUCCESS') { return null; }
    $lines = [];
    $cur = '';
    foreach ((array) ($img['fields'] ?? []) as $f) {
        $cur .= ($cur === '' ? '' : ' ') . (string) ($f['inferText'] ?? '');
        if (!empty($f['lineBreak'])) { $lines[] = $cur; $cur = ''; }
    }
    if ($cur !== '') { $lines[] = $cur; }
    $tables = [];
    foreach ((array) ($img['tables'] ?? []) as $t) {
        $grid = [];
        foreach ((array) ($t['cells'] ?? []) as $c) {
            $words = [];
            foreach ((array) ($c['cellTextLines'] ?? []) as $ln) {
                foreach ((array) ($ln['cellWords'] ?? []) as $w) { $words[] = (string) ($w['inferText'] ?? ''); }
            }
            $grid[(int) ($c['rowIndex'] ?? 0)][(int) ($c['columnIndex'] ?? 0)] = quick_photo_scrub(implode(' ', $words));
        }
        ksort($grid);
        $rows = [];
        foreach ($grid as $r) { ksort($r); $rows[] = '| ' . implode(' | ', $r) . ' |'; }
        if ($rows) { $tables[] = implode("\n", $rows); }
    }
    $text = quick_photo_scrub(implode("\n", array_map('quick_photo_scrub', $lines)));
    return ['text' => $text, 'tables' => $tables];
}

/** 사진 → CLOVA OCR(표 추출) 원문 JSON. 실패 시 null + $fail(원인 — 사진·글 내용 없음) */
function cmp_clova_read(string $bytes, string $mime, ?array &$fail = null): ?string
{
    $url    = trim((string) (getenv('CLOVA_OCR_URL') ?: ''));
    $secret = trim((string) (getenv('CLOVA_OCR_SECRET') ?: ''));
    $fail   = null;
    if ($url === '' || $secret === '') { $fail = ['no_key', 'CLOVA_OCR_URL·CLOVA_OCR_SECRET 비어 있음', []]; return null; }
    $body = json_encode([
        'version'   => 'V2',
        'requestId' => bin2hex(random_bytes(8)),
        'timestamp' => (int) round(microtime(true) * 1000),
        'lang'      => 'ko',
        'enableTableDetection' => true,
        'images'    => [['format' => $mime === 'image/png' ? 'png' : 'jpg', 'name' => 'quote', 'data' => base64_encode($bytes)]],
    ]);
    $info = [];
    $raw = rag_curl_post($url, (string) $body, ['Content-Type: application/json', 'X-OCR-SECRET: ' . $secret], $info, 60);
    if ($raw !== false && (int) ($info['http'] ?? 200) < 400 && str_contains($raw, '"images"')) { return $raw; }
    [$code, $detail] = $raw === false ? rag_fail_from_curl($info) : ['ocr_error', 'CLOVA HTTP ' . ($info['http'] ?? 0)];
    $fail = [$code, $detail, $info];
    return null;
}

/** OCR 글·표 → AI 1회(compare_model) → 품목 JSON 글. 실패 시 null + $fail */
function cmp_llm_items(array $ocr, ?array &$fail = null): ?string
{
    global $config;
    $apiKey = $config['openai']['api_key'] ?? '';
    $url    = $config['openai']['chat_url'] ?? 'https://api.openai.com/v1/chat/completions';
    $fail   = null;
    if ($apiKey === '') { $fail = ['no_key', 'config openai.api_key 비어 있음', []]; return null; }
    $src = "[OCR 글]\n" . mb_substr($ocr['text'], 0, 6000) . ($ocr['tables'] ? "\n\n[표]\n" . mb_substr(implode("\n\n", $ocr['tables']), 0, 6000) : '');
    $model = (string) ($config['openai']['compare_model'] ?? 'gpt-6-luna');
    $effort = (string) ($config['openai']['compare_effort'] ?? 'none');
    $extra  = rag_model_params($model, $effort);
    if (($extra['reasoning_effort'] ?? 'none') === 'none') { $extra['temperature'] = 0; }   // 추론을 켠 추론 모델은 temperature 기본값(1)만 받는다
    $body = json_encode($extra + [
        'model'           => $model,
        'response_format' => ['type' => 'json_object'],
        rag_max_tokens_key($model) => 1500,
        'messages'        => [['role' => 'system', 'content' => CMP_PROMPT], ['role' => 'user', 'content' => $src]],
    ], JSON_UNESCAPED_UNICODE);
    $info = [];
    $raw = rag_curl_post($url, (string) $body, ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey], $info, 60);
    $d   = $raw === false ? null : json_decode($raw, true);
    $txt = $d['choices'][0]['message']['content'] ?? null;
    if (is_string($txt) && $txt !== '') { return $txt; }
    if ($raw === false) {
        [$code, $detail] = rag_fail_from_curl($info);
    } elseif (is_array($d) && isset($d['error'])) {
        [$code, $detail] = ['api_error', (string) ($d['error']['message'] ?? '')];
    } else {
        [$code, $detail] = ['bad_response', 'HTTP ' . ($info['http'] ?? 0) . ' — 비교견적 품목 답이 비어 있음'];
    }
    $fail = [$code, $detail, $info];
    return null;
}

/** 숫자 글('12,000원'·12000) → 정수 원 또는 null (순수 함수) */
function cmp_num(mixed $v): ?int
{
    if (is_int($v) || is_float($v)) { return $v > 0 ? (int) round($v) : null; }
    $s = preg_replace('/[^\d.]/', '', (string) $v) ?? '';
    return $s !== '' && is_numeric($s) && (float) $s > 0 ? (int) round((float) $s) : null;
}

/**
 * AI 가 돌려준 JSON 글 → 확인된 품목·부가세 표기·합계 (순수 함수). 개인정보 모양은 지우고, 품명 없는 줄은 뺀다.
 * @return array{items:list<array>, vat:string, vat_phrase:string, supply:?int, tax:?int, grand:?int, more:bool}|null
 */
function cmp_parse(string $json): ?array
{
    $d = json_decode($json, true);
    if (!is_array($d) || !is_array($d['items'] ?? null)) { return null; }
    $items = [];
    $more = false;
    foreach ($d['items'] as $it) {
        if (!is_array($it)) { continue; }
        $name = mb_substr(quick_photo_scrub((string) ($it['name'] ?? '')), 0, 60);
        if ($name === '') { continue; }
        if (count($items) >= CMP_MAX_ITEMS) { $more = true; break; }
        [$name, $spec, $read] = cmp_read_fix($name, mb_substr(quick_photo_scrub((string) ($it['spec'] ?? '')), 0, 60));
        $items[] = [
            'name'    => $name,
            'spec'    => $spec,
            'read'    => $read,
            'qty'     => is_numeric($it['qty'] ?? null) && (float) $it['qty'] > 0 ? (float) $it['qty'] : null,
            'unit'    => cmp_unit_text(mb_substr(quick_photo_scrub((string) ($it['unit'] ?? '')), 0, 8)),
            'price'   => cmp_num($it['unit_price'] ?? null),
            'unclear' => !empty($it['unclear']),
        ];
    }
    return [
        'items'  => $items,
        'vat'    => cmp_vat_from_phrase((string) ($d['vat_phrase'] ?? '')),
        'vat_phrase' => mb_substr(trim((string) ($d['vat_phrase'] ?? '')), 0, 40),
        'supply' => cmp_num($d['supply_total'] ?? null),
        'tax'    => cmp_num($d['tax_total'] ?? null),
        'grand'  => cmp_num($d['grand_total'] ?? null),
        'more'   => $more,
    ];
}

// ─────────────────────────────────────────────────────────── 부가세

/**
 * 견적서의 부가세 문구 → included·excluded·'' (순수 함수). AI 가 고른 값을 믿지 않고 문구를 직접 본다:
 * '별도'·'미포함'·'제외'·'불포함' = excluded, 그 밖의 '포함' = included. 부가세(VAT) 말이 없으면 ''.
 */
function cmp_vat_from_phrase(string $phrase): string
{
    $p = preg_replace('/\s+/u', '', $phrase) ?? '';
    if ($p === '' || !preg_match('/부가세|부가가치세|VAT|V\.A\.T/iu', $p)) { return ''; }
    if (preg_match('/별도|미포함|불포함|제외|비포함/u', $p)) { return 'excluded'; }
    return str_contains($p, '포함') ? 'included' : '';
}

/** 부가세 문구가 OCR 글에 정말 있는지(공백 무시) — 없으면 AI 가 지어낸 것으로 보고 버린다 (순수 함수) */
function cmp_vat_phrase_seen(string $phrase, string $ocrText): bool
{
    $p = preg_replace('/\s+/u', '', $phrase) ?? '';
    return $p !== '' && str_contains(preg_replace('/\s+/u', '', $ocrText) ?? '', $p);
}


/** 합계 숫자가 OCR 글에 정말 있는지(쉼표·공백 무시) — 없으면 AI 가 계산한 값으로 보고 버린다 (순수 함수) */
function cmp_number_seen(?int $n, string $ocrText): bool
{
    if ($n === null) { return false; }
    return (bool) preg_match('/(?<!\d)' . $n . '(?!\d)/', preg_replace('/(?<=\d)[,\s](?=\d{3})/u', '', $ocrText) ?? '');
}

/** AI 답 중 견적서에 없는 부가세 문구·합계 숫자는 버린다 (순수 함수) — 부가세 판단(cmp_vat_decide)이 견적서에 적힌 것만 쓰게 */
function cmp_keep_seen(array $parsed, string $ocrText): array
{
    if ($parsed['vat'] !== '' && !cmp_vat_phrase_seen($parsed['vat_phrase'] ?? '', $ocrText)) { $parsed['vat'] = ''; }
    foreach (['supply', 'tax', 'grand'] as $k) {
        if (!cmp_number_seen($parsed[$k] ?? null, $ocrText)) { $parsed[$k] = null; }
    }
    return $parsed;
}

/** 두 금액이 1% 안으로 같은지 (순수 함수) */
function cmp_near(?int $a, ?float $b): bool
{
    return $a !== null && $b !== null && $b > 0 && abs($a - $b) <= max(10, $b * 0.01);
}

/**
 * 견적서 단가의 부가세 포함 여부 (순수 함수, 12-09 결정): 'in' 포함 · 'ex' 별도 · 'none' 단가 없음(물을 필요 없음) · 'ask' 모름(고객에게 묻기).
 * ① 견적서 글자 ② ×1.1 계산 — 품목 금액 합계가 공급가액과 같으면 별도, 총액과 같고 총액이 공급가액×1.1(또는 세액×11)이면 포함, 총액이 합계×1.1 이면 별도.
 * @return array{mode:string, basis:string}
 */
function cmp_vat_decide(array $parsed): array
{
    $sum = 0.0;
    $priced = 0;
    foreach ($parsed['items'] as $it) {
        if ($it['price'] !== null) { $priced++; $sum += $it['price'] * ($it['qty'] ?? 1); }
    }
    if ($priced === 0) { return ['mode' => 'none', 'basis' => '']; }
    if ($parsed['vat'] === 'included') { return ['mode' => 'in', 'basis' => 'text']; }
    if ($parsed['vat'] === 'excluded') { return ['mode' => 'ex', 'basis' => 'text']; }
    [$supply, $tax, $grand] = [$parsed['supply'], $parsed['tax'], $parsed['grand']];
    if (cmp_near($supply, $sum)) { return ['mode' => 'ex', 'basis' => 'calc']; }
    if (cmp_near($grand, $sum)) {
        $grandHasVat = ($supply !== null && cmp_near($grand, $supply * 1.1)) || ($tax !== null && cmp_near($grand, $tax * 11.0));
        if ($grandHasVat) { return ['mode' => 'in', 'basis' => 'calc']; }
    }
    if (cmp_near($grand, $sum * 1.1)) { return ['mode' => 'ex', 'basis' => 'calc']; }
    return ['mode' => 'ask', 'basis' => ''];
}

/** 부가세 포함 단가 → 별도 단가 (순수 함수, 원 단위 반올림) */
function cmp_ex_vat(?int $price, string $mode): ?int
{
    return $price === null ? null : ($mode === 'in' ? (int) round($price / 1.1) : $price);
}

// ─────────────────────────────────────────────────────────── 같은 상품·대안

/**
 * 하중 등급(pedestrian·car·truck, 모르면 '') — AI 상담과 같은 판정(app/ai_tools.php ai_load_class_of):
 * 그레이팅 = 상품명(안전중하중·중하중·표기 없음), 뚜껑·덮개류 = 등록 규격의 '보도용'·'차도용'. 다른 품목은 '' (12-09 결정: 낮은 등급 대안은 그레이팅·덮개류만).
 */
function cmp_load_class(array $row): string
{
    return ai_load_class_of($row);
}

/** 뚜껑의 쓰임(우수·오수·전기·통신 등) — 낮은 등급 대안은 쓰임이 같은 것만 (순수 함수) */
function cmp_cover_use(string $spec): string
{
    return preg_match('/우수|오수|전기|통신|정화조|제수변|소화전|가스/u', $spec, $m) ? $m[0] : '';
}

/** 하중 등급만 다른 같은 계열 상품인지 (순수 함수) — 하중 표기 뺀 이름이 같고, 그레이팅은 폭·길이(앞 두 숫자), 뚜껑은 지름·폭(앞 숫자)과 쓰임이 같을 때 */
function cmp_same_family(array $a, array $b, array $aNums, array $bNums): bool
{
    if (cmp_base_key((string) $a['name']) !== cmp_base_key((string) $b['name'])) { return false; }
    if (str_contains((string) $a['name'], '그레이팅')) { return array_slice($aNums, 0, 2) === array_slice($bNums, 0, 2); }
    return $aNums && array_slice($aNums, 0, 1) === array_slice($bNums, 0, 1)
        && cmp_cover_use((string) ($a['spec'] ?? '')) === cmp_cover_use((string) ($b['spec'] ?? ''));
}

/** 하중 표기를 뺀 품명 비교 키 (순수 함수) — '안전중하중그레이팅 맨홀(집수정)용' = '그레이팅 맨홀(집수정)용' */
function cmp_base_key(string $name): string
{
    return quick_match_name_key((string) preg_replace('/안전\s*중하중|중하중/u', '', $name));
}

/** 상품 규격 숫자 (순수 함수) */
function cmp_spec_nums(array $row): array
{
    return quick_match_nums(quick_match_spec_text((string) ($row['spec'] ?? '')));
}

/**
 * 견적서 규격 숫자($a)와 상품 규격 숫자($b) 거리(상대 차이 합, 순수 함수) — 상품 쪽이 $a 개수만큼 숫자가 있으면 앞에서부터 그만큼만 비교
 * (상품 규격 끝의 '(7*4)' 같은 부속 숫자는 무시), 모자라면 null.
 */
function cmp_spec_distance(array $a, array $b): ?float
{
    if (!$a || count($b) < count($a)) { return null; }
    $b = array_slice($b, 0, count($a));
    $d = 0.0;
    foreach ($a as $i => $x) { $d += abs($x - $b[$i]) / max(1.0, max($x, $b[$i])); }
    return $d;
}

/** 화면에 보일 규격 글(+ 다른 업체면 업체명) (순수 함수) */
function cmp_spec_label(array $row, bool $withVendor): string
{
    $s = quick_match_spec_text((string) ($row['spec'] ?? ''));
    $v = trim(explode('|', (string) ($row['vendor_names'] ?? $row['brand'] ?? ''))[0]);
    return $withVendor && $v !== '' ? trim($s . ' (' . $v . ')') : $s;
}

/** 대안 1개 (순수 함수) */
function cmp_alt(array $row, string $kind, int $price, ?string $tip, bool $withVendor): array
{
    return [
        'product_id' => (int) $row['id'], 'name' => (string) $row['name'], 'spec' => cmp_spec_label($row, $withVendor),
        'price' => $price, 'kind' => $kind, 'tip' => $tip ?? '',
    ];
}

// ─────────────────────────────────────────────────────────── 판매 단위(12-10)

/**
 * 판매 단위 묶음 (순수 함수) — 세는 방법이 같은 단위끼리 묶는다: 'm2'(면적)·'m'(길이)·'ea'(낱개·한 조)·'roll'·'bag'·'pallet'·'kg'·'ton'·'m3'.
 * 빈 글자는 ''(모름), 모르는 단위는 그 글자 그대로(같은 글자끼리만 같다).
 */
function cmp_unit_class(string $unit): string
{
    $u = mb_strtolower((string) preg_replace('/[\s().]+/u', '', $unit));
    if ($u === '') { return ''; }
    foreach ([
        'm2'     => '/^(m2|m²|㎡|헤베|평방미터|제곱미터|sqm)$/u',
        'm3'     => '/^(m3|m³|㎥|루베|입방미터)$/u',
        'm'      => '/^(m|미터|메타|lm)$/u',
        'ea'     => '/^(개|ea|장|매|본|pcs|pc|대|틀|판|조|set|세트|조각|개소)$/u',
        'roll'   => '/^(롤|roll|r\/l)$/u',
        'bag'    => '/^(포|포대|bag|대포)$/u',
        'pallet' => '/^(파렛트|팔레트|파레트|plt|pallet)$/u',
        'kg'     => '/^(kg|킬로|킬로그램)$/u',
        'ton'    => '/^(ton|톤|t)$/u',
    ] as $cls => $re) {
        if (preg_match($re, $u)) { return $cls; }
    }
    return $u;
}

/** 우리 상품의 판매 단위 글(단위 칸, 없으면 규격 글의 '단위: …') (순수 함수) */
function cmp_row_unit(array $row): string
{
    $u = trim((string) ($row['unit'] ?? ''));
    return $u !== '' ? $u : parse_spec_field((string) ($row['spec'] ?? ''))['unit'];
}

/**
 * 기준 단위 묶음($ref)과 상품 단위가 같은지 (순수 함수) — true 같음 · false 다름(상품 단위를 모를 때도 — 확인 못 한 것은 같다고 보지 않는다) ·
 * null 기준 단위를 모름(견적서에서 단위를 못 읽음 — 확인할 수 없음).
 */
function cmp_unit_same(string $ref, array $row): ?bool
{
    if ($ref === '') { return null; }
    return cmp_unit_class(cmp_row_unit($row)) === $ref;
}

// ─────────────────────────────────────────────────────────── 판매 단위 맞추기(12-10 — 부가세처럼 견적서 쪽을 우리 기준으로 바꿔 비교)

/** 한 장 넓이를 가로×세로로 셀 수 있는 블록류(규격 = 가로×세로×두께) — 낱개 ↔ m² 를 바꿀 수 있는 품목 */
const CMP_FLAT_BLOCK_RE     = '/인터로킹|인조화강블[록럭]|블랜딩블[록럭]|점토블[록럭]|잔디블[록럭]|보도블[록럭]|소형고압블[록럭]|투수블[록럭]|점자|장애인사각블[록럭]|U-?블[록럭]/u';
const CMP_FLAT_BLOCK_NOT_RE = '/경계|옹벽|보강토|축조|호안|집게|몰드/u';

/**
 * 블록 한 장 넓이(m²) (순수 함수) — 블록류이고 규격이 가로·세로·두께 세 숫자로 읽힐 때만(가로·세로 50~1000mm). 아니면 null.
 * 묶음 치수(1200*900 같은 깔기 무늬 치수)나 모양이 다른 품목(옹벽·호안 블록 등)은 넓이를 짐작하지 않는다.
 */
function cmp_piece_area(array $row): ?float
{
    $t = (string) ($row['category_name'] ?? '') . ' ' . (string) ($row['name'] ?? '');
    if (preg_match(CMP_FLAT_BLOCK_RE, $t) !== 1 || preg_match(CMP_FLAT_BLOCK_NOT_RE, $t) === 1) { return null; }
    $th = cmp_block_thickness($row);
    if ($th === null) { return null; }
    $plan = cmp_block_plan($row, $th);
    if (count($plan) !== 2) { return null; }
    [$a, $b] = [(float) $plan[0], (float) $plan[1]];
    if ($a < 50 || $a > 1000 || $b < 50 || $b > 1000) { return null; }
    return $a * $b / 1000000;
}

/** 우리 상품 한 개 길이(m) (순수 함수) — 길이 칸(dim_l, mm)이 500~12000 일 때만. 블록류·모르는 값은 null */
function cmp_piece_length(array $row): ?float
{
    if (!is_numeric($row['dim_l'] ?? null)) { return null; }
    $t = (string) ($row['category_name'] ?? '') . ' ' . (string) ($row['name'] ?? '');
    if (preg_match(CMP_FLAT_BLOCK_RE, $t) === 1) { return null; }
    $l = (float) $row['dim_l'];
    $l = install_runs_unit_mm($l, (string) ($row['spec'] ?? ''));   // 995mm → 1m, '2M' 표기 1998mm → 2m(두 상담 수량 계산과 같게)
    return $l >= 500 && $l <= 12000 ? $l / 1000 : null;
}

/**
 * 견적서 규격에 적힌 한 개 길이(m) (순수 함수) — '6M'처럼 m 가 붙은 숫자, 없으면 우리 규격($rowNums)에 없는 1000~12000 숫자가 하나뿐일 때 그 값(mm).
 * 어느 숫자가 길이인지 하나로 정해지지 않으면 null(짐작하지 않는다).
 */
function cmp_quote_piece_length(string $spec, array $rowNums): ?float
{
    if (preg_match_all('/(\d+(?:\.\d+)?)\s*[mM](?![a-zA-Z0-9²㎡])/u', $spec, $m) === 1) {
        $v = (float) $m[1][0];
        return $v >= 0.5 && $v <= 12 ? $v : null;
    }
    $long = array_values(array_filter(quick_match_nums($spec),
        static fn(float $n): bool => $n >= 1000 && $n <= 12000 && !in_array($n, $rowNums, true)));
    return count($long) === 1 ? $long[0] / 1000 : null;
}

/**
 * 견적서 단위($from) → 상품 판매 단위($to) 배수 (순수 함수): 견적서 수량 × 배수 = 상품 단위 수량, 견적서 단가 ÷ 배수 = 상품 단위 단가.
 * 바꿀 수 있는 짝은 둘뿐이다 — 낱개 ↔ m²(블록 한 장 넓이), 낱개 ↔ m(한 개 길이). 넓이·길이는 낱개로 파는 쪽 규격에서 읽는다
 * (견적서가 낱개면 견적서 규격, 우리 상품이 낱개면 우리 규격). $sameProduct(같은 상품 줄)이면 견적서 규격에서 못 읽을 때 우리 규격으로 읽는다.
 * 못 바꾸면 null.
 */
function cmp_unit_factor(string $from, string $to, array $row, array $item, bool $sameProduct = false): ?float
{
    if ($from === '' || $to === '') { return null; }
    if ($from === $to) { return 1.0; }
    $quoteRow = ['name' => (string) ($item['name'] ?? ''), 'category_name' => (string) ($row['category_name'] ?? '') . ' ' . (string) ($row['name'] ?? ''), 'spec' => (string) ($item['spec'] ?? '')];
    if ($from === 'ea' && $to === 'm2') {
        return cmp_piece_area($quoteRow) ?? ($sameProduct ? cmp_piece_area($row) : null);
    }
    if ($from === 'm2' && $to === 'ea') {
        $a = cmp_piece_area($row);
        return $a === null ? null : 1 / $a;
    }
    if ($from === 'ea' && $to === 'm') {
        if (cmp_piece_area($quoteRow) !== null) { return null; }
        return cmp_quote_piece_length((string) ($item['spec'] ?? ''), cmp_spec_nums($row));
    }
    if ($from === 'm' && $to === 'ea') {
        $l = cmp_piece_length($row);
        return $l === null ? null : 1 / $l;
    }
    return null;
}

/**
 * 후보 상품($r)의 판매 단위에 맞춘 견적서 단가·수량 (순수 함수).
 * @return array{quote:?int, conv:?array{unit:string, theirs:?int, qty:?float}, f?:float}|null   f = 배수(바꿨을 때만)
 *   낱개로 바꾼 수량은 올림(소수로 살 수 없음), m²·m 는 소수 둘째 자리.
 *   conv = null 이면 단위가 같음(또는 견적서 단위를 모름 — 그대로), conv 가 있으면 그 단위로 바꾼 값, 결과 null = 단위가 다르고 바꿀 수 없음(비교하지 않는다)
 */
function cmp_quote_in_unit(array $item, ?int $quote, string $unitRef, array $r, bool $sameProduct = false): ?array
{
    if ($unitRef === '') { return ['quote' => $quote, 'conv' => null]; }
    $to = cmp_unit_class(cmp_row_unit($r));
    if ($to === $unitRef) { return ['quote' => $quote, 'conv' => null]; }
    $f = cmp_unit_factor($unitRef, $to, $r, $item, $sameProduct);
    if ($f === null || $f <= 0) { return null; }
    $qty = is_numeric($item['qty'] ?? null) ? round((float) $item['qty'] * $f, 2) : null;
    if ($qty !== null && $to === 'ea') { $qty = (float) ceil($qty - 0.005); }   // 낱개는 살 수 있는 수량으로 올림(3,813.88개 → 3,814개)
    $q   = $quote === null ? null : (int) round($quote / $f);
    return ['quote' => $q, 'conv' => ['unit' => unit_display_label(cmp_row_unit($r)), 'theirs' => $q, 'qty' => $qty], 'f' => $f];
}

// ─────────────────────────────────────────────────────────── 보도블록 두께·용도(12-10)

/** 포장 블록인지(분류 이름·품명) (순수 함수) — 두께가 얇은 대안을 찾는 품목 */
function cmp_is_paving(array $row): bool
{
    $t = (string) ($row['category_name'] ?? '') . ' ' . (string) ($row['name'] ?? '');
    return preg_match(CMP_PAVING_RE, $t) === 1 && preg_match(CMP_PAVING_NOT_RE, $t) !== 1;
}

/** 블록 두께(mm) (순수 함수) — 두께 칸(dim_t), 없으면 규격의 '60T', 그것도 없으면 숫자가 3개일 때 세 번째. 모르면 null */
function cmp_block_thickness(array $row): ?float
{
    if (is_numeric($row['dim_t'] ?? null) && (float) $row['dim_t'] > 0) { return (float) $row['dim_t']; }
    $s = quick_match_spec_text((string) ($row['spec'] ?? ''));
    if (preg_match('/(\d+(?:\.\d+)?)\s*[tT](?![a-zA-Z])/u', $s, $m)) { return (float) $m[1]; }
    $n = quick_match_nums($s);
    return count($n) === 3 ? (float) $n[2] : null;
}

/** 규격 숫자에서 두께를 뺀 가로세로 숫자들 (순수 함수) — '200*200*80T' → [200, 200], '멀티*150*80T' → [150] */
function cmp_block_plan(array $row, float $t): array
{
    $n = cmp_spec_nums($row);
    for ($i = count($n) - 1; $i >= 0; $i--) {
        if ((float) $n[$i] === $t) { array_splice($n, $i, 1); break; }
    }
    return $n;
}

/**
 * 상품에 적힌 용도 표기 (순수 함수) — 규격·옵션 글만 본다(상품 설명은 보지 않음: 판매처가 적은 표기가 아닌 글이 섞여 있음).
 * '차도용'·'(차도)'·'소형차로용'·'중형차로용' → use 'car', '보도용'·'(보도)'·'보행로용' 만 → 'pedestrian', 없으면 ''.
 * '보도블록'처럼 품목 이름의 '보도'는 용도 표기가 아니다. label = 적힌 표기(여러 개면 쉼표로).
 * @return array{use:string, label:string}
 */
function cmp_block_use(array $row): array
{
    $t = quick_match_spec_text((string) ($row['spec'] ?? '')) . ' ' . (string) ($row['spec_option'] ?? '');
    if (!preg_match_all('/중형차로용|소형차로용|보행로용|보행용|(?<![가-힣])(?:보도|차도)용?(?![가-힣])/u', $t, $m)) {
        return ['use' => '', 'label' => ''];
    }
    $labels = array_values(array_unique(array_map(
        static fn(string $w): string => in_array($w, ['보도', '차도'], true) ? $w . '용' : $w, $m[0])));
    $car = (bool) array_intersect($labels, ['차도용', '소형차로용', '중형차로용']);
    return ['use' => $car ? 'car' : 'pedestrian', 'label' => implode(', ', $labels)];
}

/**
 * 사용 장소별로 이 블록을 담아도 되는지 (순수 함수) — 'ok' 맞음 · 'no' 표기 용도와 다름 · 'unknown' 확인되지 않음.
 * 보행자 통행 구역: 용도 표기가 있거나 두께 60mm 이상. 승용차 통행 구역: 차량 용도 표기가 있을 때만(두께만으로 정하지 않는다).
 * 화물차·중장비 통행 구역: 허용 하중을 확인한 상품만 — 지금은 그런 정보가 없어 항상 확인되지 않음(보도용 표기는 'no').
 * @return array{pedestrian:string, car:string, truck:string}
 */
function cmp_block_place(string $use, ?float $t): array
{
    return [
        'pedestrian' => $use !== '' || ($t !== null && $t >= 60) ? 'ok' : 'unknown',
        'car'        => $use === 'car' ? 'ok' : ($use === 'pedestrian' ? 'no' : 'unknown'),
        'truck'      => $use === 'pedestrian' ? 'no' : 'unknown',
    ];
}

/** 용도(보도·차도)·투수 표기가 서로 다른지 (순수 함수) — 둘 다 적혀 있고 값이 다를 때만 true. 다르면 규격 숫자가 같아도 '동일 규격' 대안이 아니다 */
function cmp_tag_conflict(array $a, array $b): bool
{
    $tags = static fn(array $r): array => quick_match_tags((string) ($r['name'] ?? '') . ' ' . quick_match_spec_text((string) ($r['spec'] ?? '')) . ' ' . (string) ($r['spec_option'] ?? ''));
    $ta = $tags($a);
    $tb = $tags($b);
    foreach (['place', 'perm'] as $g) {
        if (isset($ta[$g], $tb[$g]) && $ta[$g] !== $tb[$g]) { return true; }
    }
    return false;
}

/** 투수·불투수 표기 (순수 함수) — 하나만 적혀 있을 때 그 값, 없거나 둘 다면 '' */
function cmp_block_perm(array $row): string
{
    return quick_match_tags((string) ($row['name'] ?? '') . ' ' . quick_match_spec_text((string) ($row['spec'] ?? '')) . ' ' . (string) ($row['spec_option'] ?? ''))['perm'] ?? '';
}

/**
 * 두께가 얇은 블록 대안 (순수 함수, 12-10 결정): $want(견적서 줄 또는 같은 우리 상품)보다 얇고, 포장 블록·가로세로·투수/불투수가 같고,
 * 판매 단위가 같거나 맞출 수 있고($unitRef·$item — cmp_quote_in_unit), 그 단위의 견적서 단가보다 싼 것. 두꺼운 것부터(한 단계 얇은 것 먼저) $max 개.
 * 대안마다 thin = 두께 차이(mm)·용도 표기·사용 장소별 판정·안내 줄.
 */
/** 두께 차이가 이만큼 이하면 같은 두께로 본다(mm — 점토블럭 75T·76T, 12-11 마스터님) */
const CMP_SAME_THICK_MM = 1.0;

/** 포장 블록 두 상품이 같은 크기인지 (순수 함수) — 가로세로가 같고 두께 차이가 CMP_SAME_THICK_MM 이하 */
function cmp_same_block_size(array $a, array $b): bool
{
    if (!cmp_is_paving($a) || !cmp_is_paving($b)) { return false; }
    $ta = cmp_block_thickness($a);
    $tb = cmp_block_thickness($b);
    if ($ta === null || $tb === null || abs($ta - $tb) > CMP_SAME_THICK_MM) { return false; }
    $pa = cmp_block_plan($a, $ta);
    $pb = cmp_block_plan($b, $tb);
    return count($pa) >= 2 && count($pb) >= 2 && array_slice($pa, 0, 2) === array_slice($pb, 0, 2);
}

function cmp_alts_thin(array $want, array $cands, ?int $quote, string $unitRef, callable $priceOf, int $max = 3, ?array $item = null): array
{
    if ($quote === null || $unitRef === '' || !cmp_is_paving($want)) { return []; }
    $wt = cmp_block_thickness($want);
    if ($wt === null) { return []; }
    $plan = cmp_block_plan($want, $wt);
    $perm = cmp_block_perm($want);
    $words = quick_match_spec_words(quick_match_spec_text((string) ($want['spec'] ?? '')));
    if (!$plan) { return []; }
    $out = [];
    foreach ($cands as $r) {
        if (!cmp_is_paving($r)) { continue; }
        $qu = $item !== null ? cmp_quote_in_unit($item, $quote, $unitRef, $r) : (cmp_unit_same($unitRef, $r) === true ? ['quote' => $quote, 'conv' => null] : null);
        if ($qu === null) { continue; }
        if (isset($want['category_id'], $r['category_id']) && (int) $want['category_id'] !== (int) $r['category_id']) { continue; }
        $t = cmp_block_thickness($r);
        if ($t === null || $wt - $t <= CMP_SAME_THICK_MM || cmp_block_plan($r, $t) !== $plan) { continue; }   // 1mm 차이(75T·76T)는 같은 두께
        $rp = cmp_block_perm($r);
        if ($perm !== '' && $rp !== '' && $rp !== $perm) { continue; }
        $p = $priceOf($r);
        if ($p <= 0 || $p >= $qu['quote']) { continue; }
        $use = cmp_block_use($r);
        $mm  = $wt - $t;
        $mmText = rtrim(rtrim(number_format($mm, 1, '.', ''), '0'), '.');
        $same = 0;
        $specLow = mb_strtolower(quick_match_spec_text((string) ($r['spec'] ?? '')));
        foreach ($words as $w) { if (str_contains($specLow, $w)) { $same++; } }
        $out[] = ['k' => [-$t, -$same, $p], 'a' => cmp_alt($r, 'thin', $p, CMP_TIP_THIN, true) + ['thin' => [
            'mm'    => $mm,
            'label' => $use['label'],
            'place' => cmp_block_place($use['use'], $t),
            'notes' => [
                "견적서 상품보다 두께가 {$mmText}mm 얇습니다.",
                $use['label'] !== '' ? $use['label'] . ' 상품입니다.' : '사용 장소에 적합한지 별도 확인이 필요합니다.',
            ],
        ]] + ($qu['conv'] ? ['conv' => $qu['conv']] : [])];
    }
    usort($out, static fn($x, $y) => $x['k'] <=> $y['k']);
    return array_column(array_slice($out, 0, $max), 'a');
}

/**
 * 같은 제품이 있는 줄의 대안 (순수 함수): 견적서 단가($quote)보다 싼 것만, 같은 규격 다른 업체 → 하중 등급 낮음(그레이팅·덮개류만) → 두께가 얇은 블록.
 * 판매 단위($unitRef — 견적서 단위, 못 읽었으면 같은 우리 상품의 단위)가 다른 상품은 견적서 단가·수량을 그 단위로 맞춰 비교하고(conv), 맞출 수 없으면 뺀다.
 * @param array $cands 후보 상품 행(같은 품명 계열), $priceOf 행 → 우리 단가
 */
function cmp_alts_matched(array $item, array $mine, array $cands, ?int $quote, callable $priceOf, ?string $unitRef = null): array
{
    if ($quote === null) { return []; }
    $unitRef ??= cmp_unit_class((string) ($item['unit'] ?? ''));
    if ($unitRef === '') { $unitRef = cmp_unit_class(cmp_row_unit($mine)); }
    $same = [];
    $lower = [];
    $myNums  = cmp_spec_nums($mine);
    $myClass = cmp_load_class($mine);
    foreach ($cands as $r) {
        if ((int) $r['id'] === (int) $mine['id']) { continue; }
        $qu = cmp_quote_in_unit($item, $quote, $unitRef, $r);
        if ($qu === null) { continue; }   // 단위가 다르고 맞출 수 없는 상품
        $conv = $qu['conv'] ? ['conv' => $qu['conv']] : [];
        $p = $priceOf($r);
        if ($p <= 0 || $p >= $qu['quote']) { continue; }
        $nums = cmp_spec_nums($r);
        $cls  = cmp_load_class($r);
        $sameBlock = cmp_same_block_size($mine, $r) && isset($mine['category_id'], $r['category_id']) && (int) $mine['category_id'] === (int) $r['category_id'];   // 같은 분류·같은 크기 포장 블록(75T·76T, 업체마다 다른 이름)
        if (($nums === $myNums || $sameBlock) && $cls === $myClass && ($sameBlock || quick_match_name_key((string) $r['name']) === quick_match_name_key((string) $mine['name']))
            && cmp_cover_use((string) ($r['spec'] ?? '')) === cmp_cover_use((string) ($mine['spec'] ?? '')) && !cmp_tag_conflict($mine, $r)) {
            $same[] = cmp_alt($r, 'same', $p, null, true) + $conv;
            continue;
        }
        if ($myClass !== '' && $cls !== '' && AI_LOAD_RANK[$cls] < AI_LOAD_RANK[$myClass] && cmp_same_family($mine, $r, $myNums, $nums)) {
            $lower[] = cmp_alt($r, 'grade', $p, CMP_TIP[$cls] ?? null, false) + $conv + ['rank' => AI_LOAD_RANK[$cls]];
        }
    }
    usort($same, static fn($a, $b) => $a['price'] <=> $b['price']);
    usort($lower, static fn($a, $b) => [-$a['rank'], $a['price']] <=> [-$b['rank'], $b['price']]);   // 한 단계 낮은 등급 먼저
    return array_merge($same, array_map(static function (array $a): array { unset($a['rank']); return $a; }, $lower),
        cmp_alts_thin($mine, $cands, $quote, $unitRef, $priceOf, 3, $item));
}

/**
 * 같은 제품이 없는 줄의 대안 (순수 함수, 12-09 결정): 싼 것으로 거르지 않는다 — 가장 가까운 규격(같은 등급, 2개까지) → 하중 등급 높음 → 낮음(그레이팅·덮개류만).
 * 12-10: 판매 단위가 견적서와 다른 상품은 견적서 단가·수량을 그 단위로 맞춰 비교하고(conv), 맞출 수 없으면 뺀다(견적서 단위를 못 읽었으면 가격 차이를 보여 주지 않는다 — cmp=false).
 * 포장 블록은 견적서보다 얇은 것을 '가장 가까운 규격'으로 보여 주지 않고, 조건(cmp_alts_thin)에 맞는 것만 '두께가 얇은 상품'으로 따로 보여 준다.
 */
function cmp_alts_missing(array $item, array $cands, callable $priceOf, ?int $quote = null): array
{
    $want = quick_match_nums($item['spec']);
    if (!$want) { return []; }
    $unitRef   = cmp_unit_class((string) ($item['unit'] ?? ''));
    $wantClass = cmp_load_class(['name' => $item['name'], 'spec' => $item['spec']]);
    $wantRow   = ['name' => $item['name'], 'spec' => $item['spec']];
    $wantThick = cmp_is_paving($wantRow) ? cmp_block_thickness($wantRow) : null;
    $near = $up = $low = [];
    $family = [];
    foreach ($cands as $r) {
        if (quick_match_name_score($item['name'], (string) $r['name']) < 1 && cmp_base_key($item['name']) !== cmp_base_key((string) $r['name'])) { continue; }
        $family[] = $r;
        $qu = cmp_quote_in_unit($item, $quote, $unitRef, $r);
        if ($qu === null) { continue; }   // 단위가 다르고 맞출 수 없는 상품
        $conv = $qu['conv'] ? ['conv' => $qu['conv']] : [];
        $p = $priceOf($r);
        if ($p <= 0) { continue; }
        $nums = cmp_spec_nums($r);
        $dist = cmp_spec_distance($want, $nums);
        if ($dist === null) { continue; }
        if ($wantThick !== null && cmp_is_paving($r)) {
            $t = cmp_block_thickness($r);
            if ($t === null || $t < $wantThick) { continue; }   // 얇은 블록은 아래 cmp_alts_thin 에서만
        }
        $cls = cmp_load_class($r);
        if ($wantClass === '' || $cls === '' || $cls === $wantClass) {
            $near[] = ['d' => $dist, 'a' => cmp_alt($r, 'near', $p, null, false) + $conv];
        } elseif (cmp_same_family($wantRow, $r, $want, $nums)) {
            if (AI_LOAD_RANK[$cls] > AI_LOAD_RANK[$wantClass]) { $up[] = ['d' => [AI_LOAD_RANK[$cls], $dist], 'a' => cmp_alt($r, 'up', $p, null, false) + $conv]; }
            else { $low[] = ['d' => [-AI_LOAD_RANK[$cls], $dist], 'a' => cmp_alt($r, 'grade', $p, CMP_TIP[$cls] ?? null, false) + $conv]; }
        }
    }
    $sort = static function (array $l, int $max): array {
        usort($l, static fn($x, $y) => [$x['d'], $x['a']['price']] <=> [$y['d'], $y['a']['price']]);
        return array_column(array_slice($l, 0, $max), 'a');
    };
    $alts = array_merge($sort($near, 2), $sort($up, 1), $sort($low, 1));
    if ($unitRef === '') { $alts = array_map(static fn(array $a): array => $a + ['cmp' => false], $alts); }
    return array_merge($alts, cmp_alts_thin($wantRow, $family, $quote, $unitRef, $priceOf, 2, $item));
}

/**
 * 비교 결과 만들기 (순수 함수 — 찾기·가격은 넣어 주는 함수로, 시험에서 바꿔 넣는다).
 * @param callable(string,string):?array $find   품명·규격 → 같은 상품 행
 * @param callable(string,string):array   $cands  품명·규격 → 같은 품명 계열 후보 행들
 * @param callable(array):int             $priceOf 상품 행 → 우리 단가(회원 등급별)
 * 판매 단위(12-10): 견적서 단위와 다른 상품이 잡히면 같은 품명·규격의 단위가 같은 상품으로 바꾸고, 없으면 견적서 단가·수량을 우리 판매 단위로 맞춰 비교한다
 * (낱개 ↔ m²·m — cmp_quote_in_unit, 줄의 qty·unit·theirs 가 맞춘 값이고 quote_orig 에 견적서 원래 값). 맞출 수 없을 때만 가격을 비교하지 않는다(unit_diff — 합계에서도 뺌).
 */
function cmp_build(array $parsed, string $vatMode, string $tier, callable $find, callable $cands, callable $priceOf): array
{
    $rows = [];
    $miss = [];
    $their = 0;
    $our = 0;
    $noPrice = 0;
    $unitDiff = 0;
    $unitConv = 0;
    foreach ($parsed['items'] as $it) {
        $q = cmp_ex_vat($it['price'], $vatMode);
        $qty = $it['qty'];
        $base = ['name' => $it['name'], 'spec' => $it['spec'], 'qty' => $qty, 'unit' => $it['unit'] !== '' ? $it['unit'] : '개', 'theirs' => $q];
        // 점검 화면용(12-09): 바로잡기 전 읽은 글, 애매하게 읽은 줄
        if (($it['read'] ?? '') !== '') { $base['read'] = $it['read']; }
        if ($it['unclear']) { $base['unclear'] = true; }
        $row = $it['unclear'] ? null : $find($it['name'], $it['spec']);
        $list = $cands($it['name'], $it['spec']);
        $unitRef = cmp_unit_class((string) $it['unit']);
        if ($row && cmp_unit_same($unitRef, $row) === false) {
            $sameUnit = quick_match_pick($it['name'], $it['spec'], array_values(array_filter($list, static fn(array $r): bool => cmp_unit_same($unitRef, $r) === true)));
            if ($sameUnit) { $row = $sameUnit; }
        }
        if (!$row) {
            $miss[] = $base + ['alts' => cmp_alts_missing($it, $list, $priceOf, $q)];
            continue;
        }
        $ours = $priceOf($row);
        $diffUnit = cmp_unit_same($unitRef, $row) === false;
        // 단위가 다른 상품뿐이면 견적서 단가·수량을 우리 판매 단위로 맞춘다(12-10 마스터님 — 부가세처럼). 맞출 수 없을 때만 비교에서 뺀다
        $qu = $diffUnit ? cmp_quote_in_unit($it, $q, $unitRef, $row, true) : null;
        if ($qu && $qu['conv']) {
            $base = ['qty' => $qu['conv']['qty'], 'unit' => $qu['conv']['unit'], 'theirs' => $qu['quote'],
                'quote_orig' => ['unit' => unit_display_label($base['unit']), 'qty' => $qty, 'theirs' => $q]] + $base;   // quote_orig = 견적서에 적힌 원래 단위·수량·단가
            $diffUnit = false;
            $unitConv++;
        }
        $rows[] = $base + ($diffUnit ? ['unit_diff' => true, 'our_unit' => unit_display_label(cmp_row_unit($row))] : [])
            + ['product_id' => (int) $row['id'], 'ours' => $ours,
            'score' => quick_match_name_score($it['name'], (string) $row['name']),   // 3 = 이름 같음, 그 밖 = 비슷한 이름으로 찾음(점검 화면)
            'our_name' => (string) $row['name'], 'our_spec' => quick_match_spec_text((string) ($row['spec'] ?? '')),
            'alts' => cmp_alts_matched($it, $row, $list, $q, $priceOf)];   // 대안은 견적서 원래 단위에서 상품마다 따로 맞춤(conv)
        if ($diffUnit) { $unitDiff++; continue; }
        if ($q === null || $ours <= 0) { $noPrice++; continue; }
        // 견적서 금액은 적힌 단가 × 적힌 수량 그대로, 우리 금액은 우리 단가 × 맞춘 수량
        $their += (int) round($q * ($qty ?? 1.0));
        $our   += (int) round($ours * ($base['qty'] ?? ($qu['f'] ?? 1.0)));
    }
    $gap = $our - $their;
    return [
        'type'   => 'compare_quote',
        'tier'   => $tier,
        'vat'    => $vatMode,
        'rows'   => $rows,
        'miss'   => $miss,
        'totals' => ['their' => $their, 'our' => $our, 'gap' => $gap, 'pct' => $their > 0 ? round(abs($gap) / $their * 100, 1) : 0.0],
        'no_price' => $noPrice,
        'unit_diff' => $unitDiff,
        'unit_conv' => $unitConv,
        'more'   => (bool) ($parsed['more'] ?? false),
    ];
}

/** 견적서 단위 표기 맞추기 (순수 함수): m2·M2·㎡ → m², m3·㎥ → m³ (마스터님 12-10 — 사이트 상품 단위와 같게) */
function cmp_unit_text(string $u): string
{
    $u = trim($u);
    $u = (string) preg_replace('/^(?:[mM]\^?2|㎡)$/u', 'm²', $u);
    return (string) preg_replace('/^(?:[mM]\^?3|㎥)$/u', 'm³', $u);
}

/** 위 결과 → 표 위 안내 글 (순수 함수 — 문장 = 톤 가이드 5-2, 마스터님 12-17. N = 읽은 품목, M = 일치한 품목) */
function cmp_summary(array $r, string $vatBasis): string
{
    $m    = count($r['rows']);
    $read = $m + count($r['miss']);
    $noPrice = (int) ($r['no_price'] ?? 0);
    $unitDiff = (int) ($r['unit_diff'] ?? 0);
    if ($m === 0) {   // 일치 상품 없음
        $s = "견적서에서 확인한 {$read}개 품목과 일치하는 상품이 없습니다.";
    } elseif ($noPrice >= $m) {   // 일치하나 견적서 단가가 하나도 없어 금액 비교 불가
        $s = '일치하는 상품은 있으나 가격 정보가 없어 금액 비교가 어렵습니다. 견적서에 상품별 단가를 기재한 후 다시 첨부해 주세요.';
        $noPrice = 0;   // 같은 말을 꼬리에 다시 쓰지 않음
    } elseif (!$r['miss']) {   // 전체 일치(회원 등급 이름은 쓰지 않음 — 마스터님 12-10)
        $s = "견적서의 {$read}개 품목과 일치하는 상품을 모두 찾아 금액을 비교했습니다.";
    } else {   // 일부 일치
        $s = "견적서에서 확인한 {$read}개 품목 중 {$m}개 품목과 일치하는 상품을 찾아 금액을 비교했습니다.";
    }
    if ($r['miss'] && $m > 0) { $s .= ' 일치하는 상품이 없는 ' . count($r['miss']) . '개 품목은 금액 비교에서 제외했습니다.'; }
    if ($noPrice) { $s .= " 견적서에 단가가 기재되지 않은 {$noPrice}개 품목은 구매 단가만 표시하고 금액 비교에서 제외했습니다."; }
    // 판매 단위를 바꿔 비교한 품목(unit_conv)은 안내 글에 쓰지 않는다(12-11 마스터님)
    if ($unitDiff) { $s .= " 판매 단위가 달라 직접 비교할 수 없는 {$unitDiff}개 품목은 금액 비교에서 제외했습니다."; }
    if ($m > 0) {
        if ($r['vat'] === 'in') {
            $s .= $vatBasis === 'answer' ? ' 말씀하신 대로 부가세를 제외한 금액으로 비교했습니다.'
                : ' 견적서에 부가세 포함 금액으로 표기되어 있어 부가세를 제외한 금액으로 비교했습니다.';
        } elseif ($vatBasis === 'answer') {
            $s .= ' 부가세를 제외한 금액을 기준으로 비교했습니다.';
        }
    }
    if ($r['more']) { $s .= ' 사진 한 장당 최대 ' . CMP_MAX_ITEMS . '개 품목까지 확인할 수 있습니다. 나머지 품목은 나누어 촬영한 후 다시 첨부해 주세요.'; }
    return $s;
}

/** 품목 → 대화에 남길 '나' 글(개인정보 없음) (순수 함수) */
function cmp_user_text(array $parsed): string
{
    $lines = [];
    foreach ($parsed['items'] as $i => $it) {
        $lines[] = ($i + 1) . ') ' . quick_photo_item_line($it + ['qty' => $it['qty']]);
    }
    return CMP_PREFIX . "\n" . implode("\n", $lines);
}

// ─────────────────────────────────────────────────────────── DB 연결(운영 함수)

/**
 * 판매 중 상품 중 품명 계열이 같은 후보(60개씩) — 대안 찾기용. 같은 이름 상품이 많아(그레이팅 1,400여 개) 규격 앞 두 숫자(폭×길이)로 먼저 좁히고,
 * 없으면 첫 숫자, 그래도 없으면 이름만으로 찾는다.
 */
function cmp_find_candidates(string $name, string $spec): array
{
    $q = trim((string) preg_replace('/\d+(?:\.\d+)?|안전\s*중하중|중하중/u', ' ', $name));
    if (mb_strlen($q) < 2) { return []; }
    $nums = quick_match_nums($spec);
    $tries = $nums ? [array_slice($nums, 0, 2), array_slice($nums, 0, 1), []] : [[]];
    foreach ($tries as $part) {
        $total = null;
        $rows = $part
            ? search_products($q, 60, 0, $total, ' AND p.spec REGEXP :cmp_spec', [':cmp_spec' => quick_match_spec_regexp($part)])
            : search_products($q, 60, 0, $total);
        if ($rows) { return $rows; }
    }
    return [];
}

/** 상품 행 → 지금 회원 등급의 단가(개인·기업, app/pricing.php 그대로 — 읽기만) */
function cmp_price_of(array $row): int
{
    return effective_unit_price($row);
}
