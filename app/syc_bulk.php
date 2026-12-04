<?php
declare(strict_types=1);
/**
 * 상용콘크리트 상품 일괄 등록(엑셀 + 이미지 ZIP) — syc_products
 *
 * 책임: 엑셀(xlsx·csv) 행을 syc_products 칸 규칙으로 검증·변환하고, 엑셀의 이미지 경로 3칸(썸네일·상세·규격)을 서버 파일로 확인한 뒤
 *       (external_source, external_id) 기준으로 새로 넣거나 덮어쓴다(사용자 결정 2026-11-11).
 *       - 새 상품은 비활성(is_active 기본 0)으로 들어가고, 이미 있는 상품은 활성 상태를 바꾸지 않는다.
 *       - 가격 칸(price_b2c·price_b2b·cost_price)은 엑셀 값 그대로 저장(빈 칸 0) — 사용자 결정 2026-11-11.
 *       - 이미지(사용자 결정 2026-11-13 — ZIP 업로드 대신): 엑셀 '썸네일·상세·규격 이미지 url 경로' 칸. 웹루트 기준 경로(/…)는
 *         서버에 그 파일이 있고 이미지일 때만 저장(없으면 그 이미지만 빈칸 + 경고), 외부 주소(http·https)는 그대로 저장.
 *         빈칸·못 찾은 이미지는 기존 값을 그대로 둔다(덮어쓸 때 이미지가 지워지지 않게). 썸네일이 없으면 화면은 '이미지 없음' 표시.
 * 금지: 기존 products·categories 변경, 엑셀에 없는 칸 추측, 이미지 아닌 파일 저장(확장자 + 실제 이미지 형식 확인).
 * 입력 형식: 1행 머리글 '한글 이름 [칸 이름]' 또는 '칸 이름'(data/syccrt/syc-products-bulk-test.xlsx '작성법' 시트).
 *       업체(출처)별: 상용콘크리트 'syccrt' 와 업체 목록 업체 'vendor-<id>' 가 같은 표를 쓰고, 덮어쓰기는 같은 업체 안에서만
 *       (출처ID가 있으면 출처ID, 없으면 제품명+규격+옵션 — 사용자 결정 2026-11-13). 엑셀의 출처 칸이 다른 업체면 그 행은 오류.
 * 사용: public/api/admin/syc-products.php · 설계 docs/02-design/syc-products.md
 */

require_once __DIR__ . '/external_products.php';   // ext_iter_xlsx · ext_iter_csv (라이브러리 없는 xlsx·csv 읽기)
require_once __DIR__ . '/syc_normalize_rules.php';  // 자동 정리 규칙(데이터)
require_once __DIR__ . '/syc_normalize.php';        // 자동 정리 엔진(순수 함수)
require_once __DIR__ . '/product_sources.php';      // 업체(출처) 코드·같은 제품 열쇠

const SYC_BULK_MAX_ROWS        = 5000;
const SYC_BULK_MAX_EXCEL_BYTES = 20 * 1024 * 1024;
const SYC_BULK_MAX_ZIP_BYTES   = 256 * 1024 * 1024;      // 운영 upload_max_filesize 256M
const SYC_BULK_MAX_IMAGE_BYTES = 20 * 1024 * 1024;       // 이미지 1장(압축 풀었을 때)
const SYC_BULK_MAX_IMAGES      = 10000;
const SYC_BULK_IMAGE_TYPES     = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];

/**
 * 엑셀로 받는 syc_products 칸과 값 규칙(database/20261110_syc_products.sql 과 같아야 함 — tests/functions.test.php 가 대조).
 * [종류, 한도]: str=글자 수, dec=[정수 자리, 소수 자리], int=[최소, 최대]
 * 엑셀에 없는 칸: id·category_id(분류코드로 찾음)·spec_dims_src(규격 그대로)·is_active·created_at, 이미지 2칸(파일 저장 뒤 경로)
 */
function syc_bulk_columns(): array
{
    $c = [
        'name' => ['str', 160], 'brand' => ['str', 100], 'spec' => ['str', 180], 'spec_code' => ['str', 30],
    ];
    foreach (['dim_d', 'dim_d_i', 'dim_d_o', 'dim_w', 'dim_w_o', 'dim_w_b', 'dim_w_t', 'dim_h', 'dim_h_o', 'dim_depth', 'dim_l', 'dim_v',
              'dim_t', 'dim_t2', 'dim_t_top', 'dim_t_wall', 'dim_t_bottom', 'dim_t_mid',
              'dim_w1', 'dim_w2', 'dim_h1', 'dim_h2', 'dim_h3', 'dim_h4', 'dim_t1', 'dim_t3', 'dim_t4',
              'dim_l1', 'dim_l2', 'dim_l3', 'dim_l4', 'dim_l5', 'dim_l6', 'dim_d1', 'dim_d2', 'dim_d3', 'dim_d4', 'dim_d5',
              'dim_r1', 'dim_r2', 'dim_c', 'dim_x1', 'dim_x2', 'dim_x3', 'dim_x4',
              'dim_a_w', 'dim_a_l', 'dim_a_t', 'dim_a2_w', 'dim_a2_l', 'dim_a2_t',   // 부속(그레이팅·덮개 등) 치수 — 2026-11-11 추가
              'dim_mesh', 'dim_wire_d'] as $k) {
        $c[$k] = ['dec', [7, 1]];
    }
    return $c + [
        'spec_wire_no' => ['int', [0, 65535]], 'dim_d_inlet' => ['str', 20], 'dim_d_outlet' => ['str', 20],
        'spec_option' => ['str', 160], 'unit' => ['str', 20], 'weight_kg' => ['dec', [6, 2]],
        'load_qty' => ['dec', [8, 2]],   // 상차수량(database/20261124_syc_products_load_qty_phpmyadmin.sql, 사용자 요청 2026-11-24)
        'description' => ['str', 65535],
        'price_b2c' => ['int', [0, 4294967295]], 'price_b2b' => ['int', [0, 4294967295]], 'cost_price' => ['int', [0, 4294967295]],
        'stock_qty' => ['int', [-2147483648, 2147483647]],
        'external_source' => ['str', 40], 'external_id' => ['str', 80], 'source_url' => ['str', 255],
    ];
}

/** 엑셀에서 읽기만 하는 칸(저장 칸이 아님): 분류코드·분류명(참고)·이미지 경로 3칸(저장 칸은 업체 표마다 다름 — 아래 대응표) */
const SYC_BULK_META_KEYS = ['category_slug', 'category_name', 'image_thumb_url', 'image_detail_url', 'image_spec_url', 'image_case_url'];

/** 엑셀 이미지 경로 칸 → syc_products 칸(케이토목 products 는 app/ktomok_bulk.php KTOMOK_BULK_IMAGE_COLUMNS) */
const SYC_BULK_IMAGE_COLUMNS = ['image_thumb_url' => 'image_thumb_file', 'image_detail_url' => 'image_file', 'image_spec_url' => 'image_spec_file', 'image_case_url' => 'image_case_file'];
const SYC_BULK_IMAGE_LABELS  = ['image_thumb_url' => '썸네일 이미지', 'image_detail_url' => '상세 이미지', 'image_spec_url' => '규격 이미지', 'image_case_url' => '시공사례 이미지'];
/** 시공사례 이미지 칸(사용자 결정 2026-12-04, S38): 한 칸에 경로 여러 개를 '|' 로 이어 적는다(상세 화면 '시공사례' 탭에 순서대로) */
const SYC_BULK_IMAGE_MULTI_KEY = 'image_case_url';
const SYC_BULK_IMAGE_MULTI_MAX = 6;

/**
 * 이미지 경로 칸 값 검사(파일은 아직 안 봄): 빈칸 → [null, null], 외부 주소 → [['ext', 주소], null],
 * 웹루트 기준 경로 → [['local', '/경로'], null]. 그 밖(상대 경로·'..'·이미지 아닌 확장자)은 [null, 오류 문구]. 순수 함수
 */
function syc_bulk_image_path(mixed $raw): array
{
    $v = trim((string) ($raw ?? ''));
    if ($v === '') { return [null, null]; }
    if (mb_strlen($v) > 255) { return [null, '이미지 경로가 255자를 넘습니다']; }
    if (preg_match('#^https?://[^\s"\'<>]+$#i', $v)) { return [['ext', $v], null]; }
    if (!preg_match('#^/[^\s"\'<>\\:*?|]+\.(jpe?g|png|webp|gif)$#iu', $v) || preg_match('#(^|/)\.\.?(/|$)#', $v) || str_contains($v, '//')) {
        return [null, "이미지 경로가 올바르지 않습니다('{$v}' — /로 시작하는 서버 경로(jpg·png·webp·gif) 또는 http(s) 주소)"];
    }
    return [['local', $v], null];
}

/**
 * 이미지 경로 칸 한 칸 검사: 시공사례 칸은 '|' 로 나눈 여러 경로 → [['list', [[종류, 경로], …]], null], 그 밖은 syc_bulk_image_path 그대로. 순수 함수
 */
function syc_bulk_image_cell(string $key, mixed $raw): array
{
    if ($key !== SYC_BULK_IMAGE_MULTI_KEY) { return syc_bulk_image_path($raw); }
    $parts = array_values(array_filter(array_map('trim', explode('|', (string) ($raw ?? ''))), static fn($v) => $v !== ''));
    if (!$parts) { return [null, null]; }
    if (count($parts) > SYC_BULK_IMAGE_MULTI_MAX) { return [null, '시공사례 이미지는 ' . SYC_BULK_IMAGE_MULTI_MAX . '개까지 적을 수 있습니다']; }
    $list = [];
    foreach ($parts as $v) {
        [$img, $e] = syc_bulk_image_path($v);
        if ($e !== null) { return [null, $e]; }
        $list[] = $img;
    }
    return [['list', $list], null];
}

/** 검사한 이미지 칸 값 → 낱개 경로 목록(시공사례 칸은 여러 개) @return list<array{0:string,1:string}> */
function syc_bulk_image_items(array $img): array
{
    return $img[0] === 'list' ? $img[1] : [$img];
}

/**
 * 검사한 이미지 칸 값 → 저장할 글자(시공사례 칸은 찾은 경로만 '|' 로 이음). 하나도 못 찾으면 null. $found = 경로별 확인 결과(같은 파일을 여러 번 보지 않게)
 */
function syc_bulk_image_store(array $img, string $webroot, array &$found): ?string
{
    $hit = [];
    foreach (syc_bulk_image_items($img) as $one) {
        $v = $found[$one[1]] ??= (syc_bulk_image_resolve($one, $webroot) ?? false);
        if ($v !== false) { $hit[] = $v; }
    }
    return $hit ? implode('|', $hit) : null;
}

/**
 * 이미지 경로 → 저장할 값. 외부 주소는 그대로, 서버 경로는 웹루트 안에 그 파일이 있고 실제 이미지일 때만 그 경로. 아니면 null(못 찾음)
 * @param array{0:string,1:string} $img syc_bulk_image_path 결과, @param string $webroot 웹루트(public) 절대 경로
 */
function syc_bulk_image_resolve(array $img, string $webroot): ?string
{
    [$kind, $v] = $img;
    if ($kind === 'ext') { return $v; }
    $root = realpath($webroot);
    $file = realpath($webroot . $v);
    if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) { return null; }
    if (filesize($file) > SYC_BULK_MAX_IMAGE_BYTES || @getimagesize($file) === false) { return null; }   // 이미지가 아니면 못 찾은 것으로
    return $v;
}

/** 엑셀 행들의 서버 경로 이미지 중 못 찾은 것 → 경고 문구(앞 20개)와 개수. 등록 전 미리보기와 등록 때 같은 기준 */
function syc_bulk_image_warnings(array $rows, string $webroot): array
{
    $out = []; $n = 0; $seen = [];
    foreach ($rows as $r) {
        foreach (SYC_BULK_IMAGE_LABELS as $k => $label) {
            foreach (($r['_img'][$k] ?? null) === null ? [] : syc_bulk_image_items($r['_img'][$k]) as $img) {
                if ($img[0] !== 'local') { continue; }
                $hit = $seen[$img[1]] ??= syc_bulk_image_resolve($img, $webroot) !== null;
                if ($hit) { continue; }
                $n++;
                if (count($out) < 20) { $out[] = "{$r['name']} {$label}: {$img[1]} — 서버에 파일이 없거나 이미지가 아닙니다(빈칸으로 둠)"; }
            }
        }
    }
    return ['warnings' => $out, 'count' => $n];
}

/**
 * 머리글 한 칸 → 칸 이름. '대표이미지(상세용) [image_file]' 처럼 끝의 [이름] 우선, 없으면 칸 이름 그대로. 모르면 ''
 * $cols·$meta 를 주면 그 칸 규칙으로(케이토목 일괄 등록 app/ktomok_bulk.php), 없으면 syc_products 칸
 */
function syc_bulk_header_key(string $h, ?array $cols = null, array $meta = SYC_BULK_META_KEYS): string
{
    $h = trim($h);
    $k = preg_match('/\[([a-z0-9_]+)\]\s*$/', $h, $m) ? $m[1] : strtolower($h);
    return (isset(($cols ?? syc_bulk_columns())[$k]) || in_array($k, $meta, true)) ? $k : '';
}

/** 머리글 행 → [열 번호 => 칸 이름] (모르는 열 제외). 같은 칸이 두 번 나오면 오류 */
function syc_bulk_header_map(array $head, ?array $cols = null, array $meta = SYC_BULK_META_KEYS): array
{
    $map = [];
    foreach ($head as $i => $h) {
        $k = syc_bulk_header_key((string) $h, $cols, $meta);
        if ($k === '') { continue; }
        if (in_array($k, $map, true)) { throw new InvalidArgumentException("머리글 [{$k}] 이 두 번 있습니다."); }
        $map[$i] = $k;
    }
    foreach (['category_slug', 'name'] as $need) {
        if (!in_array($need, $map, true)) { throw new InvalidArgumentException("필수 머리글 [{$need}] 이 없습니다(1행 머리글을 바꾸지 마세요)."); }
    }
    return $map;
}

/**
 * 셀 값 하나를 칸 규칙에 맞게 변환. 빈 칸 → null(가격·재고는 0).
 * @return array{0:mixed,1:?string} [값, 오류 문구]
 */
function syc_bulk_cell(string $key, mixed $raw, ?array $rule = null): array
{
    [$type, $lim] = $rule ?? syc_bulk_columns()[$key];
    $v = trim((string) ($raw ?? ''));
    if ($v === '') {
        return [in_array($key, ['price_b2c', 'price_b2b', 'cost_price', 'stock_qty'], true) ? 0 : null, null];
    }
    if ($type === 'str') {
        return mb_strlen($v) > $lim ? [null, "{$lim}자를 넘습니다"] : [$v, null];
    }
    $n = str_replace([',', ' '], '', $v);
    if (!is_numeric($n)) { return [null, "숫자가 아닙니다('{$v}')"]; }
    if ($type === 'int') {
        if (!preg_match('/^-?\d+(\.0+)?$/', $n)) { return [null, "정수가 아닙니다('{$v}')"]; }
        $i = (int) $n;
        return ($i < $lim[0] || $i > $lim[1]) ? [null, "범위를 벗어났습니다('{$v}')"] : [$i, null];
    }
    [$intDigits, $scale] = $lim;
    $f = round((float) $n, $scale);
    if ($f < 0 || $f >= 10 ** $intDigits) { return [null, "범위를 벗어났습니다('{$v}')"]; }
    return [$f, null];
}

/** 이미지 파일명 칸: ZIP 안 파일 이름(폴더 없이). 경로·이상한 글자는 오류 */
function syc_bulk_image_name(mixed $raw): array
{
    $v = trim((string) ($raw ?? ''));
    if ($v === '') { return [null, null]; }
    if (mb_strlen($v) > 200 || !preg_match('/^[^\/\\\\:*?"<>|]+\.(jpe?g|png|webp|gif)$/iu', $v) || str_starts_with($v, '.')) {
        return [null, "이미지 파일명이 올바르지 않습니다('{$v}' — jpg·png·webp·gif, 폴더 없이 파일 이름만)"];
    }
    return [$v, null];
}

/**
 * 원시 행 하나 검증·변환.
 * @param array<int,string> $map 머리글 지도, @param array<string,int> $catIds 분류코드 → syc_categories.id
 * @return array{row:?array, errors:list<string>, empty:bool}
 */
function syc_bulk_parse_row(array $raw, array $map, array $catIds, string $source = PRODUCT_SOURCE_SYC, ?string $slugIn = null): array
{
    $cells = [];
    foreach ($map as $i => $k) { $cells[$k] = $raw[$i] ?? ''; }
    if (implode('', array_map(static fn($v) => trim((string) $v), $cells)) === '') {
        return ['row' => null, 'errors' => [], 'empty' => true];
    }
    $row = [];
    $err = [];
    foreach (syc_bulk_columns() as $k => $_) {
        if (!array_key_exists($k, $cells)) { $row[$k] = in_array($k, ['price_b2c', 'price_b2b', 'cost_price', 'stock_qty'], true) ? 0 : null; continue; }
        [$v, $e] = syc_bulk_cell($k, $cells[$k]);
        if ($e !== null) { $err[] = "[{$k}] {$e}"; }
        $row[$k] = $v;
    }
    if (($row['name'] ?? null) === null) { $err[] = '[name] 상품명이 비어 있습니다'; }
    $slug = $slugIn ?? trim((string) ($cells['category_slug'] ?? ''));   // $slugIn: 분류 추천·관리자가 고른 분류(업체 엑셀 자동 정리)
    if ($slug === '') { $err[] = $slugIn === null ? '[category_slug] 분류코드가 비어 있습니다' : '[category_slug] 분류를 정하지 못했습니다 — 화면 \'분류 정하기\'에서 고르세요'; }
    elseif (!isset($catIds[$slug])) { $err[] = "[category_slug] 없는 분류코드입니다('{$slug}')"; }
    $row['category_id'] = $catIds[$slug] ?? null;
    $row['_category_slug'] = $slug;      // 자동 정리가 분류를 바꿀 수 있어 slug 도 둔다(정리 뒤 category_id 다시 정함)
    $row['spec_dims_src'] = $row['spec'];
    $row['_img'] = [];
    foreach (array_keys(SYC_BULK_IMAGE_COLUMNS) as $k) {
        [$v, $e] = syc_bulk_image_cell($k, $cells[$k] ?? '');
        if ($e !== null) { $err[] = "[{$k}] {$e}"; }
        $row['_img'][$k] = $v;        // ['local'|'ext', 경로] 또는 null(빈칸) — 서버 파일 확인은 등록 때
    }
    // 출처 = 고른 업체. 엑셀에 다른 업체 출처가 적혀 있으면 오류(다른 업체 상품을 덮어쓰지 않게)
    if (($row['external_source'] ?? null) !== null && $row['external_source'] !== $source) {
        $err[] = "[external_source] 고른 업체와 다른 출처입니다('{$row['external_source']}')";
    }
    $row['external_source'] = $source;
    return ['row' => $err ? null : $row, 'errors' => $err, 'empty' => false];
}

/** 엑셀 원시 행(첫 행 머리글 포함). 확장자로 xlsx·csv 구분 */
function syc_bulk_iter_raw(string $file, string $ext): Generator
{
    return match (strtolower($ext)) {
        'xlsx'       => ext_iter_xlsx($file),
        'csv', 'txt' => ext_iter_csv($file),
        default      => throw new InvalidArgumentException('엑셀 파일은 xlsx 또는 csv 만 올릴 수 있습니다.'),
    };
}

/**
 * 엑셀 전체 검증(+ 자동 정리). 등록 전(미리 확인)과 등록 때 같은 함수를 쓴다 → 미리보기 = 실제 등록.
 * @param bool $normalize 자동 정리(app/syc_normalize.php) 적용 @param array<string,bool>|null $active 분류코드 => 보이는 카테고리(정리 경고용)
 * @return array{rows:list<array>, errors:list<string>, error_count:int, data_rows:int, present:list<string>, normalize:?array}
 *         present = 엑셀에 있는 저장 칸(정리로 값이 생긴 칸 포함), normalize = 정리 요약(syc_normalize_summary) 또는 null
 */
function syc_bulk_read_excel(string $file, string $ext, array $catIds, bool $normalize = false, ?array $active = null, string $source = PRODUCT_SOURCE_SYC, ?array $auto = null): array
{
    $map = null;
    $rows = [];
    $errors = [];
    $errCount = 0;
    $line = 0;
    $seen = [];
    $columns = null; $groups = []; $index = null; $skipped = 0;
    if ($auto !== null) {
        // 업체 엑셀 자동 정리: 칸 맞추기(필수는 상품명만 — 분류는 추천) + 분류 추천 색인
        [$head, $samples] = syc_bulk_read_head($file, $ext);
        $columns = syc_bulk_columns_auto($head, $samples, (array) ($auto['manual'] ?? []), $catIds);
        $map = [];
        foreach ($columns as $c) { if ($c['key'] !== '') { $map[$c['i']] = $c['key']; } }
        if (!in_array('name', $map, true)) {
            return ['rows' => [], 'errors' => ['상품명 칸을 찾지 못했습니다 — 아래 \'칸 맞추기\'에서 상품명 칸을 골라 주세요.'], 'error_count' => 1,
                    'data_rows' => 0, 'present' => [], 'normalize' => null, 'columns' => $columns, 'cat_groups' => []];
        }
        $index = syc_bulk_suggest_index((array) ($auto['std'] ?? []));
        $picked = (array) ($auto['cats'] ?? []);
        $col = array_flip($map);
    }
    foreach (syc_bulk_iter_raw($file, $ext) as $raw) {
        $line++;
        if ($line === 1 && $auto !== null) { continue; }
        if ($map === null) { $map = syc_bulk_header_map($raw); continue; }
        $slugIn = null;
        if ($auto !== null) {
            $cv = static fn(string $k) => isset($col[$k]) ? trim((string) ($raw[$col[$k]] ?? '')) : '';
            $excelSlug = $cv('category_slug');
            if ($excelSlug === '' && $cv('name') !== '') {
                $gk = syc_bulk_cat_group_key($cv('category_name'), $cv('category_group'), $cv('name'));
                if (!isset($groups[$gk])) {
                    $sg = syc_bulk_suggest_category($cv('category_name'), $cv('category_group'), $cv('name'), $index);
                    $p = isset($picked[$gk]) ? (string) $picked[$gk] : null;   // 관리자가 고른 분류, '-' = 이 묶음은 등록 안 함
                    $manualSlug = $p !== null && ($p === '-' || isset($catIds[$p])) ? $p : null;
                    $groups[$gk] = ['key' => $gk, 'sample' => $cv('name'), 'count' => 0, 'suggest' => $sg['slug'],
                                    'slug' => $manualSlug ?? $sg['slug'],
                                    'how' => $manualSlug === '-' ? 'skip' : ($manualSlug !== null ? 'manual' : ($sg['slug'] === null ? 'none' : ($sg['sure'] ? 'sure' : 'check')))];
                }
                $groups[$gk]['count']++;
                if ($groups[$gk]['how'] === 'skip') { $skipped++; continue; }
                $slugIn = (string) ($groups[$gk]['slug'] ?? '');
            }
        }
        $r = syc_bulk_parse_row($raw, $map, $catIds, $source, $slugIn);
        if ($r['empty']) { continue; }
        if (count($rows) + $errCount >= SYC_BULK_MAX_ROWS) {
            throw new InvalidArgumentException('한 번에 ' . number_format(SYC_BULK_MAX_ROWS) . '행까지 올릴 수 있습니다.');
        }
        $errs = $r['errors'];
        if ($r['row'] !== null && $r['row']['external_id'] !== null) {
            $key = $r['row']['external_source'] . "\0" . $r['row']['external_id'];
            if (isset($seen[$key])) { $errs[] = "[external_id] {$seen[$key]}행과 출처ID가 같습니다('{$r['row']['external_id']}')"; }
            $seen[$key] = $line;
        }
        if ($errs) {
            $errCount++;
            if (count($errors) < 20) { $errors[] = "{$line}행: " . implode(', ', $errs); }
            continue;
        }
        $rows[] = $r['row'];
    }
    if ($map === null) { throw new InvalidArgumentException('엑셀이 비어 있습니다.'); }
    $present = array_values(array_intersect(array_keys(syc_bulk_columns()), $map));
    $summary = null;
    if ($normalize && $rows) {
        $res = syc_normalize_rows($rows, syc_normalize_rules(), $active);
        $summary = syc_normalize_summary($rows, $res);
        foreach ($res['rows'] as &$nr) { $nr['category_id'] = $catIds[$nr['_category_slug']] ?? $nr['category_id']; }
        unset($nr);
        // 정리로 값이 생긴 칸은 저장 칸에 넣는다(엑셀에 그 칸이 없어도 — 예: 옛 양식에 부속 치수 칸 없음)
        foreach ($res['changes'] as $c) {
            if ($c['field'] !== '_category_slug' && !in_array($c['field'], $present, true)) { $present[] = $c['field']; }
        }
        $rows = $res['rows'];
    }
    // 출처ID 없는 행: 정리 뒤 제품명+규격+옵션이 같은 행이 엑셀 안에 두 번 있으면 오류(어느 값으로 덮어쓸지 모름)
    $keys = [];
    foreach ($rows as $i => $r) {
        if (($r['external_id'] ?? null) !== null) { continue; }
        $k = product_match_key($r['name'], $r['spec'], $r['spec_option']);
        if (isset($keys[$k])) {
            $errCount++;
            if (count($errors) < 20) { $errors[] = "제품명·규격·옵션이 같은 행이 두 번 있습니다('{$r['name']}' {$r['spec']})"; }
            unset($rows[$i]);
            continue;
        }
        $keys[$k] = true;
    }
    $rows = array_values($rows);
    $out = ['rows' => $rows, 'errors' => $errors, 'error_count' => $errCount, 'data_rows' => count($rows) + $errCount,
            'present' => $present, 'normalize' => $summary];
    if ($auto !== null) {
        $order = ['none' => 0, 'check' => 1, 'manual' => 2, 'skip' => 3, 'sure' => 4];   // 못 정함 → 확인 필요 → 고침 → 등록 안 함 → 확실
        $g = array_values($groups);
        usort($g, static fn($a, $b) => [$order[$a['how']], $a['key']] <=> [$order[$b['how']], $b['key']]);
        $out += ['columns' => $columns, 'cat_groups' => $g, 'skipped' => $skipped];
    }
    return $out;
}

/**
 * 이미지 ZIP 목록: [파일 이름(소문자) => ZIP 안 경로]. 폴더 안 파일도 이름으로 찾는다. 이미지 확장자만, __MACOSX·숨김 파일 제외.
 * 압축 풀린 크기 한도로 압축 폭탄을 막는다. 같은 이름이 두 번 있으면 오류.
 */
function syc_bulk_zip_index(ZipArchive $zip): array
{
    $idx = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $st = $zip->statIndex($i);
        if ($st === false) { continue; }
        $path = (string) $st['name'];
        if (str_ends_with($path, '/') || str_starts_with($path, '__MACOSX/')) { continue; }
        $base = basename(str_replace('\\', '/', $path));
        if ($base === '' || str_starts_with($base, '.') || !preg_match('/\.(jpe?g|png|webp|gif)$/i', $base)) { continue; }
        if ((int) $st['size'] > SYC_BULK_MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException("이미지가 너무 큽니다({$base} — 한 장 " . (SYC_BULK_MAX_IMAGE_BYTES >> 20) . 'MB 까지).');
        }
        $k = mb_strtolower($base);
        if (isset($idx[$k])) { throw new InvalidArgumentException("ZIP 안에 같은 이름의 이미지가 두 개 있습니다({$base})."); }
        $idx[$k] = $path;
        if (count($idx) > SYC_BULK_MAX_IMAGES) { throw new InvalidArgumentException('이미지는 ' . number_format(SYC_BULK_MAX_IMAGES) . '장까지 올릴 수 있습니다.'); }
    }
    return $idx;
}

/**
 * ZIP 안 이미지 1장을 웹 폴더에 저장하고 웹 경로를 돌려준다. 실제 이미지 형식을 확인하고 확장자는 형식으로 정한다.
 * 파일 이름은 내용 해시(같은 이미지는 한 번만 저장). 이미지가 아니면 null.
 */
function syc_bulk_store_image(ZipArchive $zip, string $path, string $dir, string $webPrefix): ?string
{
    $bin = $zip->getFromName($path);
    if ($bin === false || $bin === '' || strlen($bin) > SYC_BULK_MAX_IMAGE_BYTES) { return null; }
    $info = getimagesizefromstring($bin);     // 이미지가 아니면 false
    if ($info === false || !isset(SYC_BULK_IMAGE_TYPES[$info[2]])) { return null; }
    $name = substr(hash('sha256', $bin), 0, 24) . '.' . SYC_BULK_IMAGE_TYPES[$info[2]];
    $dest = rtrim($dir, '/') . '/' . $name;
    if (!is_file($dest) && file_put_contents($dest, $bin, LOCK_EX) === false) {
        throw new RuntimeException('이미지를 저장하지 못했습니다.');
    }
    return rtrim($webPrefix, '/') . '/' . $name;
}

/**
 * 한 행 저장: (external_source, external_id) 가 같으면 덮어쓰기(활성 상태는 그대로), 아니면 새로(비활성).
 * 덮어쓸 때는 엑셀에 있는 칸($present)만 바꾸고, 엑셀에 없는 칸은 기존 값을 둔다(일부 칸만 담은 엑셀로 지워지지 않게).
 * 이미지 칸은 새 경로가 있을 때만 바꾼다. @param array<string,?string> $imgs syc_products 이미지 칸 => 경로(null = 그대로)
 * @return 'insert'|'update'|'same'
 */
function syc_bulk_save_row(PDO $pdo, array $row, array $imgs, array $present): string
{
    static $sqls = [];
    static $hasCase = null;   // 시공사례 칸(database/20261204_product_case_image_phpmyadmin.sql)이 아직 없는 DB 에서도 등록이 되게
    $hasCase ??= (bool) $pdo->query("SHOW COLUMNS FROM syc_products LIKE 'image_case_file'")->fetch();
    $imgCols = array_values(array_diff(SYC_BULK_IMAGE_COLUMNS, $hasCase ? [] : ['image_case_file']));
    $cols = array_merge(['category_id'], array_keys(syc_bulk_columns()), ['spec_dims_src'], $imgCols);
    $sig = implode(',', $present);
    if (!isset($sqls[$sig])) {
        $upd = ['category_id = new.category_id'];
        foreach ($present as $c) { $upd[] = "{$c} = new.{$c}"; }
        if (in_array('spec', $present, true)) { $upd[] = 'spec_dims_src = new.spec_dims_src'; }
        foreach ($imgCols as $c) { $upd[] = "{$c} = COALESCE(new.{$c}, syc_products.{$c})"; }
        $sqls[$sig] = 'INSERT INTO syc_products (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
                    . ' AS new ON DUPLICATE KEY UPDATE ' . implode(', ', $upd);
    }
    $sql = $sqls[$sig];
    $vals = [];
    foreach ($cols as $c) {
        $vals[] = in_array($c, $imgCols, true) ? ($imgs[$c] ?? null) : $row[$c];
    }
    $st = $pdo->prepare($sql);
    $st->execute($vals);
    return match ($st->rowCount()) { 1 => 'insert', 2 => 'update', default => 'same' };
}

/**
 * 출처ID 없는 행의 '같은 제품' 찾기: 같은 업체(출처) 안에서 제품명+규격+옵션이 같은 상품 → 그 출처ID로 덮어쓰게 한다.
 * 없으면 열쇠로 만든 출처ID(새 상품). 같은 상품이 여럿이면 어느 것을 덮어쓸지 모르므로 InvalidArgumentException.
 * 출처ID가 비어 있는 옛 행이 하나 맞으면 그 행에 만든 출처ID를 붙인 뒤 덮어쓴다. @return 출처ID
 */
function syc_bulk_resolve_external_id(PDO $pdo, array $row): string
{
    if (($row['external_id'] ?? null) !== null) { return (string) $row['external_id']; }
    $key = product_match_key($row['name'], $row['spec'], $row['spec_option']);
    $auto = product_auto_external_id($key);
    $st = $pdo->prepare('SELECT id, external_id FROM syc_products WHERE external_source = ? AND name = ? AND spec <=> ? AND spec_option <=> ? LIMIT 3');
    $st->execute([$row['external_source'], $row['name'], $row['spec'], $row['spec_option']]);
    $hit = $st->fetchAll();
    if (count($hit) > 1) {
        throw new InvalidArgumentException("같은 업체에 제품명·규격·옵션이 같은 상품이 여러 개라 덮어쓸 상품을 정할 수 없습니다('{$row['name']}' {$row['spec']}). 엑셀에 출처ID를 넣어 주세요.");
    }
    if (!$hit) { return $auto; }
    if ($hit[0]['external_id'] === null) {
        $pdo->prepare('UPDATE syc_products SET external_id = ? WHERE id = ?')->execute([$auto, (int) $hit[0]['id']]);
        return $auto;
    }
    return (string) $hit[0]['external_id'];
}

/** 분류코드 → syc_categories.id (품목 단계만 — 대분류에는 상품을 넣지 않음) */
/** 분류코드 => 보이는 카테고리인지(자동 정리 경고: 숨긴 카테고리로 들어가는 상품) */
function syc_bulk_category_active(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT slug, is_active FROM syc_categories WHERE parent_id IS NOT NULL') as $r) { $out[(string) $r['slug']] = (int) $r['is_active'] === 1; }
    return $out;
}

/**
 * 공통 분류(고객 화면 분류 — categories, 재질 6개 대분류 아래 끝 단계 품명) 목록: slug => [id, 경로].
 * 사용자 결정 2026-11-23(S30): 새 업체 엑셀은 분류코드에 공통 분류 slug 를 바로 적을 수 있다(업체별 분류 SQL·매핑 코드 없이).
 * 보이는(is_active 1) 품명만, 상용콘크리트 반영본 옛 분류(syc-…)·동아산업 분류(dac-…)는 뺀다.
 */
function syc_bulk_std_categories(PDO $pdo): array
{
    $roots = implode(',', array_map('intval', CATALOG_ROOT_IDS));
    $sql = "WITH RECURSIVE t AS (
                SELECT id, parent_id, name, slug, is_active, CAST(name AS CHAR(400)) AS path FROM categories WHERE id IN ({$roots})
                UNION ALL
                SELECT c.id, c.parent_id, c.name, c.slug, c.is_active, CONCAT(t.path, ' > ', c.name) FROM categories c JOIN t ON c.parent_id = t.id
                 WHERE c.is_active = 1 AND c.slug NOT LIKE 'syc-%' AND c.slug NOT LIKE 'dac-%')
            SELECT t.id, t.slug, t.path FROM t
             WHERE t.id NOT IN ({$roots}) AND NOT EXISTS (SELECT 1 FROM categories k WHERE k.parent_id = t.id AND k.is_active = 1)
             ORDER BY t.path";
    $out = [];
    foreach ($pdo->query($sql) as $r) { $out[(string) $r['slug']] = ['id' => (int) $r['id'], 'path' => (string) $r['path']]; }
    return $out;
}

/**
 * 업체 일괄 등록에서 받는 분류코드 => id: 업체 원본 분류(syc_categories 품목) + 공통 분류(아직 원본 분류가 없으면 음수 = -categories.id).
 * 음수 id 는 등록 때 syc_bulk_std_mirror_ids 로 원본 분류(같은 slug)를 만들어 바꾼다. 미리보기(검사)는 음수 그대로.
 */
function syc_bulk_upload_category_ids(PDO $pdo): array
{
    $ids = syc_bulk_category_ids($pdo);
    foreach (syc_bulk_std_categories($pdo) as $slug => $c) { $ids[$slug] ??= -$c['id']; }
    return $ids;
}

/** 공통 분류 원본 분류(syc_categories)의 묶음(대분류) slug — 공통 분류를 바로 적은 업체 상품이 여기 아래 같은 slug 품목으로 들어간다 */
const SYC_BULK_STD_GROUP_SLUG = 'common-std';

/**
 * 엑셀 행 중 공통 분류(음수 id)를 쓴 slug 에 원본 분류 품목(syc_categories, 같은 slug·이름, 마진율 칸 없음 — 고객 가격은 공통 분류 마진율)을
 * 없으면 만들고, slug => 원본 분류 id 를 돌려준다. 반영(syc_publish_std_apply)은 같은 slug 의 공통 분류로 넣는다(catalog_std_category).
 * 호출측 트랜잭션 안에서 부른다. @param list<array> $rows syc_bulk_read_excel 의 rows
 */
function syc_bulk_std_mirror_ids(PDO $pdo, array $rows): array
{
    $need = [];
    foreach ($rows as $r) { if ((int) ($r['category_id'] ?? 0) < 0) { $need[(string) $r['_category_slug']] = -(int) $r['category_id']; } }
    if (!$need) { return []; }
    $pdo->prepare("INSERT INTO syc_categories (parent_id, name, description, slug, sort_order, is_active)
                   SELECT NULL, '공통 분류', '엑셀에 공통 분류(고객 화면 분류)를 바로 적은 업체 상품', ?, 9000, 1 FROM DUAL
                    WHERE NOT EXISTS (SELECT 1 FROM syc_categories WHERE slug = ?)")->execute([SYC_BULK_STD_GROUP_SLUG, SYC_BULK_STD_GROUP_SLUG]);
    $gid = (int) $pdo->query("SELECT id FROM syc_categories WHERE slug = '" . SYC_BULK_STD_GROUP_SLUG . "'")->fetchColumn();
    $ins = $pdo->prepare("INSERT INTO syc_categories (parent_id, name, description, slug, sort_order, is_active)
                          SELECT ?, c.name, CONCAT('공통 분류 ', c.id), c.slug, c.id, 1 FROM categories c
                           WHERE c.id = ? AND NOT EXISTS (SELECT 1 FROM syc_categories x WHERE x.slug = c.slug)");
    $get = $pdo->prepare('SELECT id FROM syc_categories WHERE slug = ? AND parent_id IS NOT NULL');
    $out = [];
    foreach ($need as $slug => $cid) {
        $ins->execute([$gid, $cid]);
        $get->execute([$slug]);
        $id = $get->fetchColumn();
        if ($id === false) { throw new RuntimeException("공통 분류 원본 분류를 만들지 못했습니다({$slug})."); }
        $out[$slug] = (int) $id;
    }
    return $out;
}

function syc_bulk_category_ids(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, slug FROM syc_categories WHERE parent_id IS NOT NULL') as $r) { $out[(string) $r['slug']] = (int) $r['id']; }
    return $out;
}

/** 임시 업로드 폴더(웹 밖). 하루 지난 파일은 지운다 */
function syc_bulk_stage_dir(): string
{
    $dir = rtrim(sys_get_temp_dir(), '/') . '/tomok_syc_bulk';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) { throw new RuntimeException('임시 폴더를 만들지 못했습니다.'); }
    foreach (glob($dir . '/*') ?: [] as $f) {
        if (is_file($f) && filemtime($f) < time() - 86400) { unlink($f); }
    }
    return $dir;
}

/* ─────────────────────────────────────────────────────────────────────────────
 * 업체 엑셀 자동 정리(사용자 결정 2026-11-23 — 양식에 맞추지 않은 업체 엑셀을 그대로 올림)
 *  ① 칸 맞추기: 머리글 '[칸 이름]'·칸 이름이 아니면 한글 이름(별칭)으로 짐작. 짐작한 칸은 앞 20행 값을 검사해
 *     맞지 않으면(예: 이미지 칸에 '사진 보기' 글자) 쓰지 않음. 관리자가 화면에서 고친 칸(manual)이 우선 — 화면이 업체별로 기억.
 *     가격 칸은 짐작하지 않는다(업체 '단가'가 매입가인지 판매가인지 모름 → 관리자가 직접 고름, P0-4 가격 저장 경로는 그대로).
 *  ② 분류 추천: 분류코드가 비어 있으면 업체 분류명(카테고리·중분류)·상품명을 고객 화면 분류(공통 분류 끝 단계) 이름과 비교.
 *     이름이 같으면 '확실', 아니면 '확인 필요'(가장 비슷한 분류), 비슷한 것도 없으면 '못 정함'(등록 불가 — 화면에서 고름).
 *     같은 업체 분류명(묶음)마다 한 번 정하고, 관리자가 고친 묶음(cats)이 우선.
 * ───────────────────────────────────────────────────────────────────────────── */

/** 칸 맞추기 별칭(정리한 글자 — syc_bulk_norm_text). 가격 칸(price_b2c·price_b2b·cost_price)은 일부러 없음 */
const SYC_BULK_HEADER_ALIASES = [
    'name'             => ['상품명', '제품명', '품명', '품목명', '자재명', '상품이름', '제품이름'],
    'brand'            => ['업체명', '제조사', '브랜드', '제조업체'],
    'spec'             => ['규격', '사양', '치수', '규격치수'],
    'spec_code'        => ['모델코드', '모델명', '모델'],
    'spec_option'      => ['옵션', '규격외정보', '규격외', '형식', '종류'],
    'unit'             => ['단위'],
    'weight_kg'        => ['중량', '중량kg', '무게', '무게kg', '단위중량', '개당중량'],
    'load_qty'         => ['상차수량', '상차', '적재수량', '상차량'],
    'description'      => ['설명', '상세설명', '상품설명', '제품설명'],
    'stock_qty'        => ['재고', '재고수량'],
    'external_id'      => ['품번', '상품코드', '제품코드', '품목코드', '상품번호', '출처id'],
    'source_url'       => ['상세페이지', '상품주소', '상세주소', '링크', 'url', '출처주소'],
    'image_thumb_url'  => ['썸네일', '사진', '이미지', '대표이미지', '썸네일이미지', '이미지주소', '사진주소', '이미지url'],
    'image_detail_url' => ['상세이미지', '상세사진'],
    'image_spec_url'   => ['규격이미지', '도면', '도면이미지'],
    'image_case_url'   => ['시공사례', '시공사례이미지', '시공사진'],
    'category_slug'    => ['분류코드', '카테고리코드'],
    'category_name'    => ['카테고리', '분류', '분류명', '소분류', '품목', '카테고리명'],
    'category_group'   => ['중분류'],
    'category_top'     => ['대분류'],
];

/** 분류 추천에만 쓰는 칸(저장 안 함) */
const SYC_BULK_AUTO_META_KEYS = ['category_group', 'category_top'];

/** 비교용 글자: 소문자, 글자·숫자만, '블럭' → '블록'. 순수 함수 */
function syc_bulk_norm_text(string $s): string
{
    $s = mb_strtolower(str_replace(['블럭', '휀스'], ['블록', '펜스'], $s));
    return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
}

/** 머리글 한 칸 → [칸 이름, 방법('exact'|'alias'|'')]. '[칸 이름]'·칸 이름이 먼저, 그다음 [] 앞 한글 이름의 별칭 */
function syc_bulk_header_guess(string $h): array
{
    $meta = array_merge(SYC_BULK_META_KEYS, SYC_BULK_AUTO_META_KEYS);
    $k = syc_bulk_header_key($h, null, $meta);
    if ($k !== '') { return [$k, 'exact']; }
    $label = syc_bulk_norm_text((string) preg_replace('/\[[^\]]*\]\s*$/', '', $h));
    if ($label === '') { return ['', '']; }
    foreach (SYC_BULK_HEADER_ALIASES as $key => $aliases) {
        if (in_array($label, $aliases, true)) { return [$key, 'alias']; }
    }
    return ['', ''];
}

/** 칸 맞추기에서 고를 수 있는 칸(출처 칸 제외 — 고른 업체로 정해짐) */
function syc_bulk_mappable_keys(): array
{
    return array_merge(array_values(array_diff(array_keys(syc_bulk_columns()), ['external_source'])), SYC_BULK_META_KEYS, SYC_BULK_AUTO_META_KEYS);
}

/** 짐작한 칸의 값 검사: 앞 행 값 중 절반 넘게 칸 규칙에 안 맞으면 false(그 칸은 쓰지 않음) */
function syc_bulk_samples_fit(string $key, array $values, array $catIds): bool
{
    $vals = array_values(array_filter(array_map(static fn($v) => trim((string) $v), $values), static fn($v) => $v !== ''));
    if (!$vals) { return true; }
    $bad = 0;
    foreach ($vals as $v) {
        $ok = match (true) {
            isset(SYC_BULK_IMAGE_COLUMNS[$key]) => syc_bulk_image_cell($key, $v)[1] === null,
            $key === 'source_url'               => (bool) preg_match('#^https?://#i', $v),
            $key === 'category_slug'            => isset($catIds[$v]),
            isset(syc_bulk_columns()[$key])     => syc_bulk_cell($key, $v)[1] === null,
            default                             => true,
        };
        if (!$ok) { $bad++; }
    }
    return $bad * 2 <= count($vals);
}

/**
 * 머리글 + 앞 행 → 칸 맞추기 결과(화면 표). manual = [머리글 글자 => 칸 이름 또는 ''(쓰지 않음)] 이 짐작보다 우선.
 * @return list<array{i:int, header:string, key:string, how:string, note:string}> how: exact|alias|manual|none
 */
function syc_bulk_columns_auto(array $head, array $samples, array $manual, array $catIds): array
{
    $allowed = syc_bulk_mappable_keys();
    $out = [];
    $used = [];
    foreach ($head as $i => $h) {
        $h = trim((string) $h);
        $note = '';
        if ($h !== '' && array_key_exists($h, $manual)) {
            $key = (string) $manual[$h];
            if ($key !== '' && !in_array($key, $allowed, true)) { throw new InvalidArgumentException("칸 맞추기 값이 올바르지 않습니다('{$key}')."); }
            if ($key !== '' && isset($used[$key])) { throw new InvalidArgumentException("'{$h}' 와 '{$used[$key]}' 를 같은 칸으로 골랐습니다. 하나만 고르세요."); }
            $how = 'manual';
        } else {
            [$key, $how] = $h === '' ? ['', ''] : syc_bulk_header_guess($h);
            if ($key !== '' && isset($used[$key])) { $note = "'{$used[$key]}' 와 같은 칸이라 쓰지 않음"; $key = ''; }
            elseif ($key !== '' && $how === 'alias' && !syc_bulk_samples_fit($key, array_column($samples, $i), $catIds)) { $note = '값이 이 칸 형식과 맞지 않아 쓰지 않음'; $key = ''; }
            if ($key === '') { $how = 'none'; }
        }
        if ($key !== '') { $used[$key] = $h; }
        $out[] = ['i' => (int) $i, 'header' => $h, 'key' => $key, 'how' => $key === '' && $how !== 'manual' ? 'none' : $how, 'note' => $note];
    }
    return $out;
}

/** 엑셀 머리글과 앞 20행(칸 짐작 검사용) */
function syc_bulk_read_head(string $file, string $ext): array
{
    $head = null; $samples = [];
    foreach (syc_bulk_iter_raw($file, $ext) as $raw) {
        if ($head === null) { $head = $raw; continue; }
        if (implode('', array_map(static fn($v) => trim((string) $v), $raw)) === '') { continue; }
        $samples[] = $raw;
        if (count($samples) >= 20) { break; }
    }
    if ($head === null) { throw new InvalidArgumentException('엑셀이 비어 있습니다.'); }
    return [$head, $samples];
}

/** 분류 추천 색인: 공통 분류(syc_bulk_std_categories) → 끝 단계 이름·중간 이름(정리한 글자) */
function syc_bulk_suggest_index(array $std): array
{
    $idx = [];
    foreach ($std as $slug => $c) {
        $parts = array_map('trim', explode('>', (string) $c['path']));
        $idx[] = ['slug' => (string) $slug, 'leaf' => syc_bulk_norm_text((string) end($parts)),
                  'mid' => syc_bulk_norm_text(count($parts) > 2 ? $parts[count($parts) - 2] : ''), 'path' => (string) $c['path']];
    }
    return $idx;
}

/** 두 글자 묶음(bigram) 유사도 0~1. 순수 함수 */
function syc_bulk_dice(string $a, string $b): float
{
    $bg = static function (string $s): array {
        $c = mb_str_split($s); $o = [];
        for ($i = 0, $n = count($c) - 1; $i < $n; $i++) { $k = $c[$i] . $c[$i + 1]; $o[$k] = ($o[$k] ?? 0) + 1; }
        return $o;
    };
    $x = $bg($a); $y = $bg($b);
    $tot = array_sum($x) + array_sum($y);
    if ($tot === 0) { return $a !== '' && $a === $b ? 1.0 : 0.0; }
    $hit = 0;
    foreach ($x as $k => $n) { $hit += min($n, $y[$k] ?? 0); }
    return 2 * $hit / $tot;
}

/**
 * 업체 분류명·중분류·상품명 → 고객 화면 분류 추천. 순수 함수.
 * @return array{slug:?string, sure:bool} sure = 이름이 같음(확실). slug null = 비슷한 분류 없음
 */
function syc_bulk_suggest_category(string $cat, string $grp, string $name, array $index): array
{
    $c = syc_bulk_norm_text($cat); $g = syc_bulk_norm_text($grp); $n = syc_bulk_norm_text($name);
    $best = null; $bestScore = 0.0; $sure = false;
    foreach ($index as $e) {
        $leaf = $e['leaf'];
        if ($leaf === '') { continue; }
        $midHit = $g !== '' && $e['mid'] !== '' && ($g === $e['mid'] || str_contains($g, $e['mid']) || str_contains($e['mid'], $g));
        if (($c !== '' && $c === $leaf) || ($c === '' && $n === $leaf)) { $s = 100.0; }
        elseif ($n !== '' && $n === $leaf) { $s = 90.0; }
        elseif (mb_strlen($leaf) >= 2 && (($c !== '' && str_contains($c, $leaf)) || ($n !== '' && str_contains($n, $leaf)))) { $s = 60.0 + mb_strlen($leaf); }
        elseif ($c !== '' && mb_strlen($c) >= 2 && str_contains($leaf, $c)) { $s = 55.0 + mb_strlen($c); }
        else { $s = 50.0 * max($c !== '' ? syc_bulk_dice($c, $leaf) : 0.0, $n !== '' ? syc_bulk_dice($n, $leaf) : 0.0); }
        if ($midHit) { $s += 5.0; }
        if ($s > $bestScore) { $bestScore = $s; $best = $e['slug']; $sure = $s >= 100.0; }
        elseif ($s === $bestScore && $s >= 100.0) { $sure = false; }   // 이름이 같은 분류가 둘(중분류도 같음) → 확인 필요
    }
    return $bestScore < 15.0 ? ['slug' => null, 'sure' => false] : ['slug' => $best, 'sure' => $sure];
}

/** 분류 묶음 열쇠: 업체 분류명(+중분류), 없으면 상품명 */
function syc_bulk_cat_group_key(string $cat, string $grp, string $name): string
{
    $cat = trim($cat); $grp = trim($grp);
    return $cat !== '' ? ($grp !== '' ? $grp . ' › ' . $cat : $cat) : ($grp !== '' ? $grp . ' › ' . trim($name) : trim($name));
}
