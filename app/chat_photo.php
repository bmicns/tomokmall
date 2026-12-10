<?php
declare(strict_types=1);
/**
 * 비교견적 사진 보관 (마스터님 결정 2026-12-09 — 이전 대화를 다시 열어도 보낸 견적서 사진이 보이게)
 *
 * - 대상: AI 빠른 상담 '비교견적 해보기'로 로그인 회원이 보낸 견적서 사진(품목을 읽은 경우만). 비회원·사진 담기(A10)는 저장하지 않음.
 * - 무엇을: CLOVA 가 찾은 **표 부분만** 잘라(상호·연락처가 많은 머리·아래 부분 제외 — 종이 전체가 표로 잡히면 머리글 줄부터),
 *   표 안의 전화·이메일·사업자번호 모양 글자는 흰색으로 가리고, 긴 변 1200px JPEG 로 줄여 저장.
 *   표를 찾지 못한 사진은 저장하지 않는다(이전 대화에는 빈 사진 자리).
 * - 어디에: 웹루트 밖 /app/storage/chat-photos/<상담 키 해시 16자>-<무작위 16자>.jpg — DB 구조 변경 없음.
 *   상담 기록(chat_logs.events_json)에는 {type:'photo_ref', key} 만 남김. 보기는 본인 확인 후 /api/chat/photo.php 로만.
 * - 지우기: 저장 후 1년(상담 로그 보관 기간 CHAT_LOG_KEEP_DAYS, 상담 기록 정리 때 함께), 회원 탈퇴 때 그 회원 대화의 사진 전부.
 *
 * 시작: 처리방침 개정 시행일(CHAT_PHOTO_FROM) 부터 — 그 전에 보낸 사진은 보관하지 않음.
 *
 * 함수:
 *  chat_photo_table_box()  — CLOVA 응답 → 보관할 품목 표 사각형 (순수 함수)
 *  chat_photo_mask_boxes() — CLOVA 응답 → 가릴 글자(전화·이메일 모양) 자리 (순수 함수, quick_photo_scrub 기준)
 *  chat_photo_crop_rect()  — 표 사각형 + 여백 → 사진 안 자를 영역 (순수 함수)
 *  chat_photo_key_ok()     — 사진 키 형식·상담 키와 짝 확인 (순수 함수)
 *  chat_photo_save()       — 자르고 줄여 저장 → 키(실패·표 없음은 null)
 *  chat_photo_path()       — 키 → 파일 경로
 *  chat_photo_delete_sessions() — 상담 키 목록의 사진 삭제(탈퇴)
 *  chat_photo_purge()      — 보관 기간 지난 사진 삭제
 */

const CHAT_PHOTO_DIR      = __DIR__ . '/storage/chat-photos';
const CHAT_PHOTO_FROM     = '2026-12-10';   // 처리방침 개정 시행일(12-10 공지·시행, 마스터님 12-10 결정) — 이날부터 보관
const CHAT_PHOTO_MAX_SIDE = 1200;   // 크게 보기에서 글자가 읽히는 크기
const CHAT_PHOTO_QUALITY  = 75;
const CHAT_PHOTO_MARGIN   = 0.02;   // 표 바깥 여백(사진 크기의 2%) — 표 테두리가 잘리지 않게

/** 상담 키 → 사진 이름 앞부분(상담 키는 파일 이름에 그대로 쓰지 않음) */
function chat_photo_prefix(string $sid): string
{
    return substr(hash('sha256', 'chat-photo|' . $sid), 0, 16);
}

/** 사진 키 형식 + 이 상담 키의 사진인지 (순수 함수) */
function chat_photo_key_ok(string $key, string $sid): bool
{
    return (bool) preg_match('/^[0-9a-f]{16}-[0-9a-f]{16}$/', $key) && $sid !== '' && str_starts_with($key, chat_photo_prefix($sid) . '-');
}

function chat_photo_path(string $key): string
{
    return CHAT_PHOTO_DIR . '/' . $key . '.jpg';
}

/** 꼭짓점 목록 → [x0, y0, x1, y1] (숫자가 아닌 점은 건너뜀, 없으면 null) */
function chat_photo_poly_box(array $vertices): ?array
{
    $x0 = $y0 = INF;
    $x1 = $y1 = -INF;
    foreach ($vertices as $v) {
        if (!is_array($v) || !is_numeric($v['x'] ?? null) || !is_numeric($v['y'] ?? null)) { continue; }
        $x0 = min($x0, (float) $v['x']); $y0 = min($y0, (float) $v['y']);
        $x1 = max($x1, (float) $v['x']); $y1 = max($y1, (float) $v['y']);
    }
    return ($x1 > $x0 && $y1 > $y0) ? [$x0, $y0, $x1, $y1] : null;
}

/**
 * CLOVA OCR 응답 JSON → 보관할 품목 표 사각형 [x0, y0, x1, y1]. 표가 없으면 null (순수 함수)
 * - 표가 여러 개면 모두 감싸는 사각형. 표 테두리가 없으면 칸 테두리로.
 * - 줄 친 종이처럼 종이 전체가 표로 잡히면 머리글 줄(품명·규격·수량·단가…)부터 숫자가 있는 마지막 줄까지만(상호·연락처 줄 빼기)
 * @return array{0:float,1:float,2:float,3:float}|null
 */
function chat_photo_table_box(string $clovaJson): ?array
{
    $d = json_decode($clovaJson, true);
    $img = is_array($d) ? ($d['images'][0] ?? null) : null;
    if (!is_array($img)) { return null; }
    $all = null;
    foreach ((array) ($img['tables'] ?? []) as $t) {
        $rows = [];   // 줄 번호 → [글, 위, 아래]
        $cellVs = [];
        foreach ((array) ($t['cells'] ?? []) as $c) {
            $cb = chat_photo_poly_box((array) ($c['boundingPoly']['vertices'] ?? []));
            if ($cb === null) { continue; }
            $cellVs[] = ['x' => $cb[0], 'y' => $cb[1]];
            $cellVs[] = ['x' => $cb[2], 'y' => $cb[3]];
            $words = [];
            foreach ((array) ($c['cellTextLines'] ?? []) as $ln) {
                foreach ((array) ($ln['cellWords'] ?? []) as $w) { $words[] = (string) ($w['inferText'] ?? ''); }
            }
            $r = (int) ($c['rowIndex'] ?? 0);
            $rows[$r] ??= ['', INF, -INF];
            $rows[$r][0] .= ' ' . implode(' ', $words);
            $rows[$r][1] = min($rows[$r][1], $cb[1]);
            $rows[$r][2] = max($rows[$r][2], $cb[3]);
        }
        $box = chat_photo_poly_box((array) ($t['boundingPoly']['vertices'] ?? [])) ?? chat_photo_poly_box($cellVs);
        if ($box === null) { continue; }
        ksort($rows);
        $head = null;
        $last = null;
        foreach ($rows as $r => $row) {
            if ($head === null && preg_match('/품\s*명|품\s*목|규\s*격|수\s*량|단\s*가/u', $row[0])) { $head = $r; }
            if ($head !== null && preg_match('/\d/', $row[0])) { $last = $r; }
        }
        if ($head !== null && $last !== null) {
            $top = INF;
            $bottom = -INF;
            foreach ($rows as $r => $row) {
                if ($r >= $head && $r <= $last) { $top = min($top, $row[1]); $bottom = max($bottom, $row[2]); }
            }
            if ($bottom > $top) { $box = [$box[0], max($box[1], $top), $box[2], min($box[3], $bottom)]; }
        }
        $all = $all === null ? $box : [min($all[0], $box[0]), min($all[1], $box[1]), max($all[2], $box[2]), max($all[3], $box[3])];
    }
    return $all;
}

/**
 * CLOVA OCR 응답 JSON → 가릴 글자 자리(전화·팩스·이메일·사업자번호 모양) 사각형 목록 (순수 함수)
 * @return list<array{0:float,1:float,2:float,3:float}>
 */
function chat_photo_mask_boxes(string $clovaJson): array
{
    $d = json_decode($clovaJson, true);
    $img = is_array($d) ? ($d['images'][0] ?? null) : null;
    $out = [];
    foreach ((array) (is_array($img) ? ($img['fields'] ?? []) : []) as $f) {
        $txt = (string) ($f['inferText'] ?? '');
        if ($txt === '' || quick_photo_scrub($txt) === trim($txt)) { continue; }   // 지울 모양이 없는 글
        $b = chat_photo_poly_box((array) ($f['boundingPoly']['vertices'] ?? []));
        if ($b !== null) { $out[] = $b; }
    }
    return $out;
}

/**
 * 표 사각형 + 여백 → 사진 안 자를 영역 [x, y, w, h] (정수, 사진 밖으로 나가지 않음). 너무 작으면 null (순수 함수)
 * @param array{0:float,1:float,2:float,3:float} $box
 * @return array{x:int,y:int,width:int,height:int}|null
 */
function chat_photo_crop_rect(array $box, int $imgW, int $imgH): ?array
{
    $mx = (int) round($imgW * CHAT_PHOTO_MARGIN);
    $my = (int) round($imgH * CHAT_PHOTO_MARGIN);
    $x0 = max(0, (int) floor($box[0]) - $mx);
    $y0 = max(0, (int) floor($box[1]) - $my);
    $x1 = min($imgW, (int) ceil($box[2]) + $mx);
    $y1 = min($imgH, (int) ceil($box[3]) + $my);
    if ($x1 - $x0 < 40 || $y1 - $y0 < 40) { return null; }
    return ['x' => $x0, 'y' => $y0, 'width' => $x1 - $x0, 'height' => $y1 - $y0];
}

/** 처리방침 시행일(한국 날짜)이 됐는지 */
function chat_photo_started(?int $now = null): bool
{
    $d = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Asia/Seoul'))->format('Y-m-d');
    return $d >= CHAT_PHOTO_FROM;
}

/** 마지막 chat_photo_save 가 저장하지 못한 까닭(저장했으면 '') — 실패 기록용(12-10, 운영에서 사진이 저장되지 않아 원인 확인) */
function chat_photo_why(?string $set = null): string
{
    static $why = '';
    if ($set !== null) { $why = $set; }
    return $why;
}

/** 사진 바이트 + 표 사각형(+ 가릴 글자 자리) → 표 부분만 잘라 줄여 저장. 저장한 키(표 없음·GD 없음·실패 = null, 까닭은 chat_photo_why()) */
function chat_photo_save(string $bytes, ?array $box, string $sid, ?int $now = null, array $masks = []): ?string
{
    chat_photo_why('');
    if ($box === null) { chat_photo_why('표를 찾지 못함'); return null; }
    if ($sid === '') { chat_photo_why('상담 키 없음'); return null; }
    if (!function_exists('imagecreatefromstring')) { chat_photo_why('서버에 GD(사진 처리 기능) 없음'); return null; }
    if (!chat_photo_started($now)) { chat_photo_why('시행일 전'); return null; }
    try {
        $im = @imagecreatefromstring($bytes);
        if ($im === false) { chat_photo_why('사진을 열지 못함(' . strlen($bytes) . '바이트)'); return null; }
        $white = imagecolorallocate($im, 255, 255, 255);
        foreach ($masks as $m) {   // 표 안의 전화·이메일 모양은 흰색으로 가림
            imagefilledrectangle($im, (int) floor($m[0]) - 2, (int) floor($m[1]) - 2, (int) ceil($m[2]) + 2, (int) ceil($m[3]) + 2, $white);
        }
        $rect = chat_photo_crop_rect($box, imagesx($im), imagesy($im));
        $cut = $rect ? imagecrop($im, $rect) : false;
        imagedestroy($im);
        if ($cut === false) { chat_photo_why('표 부분을 자르지 못함'); return null; }
        $w = imagesx($cut);
        $h = imagesy($cut);
        $scale = min(1.0, CHAT_PHOTO_MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        // 흰 바탕 새 사진에 줄여 옮김(PNG 투명 부분은 흰색). imagescale 은 운영 GD 에서 실패해(12-10 ai-fail.log '사진을 줄이지 못함')
        // 어느 GD 에서나 되는 imagecopyresampled 로 바꿈
        $out = imagecreatetruecolor($nw, $nh);
        if ($out === false) { imagedestroy($cut); chat_photo_why('사진을 줄이지 못함(새 사진)'); return null; }
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        $moved = imagecopyresampled($out, $cut, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($cut);
        if (!$moved) { imagedestroy($out); chat_photo_why('사진을 줄이지 못함'); return null; }
        if (!is_dir(CHAT_PHOTO_DIR) && !mkdir(CHAT_PHOTO_DIR, 0755, true) && !is_dir(CHAT_PHOTO_DIR)) {
            imagedestroy($out);
            error_log('chat photo: 폴더를 만들 수 없음');
            chat_photo_why('저장 폴더를 만들지 못함');
            return null;
        }
        $key = chat_photo_prefix($sid) . '-' . bin2hex(random_bytes(8));
        $ok = imagejpeg($out, chat_photo_path($key), CHAT_PHOTO_QUALITY);
        imagedestroy($out);
        if (!$ok) { chat_photo_why('파일을 쓰지 못함'); }
        return $ok ? $key : null;
    } catch (\Throwable $e) {
        error_log('chat photo save: ' . $e->getMessage());
        chat_photo_why('오류: ' . mb_substr($e->getMessage(), 0, 120));
        return null;
    }
}

/** 상담 키 목록의 사진 모두 삭제(회원 탈퇴) — 지운 개수 */
function chat_photo_delete_sessions(array $sids): int
{
    $n = 0;
    foreach ($sids as $sid) {
        if (!is_string($sid) || $sid === '') { continue; }
        foreach (glob(CHAT_PHOTO_DIR . '/' . chat_photo_prefix($sid) . '-*.jpg') ?: [] as $f) {
            if (unlink($f)) { $n++; }
        }
    }
    return $n;
}

/** 보관 기간($days) 지난 사진 삭제 — 한 번에 최대 $max 개 */
function chat_photo_purge(int $days, int $max = 200): int
{
    if (!is_dir(CHAT_PHOTO_DIR)) { return 0; }
    $limit = time() - $days * 86400;
    $n = 0;
    foreach (glob(CHAT_PHOTO_DIR . '/*.jpg') ?: [] as $f) {
        if ($n >= $max) { break; }
        $t = filemtime($f);
        if ($t !== false && $t < $limit && unlink($f)) { $n++; }
    }
    return $n;
}
