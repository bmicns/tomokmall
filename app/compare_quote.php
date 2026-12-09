<?php
declare(strict_types=1);
/**
 * 비교견적 (app/compare_quote.php) — AI 빠른 상담 창 '비교견적 해보기'(마스터님 결정 2026-12-07~09, 시안 'CompareQuoteAfter')
 *
 * 흐름: 다른 업체 견적서 사진 → CLOVA OCR(General, 표 추출) → gpt-4o-mini 1회로 품목·규격·수량·단가·부가세 표기·합계를 JSON 으로
 *       → 부가세 기준 맞추기(우리 가격 = 부가세 별도) → 같은 상품 찾기(app/quick_match.php) → 회원가(개인·기업)로 비교 + 대안.
 * 부가세(12-09 결정): ① 견적서 글자(부가세 포함/별도) ② 없으면 ×1.1 계산(품목 합계 ↔ 공급가액·합계) ③ 그래도 모르면 고객에게 묻는다.
 * 대안(12-08·09 결정):
 *   - 같은 제품이 있는 줄: 견적서 단가보다 싼 것만 — 같은 규격 다른 업체(먼저) → 하중 등급 낮음(나중, 그레이팅·덮개류만 — 등급을 확실히 아는 품목).
 *   - 같은 제품이 없는 줄: 싼 것으로 거르지 않고 유사 제품 규칙 — 가장 가까운 규격 → 하중 등급 높음 → 낮음(그레이팅·덮개류만). 합계에는 넣지 않는다.
 *   - 하중 등급 낮은 대안에는 등급별 사용 장소 문구(화면 ⓘ·담기 확인 창).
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

/** OCR 글·표 → gpt-4o-mini 1회 → 품목 JSON 글. 실패 시 null + $fail */
function cmp_llm_items(array $ocr, ?array &$fail = null): ?string
{
    global $config;
    $apiKey = $config['openai']['api_key'] ?? '';
    $url    = $config['openai']['chat_url'] ?? 'https://api.openai.com/v1/chat/completions';
    $fail   = null;
    if ($apiKey === '') { $fail = ['no_key', 'config openai.api_key 비어 있음', []]; return null; }
    $src = "[OCR 글]\n" . mb_substr($ocr['text'], 0, 6000) . ($ocr['tables'] ? "\n\n[표]\n" . mb_substr(implode("\n\n", $ocr['tables']), 0, 6000) : '');
    $body = json_encode([
        'model'           => 'gpt-4o-mini',
        'response_format' => ['type' => 'json_object'],
        'temperature'     => 0,
        'max_tokens'      => 1500,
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
            'unit'    => mb_substr(quick_photo_scrub((string) ($it['unit'] ?? '')), 0, 8),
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

/**
 * 같은 제품이 있는 줄의 대안 (순수 함수): 견적서 단가($quote)보다 싼 것만, 같은 규격 다른 업체 → 하중 등급 낮음(그레이팅·덮개류만).
 * @param array $cands 후보 상품 행(같은 품명 계열), $priceOf 행 → 우리 단가
 */
function cmp_alts_matched(array $item, array $mine, array $cands, ?int $quote, callable $priceOf): array
{
    if ($quote === null) { return []; }
    $same = [];
    $lower = [];
    $myNums  = cmp_spec_nums($mine);
    $myClass = cmp_load_class($mine);
    foreach ($cands as $r) {
        if ((int) $r['id'] === (int) $mine['id']) { continue; }
        $p = $priceOf($r);
        if ($p <= 0 || $p >= $quote) { continue; }
        $nums = cmp_spec_nums($r);
        $cls  = cmp_load_class($r);
        if ($nums === $myNums && $cls === $myClass && quick_match_name_key((string) $r['name']) === quick_match_name_key((string) $mine['name'])
            && cmp_cover_use((string) ($r['spec'] ?? '')) === cmp_cover_use((string) ($mine['spec'] ?? ''))) {
            $same[] = cmp_alt($r, 'same', $p, null, true);
            continue;
        }
        if ($myClass !== '' && $cls !== '' && AI_LOAD_RANK[$cls] < AI_LOAD_RANK[$myClass] && cmp_same_family($mine, $r, $myNums, $nums)) {
            $lower[] = cmp_alt($r, 'grade', $p, CMP_TIP[$cls] ?? null, false) + ['rank' => AI_LOAD_RANK[$cls]];
        }
    }
    usort($same, static fn($a, $b) => $a['price'] <=> $b['price']);
    usort($lower, static fn($a, $b) => [-$a['rank'], $a['price']] <=> [-$b['rank'], $b['price']]);   // 한 단계 낮은 등급 먼저
    return array_merge($same, array_map(static function (array $a): array { unset($a['rank']); return $a; }, $lower));
}

/**
 * 같은 제품이 없는 줄의 대안 (순수 함수, 12-09 결정): 싼 것으로 거르지 않는다 — 가장 가까운 규격(같은 등급, 2개까지) → 하중 등급 높음 → 낮음(그레이팅·덮개류만).
 */
function cmp_alts_missing(array $item, array $cands, callable $priceOf): array
{
    $want = quick_match_nums($item['spec']);
    if (!$want) { return []; }
    $wantClass = cmp_load_class(['name' => $item['name'], 'spec' => $item['spec']]);
    $wantRow   = ['name' => $item['name'], 'spec' => $item['spec']];
    $near = $up = $low = [];
    foreach ($cands as $r) {
        if (quick_match_name_score($item['name'], (string) $r['name']) < 1 && cmp_base_key($item['name']) !== cmp_base_key((string) $r['name'])) { continue; }
        $p = $priceOf($r);
        if ($p <= 0) { continue; }
        $nums = cmp_spec_nums($r);
        $dist = cmp_spec_distance($want, $nums);
        if ($dist === null) { continue; }
        $cls = cmp_load_class($r);
        if ($wantClass === '' || $cls === '' || $cls === $wantClass) {
            $near[] = ['d' => $dist, 'a' => cmp_alt($r, 'near', $p, null, false)];
        } elseif (cmp_same_family($wantRow, $r, $want, $nums)) {
            if (AI_LOAD_RANK[$cls] > AI_LOAD_RANK[$wantClass]) { $up[] = ['d' => [AI_LOAD_RANK[$cls], $dist], 'a' => cmp_alt($r, 'up', $p, null, false)]; }
            else { $low[] = ['d' => [-AI_LOAD_RANK[$cls], $dist], 'a' => cmp_alt($r, 'grade', $p, CMP_TIP[$cls] ?? null, false)]; }
        }
    }
    $sort = static function (array $l, int $max): array {
        usort($l, static fn($x, $y) => [$x['d'], $x['a']['price']] <=> [$y['d'], $y['a']['price']]);
        return array_column(array_slice($l, 0, $max), 'a');
    };
    return array_merge($sort($near, 2), $sort($up, 1), $sort($low, 1));
}

/**
 * 비교 결과 만들기 (순수 함수 — 찾기·가격은 넣어 주는 함수로, 시험에서 바꿔 넣는다).
 * @param callable(string,string):?array $find   품명·규격 → 같은 상품 행
 * @param callable(string,string):array   $cands  품명·규격 → 같은 품명 계열 후보 행들
 * @param callable(array):int             $priceOf 상품 행 → 우리 단가(회원 등급별)
 */
function cmp_build(array $parsed, string $vatMode, string $tier, callable $find, callable $cands, callable $priceOf): array
{
    $rows = [];
    $miss = [];
    $their = 0;
    $our = 0;
    $noPrice = 0;
    foreach ($parsed['items'] as $it) {
        $q = cmp_ex_vat($it['price'], $vatMode);
        $qty = $it['qty'];
        $base = ['name' => $it['name'], 'spec' => $it['spec'], 'qty' => $qty, 'unit' => $it['unit'] !== '' ? $it['unit'] : '개', 'theirs' => $q];
        // 점검 화면용(12-09): 바로잡기 전 읽은 글, 애매하게 읽은 줄
        if (($it['read'] ?? '') !== '') { $base['read'] = $it['read']; }
        if ($it['unclear']) { $base['unclear'] = true; }
        $row = $it['unclear'] ? null : $find($it['name'], $it['spec']);
        $list = $cands($it['name'], $it['spec']);
        if (!$row) {
            $miss[] = $base + ['alts' => cmp_alts_missing($it, $list, $priceOf)];
            continue;
        }
        $ours = $priceOf($row);
        $rows[] = $base + ['product_id' => (int) $row['id'], 'ours' => $ours,
            'score' => quick_match_name_score($it['name'], (string) $row['name']),   // 3 = 이름 같음, 그 밖 = 비슷한 이름으로 찾음(점검 화면)
            'our_name' => (string) $row['name'], 'our_spec' => quick_match_spec_text((string) ($row['spec'] ?? '')),
            'alts' => cmp_alts_matched($it, $row, $list, $q, $priceOf)];
        if ($q === null || $ours <= 0) { $noPrice++; continue; }
        $n = $qty ?? 1.0;
        $their += (int) round($q * $n);
        $our   += (int) round($ours * $n);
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
        'more'   => (bool) ($parsed['more'] ?? false),
    ];
}

/** 위 결과 → 표 위 안내 글 (순수 함수, 시안 문장) */
function cmp_summary(array $r, string $vatBasis): string
{
    $read = count($r['rows']) + count($r['miss']);
    $s = "견적서에서 품목 {$read}개를 읽어 같은 제품 " . count($r['rows']) . '개를 찾았습니다. '
        . ($r['tier'] === 'corporate' ? '기업회원가' : '개인회원가') . '로 비교했습니다.';
    if ($r['miss']) { $s .= ' 일치하는 상품이 없는 ' . count($r['miss']) . '개 품목은 금액 비교에서 제외했습니다.'; }
    if ($r['no_price']) { $s .= ' 견적서에 단가가 없는 ' . $r['no_price'] . '개 품목은 토목몰 단가만 표시했고 상품 금액에서 뺐습니다.'; }
    if ($r['vat'] === 'in') {
        $s .= $vatBasis === 'answer' ? ' 부가세 포함 금액이라고 하셔서 부가세를 뺀 금액으로 바꿔 비교했습니다.'
            : ' 견적서 단가가 부가세 포함 금액으로 확인되어 부가세를 뺀 금액으로 바꿔 비교했습니다.';
    } elseif ($vatBasis === 'answer') {
        $s .= ' 부가세 별도 금액으로 비교했습니다.';
    }
    if ($r['more']) { $s .= ' 사진 한 장에 품목 ' . CMP_MAX_ITEMS . '개까지 읽어요. 나머지 품목은 나눠 찍어 다시 올려 주세요.'; }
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

// ─────────────────────────────────────────────────────────── 점검(12-09 마스터님 — 잘못 읽은·잘못 찾은 줄 모으기)

/**
 * 비교견적 기록(chat_logs 의 compare_quote 이벤트) → 점검 화면 묶음 (순수 함수).
 * 못 찾은 줄 = 품명(띄어쓰기·괄호 무시)마다, 비슷한 이름으로 찾은 줄 = (견적서 품명 → 찾은 상품)마다, 바로잡은 표기 = 원래 글마다 센다.
 * 이전 기록(score·read 칸 없음)은 품명 점수를 다시 계산한다.
 * @param list<array{at:string, ev:array}> $logs  최근 것부터
 * @return array{sheets:int, lines:int, found:int, exact:int, similar:list<array>, missing:list<array>, fixed:list<array>, unclear:int}
 */
function cmp_review(array $logs): array
{
    $out = ['sheets' => 0, 'lines' => 0, 'found' => 0, 'exact' => 0, 'similar' => [], 'missing' => [], 'fixed' => [], 'unclear' => 0];
    $add = static function (array &$bucket, string $key, array $base, string $at, string $example): void {
        if (!isset($bucket[$key])) { $bucket[$key] = $base + ['count' => 0, 'last' => $at, 'examples' => []]; }
        $bucket[$key]['count']++;
        if ($example !== '' && count($bucket[$key]['examples']) < 3 && !in_array($example, $bucket[$key]['examples'], true)) {
            $bucket[$key]['examples'][] = $example;
        }
    };
    $sim = $miss = $fix = [];
    foreach ($logs as $log) {
        $ev = $log['ev'];
        $at = (string) $log['at'];
        if (($ev['type'] ?? '') !== 'compare_quote') { continue; }
        $out['sheets']++;
        foreach (array_merge($ev['rows'] ?? [], $ev['miss'] ?? []) as $r) {
            $out['lines']++;
            if (($r['read'] ?? '') !== '') {
                $add($fix, (string) $r['read'], ['read' => (string) $r['read'], 'now' => trim($r['name'] . ' | ' . $r['spec'], ' |')], $at, '');
            }
        }
        foreach ($ev['rows'] ?? [] as $r) {
            $out['found']++;
            $score = isset($r['score']) ? (int) $r['score'] : quick_match_name_score((string) $r['name'], (string) ($r['our_name'] ?? ''));
            if ($score >= 3) { $out['exact']++; continue; }
            $key = quick_match_name_key((string) $r['name']) . '|' . (string) ($r['spec'] ?? '') . '>' . (int) ($r['product_id'] ?? 0);
            $add($sim, $key, ['name' => (string) $r['name'], 'spec' => (string) ($r['spec'] ?? ''),
                'our_name' => (string) ($r['our_name'] ?? ''), 'our_spec' => (string) ($r['our_spec'] ?? ''), 'product_id' => (int) ($r['product_id'] ?? 0)], $at, '');
        }
        foreach ($ev['miss'] ?? [] as $r) {
            if (!empty($r['unclear'])) { $out['unclear']++; }
            $add($miss, quick_match_name_key((string) $r['name']), ['name' => (string) $r['name'], 'unclear' => 0, 'with_alts' => 0], $at, (string) ($r['spec'] ?? ''));
            $k = quick_match_name_key((string) $r['name']);
            if (!empty($r['unclear'])) { $miss[$k]['unclear']++; }
            if (!empty($r['alts']) || !empty($r['alt_n'])) { $miss[$k]['with_alts']++; }
        }
    }
    $byCount = static fn(array $b): array => array_values(cmp_sort_count($b));
    $out['similar'] = $byCount($sim);
    $out['missing'] = $byCount($miss);
    $out['fixed']   = $byCount($fix);
    return $out;
}

/** 묶음을 건수 많은 순(같으면 최근 순)으로 (순수 함수) */
function cmp_sort_count(array $bucket): array
{
    uasort($bucket, static fn(array $a, array $b): int => [$b['count'], $b['last']] <=> [$a['count'], $a['last']]);
    return $bucket;
}
