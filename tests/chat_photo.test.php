<?php
declare(strict_types=1);
/**
 * 비교견적 사진 보관(마스터님 결정 2026-12-09, app/chat_photo.php) 테스트 — DB 불필요.
 *
 * 확인: 표 테두리 찾기(여러 표·칸 테두리), 자를 영역(여백·사진 밖 안 나감), 사진 키 형식·상담 키 짝,
 *       처리방침 시행일 전에는 보관 안 함, 표 부분만 잘라 1200px 이하 JPEG 저장, 표 없으면 저장 안 함, 탈퇴·기간 지난 사진 삭제.
 * 테스트가 만든 파일: app/storage/chat-photos 의 시험 사진 — 끝에 지운다.
 * 실행: php tests/chat_photo.test.php
 */
require __DIR__ . '/../app/quick_photo.php';
require __DIR__ . '/../app/chat_photo.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond, $detail = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; }
    else       { $fail++; echo "  ✗ {$name}" . ($detail !== null ? '  — ' . mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 300) : '') . "\n"; }
}
$poly = fn(array $p) => ['vertices' => array_map(fn($v) => ['x' => $v[0], 'y' => $v[1]], $p)];
$clova = fn(array $tables) => json_encode(['images' => [['inferResult' => 'SUCCESS', 'tables' => $tables]]]);

echo "[표 테두리]\n";
ok('표 하나 → 테두리', chat_photo_table_box($clova([['boundingPoly' => $poly([[100, 200], [900, 205], [898, 700], [102, 698]])]])) === [100.0, 200.0, 900.0, 700.0]);
ok('표 여럿 → 모두 감쌈', chat_photo_table_box($clova([
    ['boundingPoly' => $poly([[100, 200], [500, 200], [500, 400], [100, 400]])],
    ['boundingPoly' => $poly([[80, 600], [700, 600], [700, 900], [80, 900]])],
])) === [80.0, 200.0, 700.0, 900.0]);
ok('표 테두리 없으면 칸 테두리로', chat_photo_table_box($clova([['cells' => [
    ['boundingPoly' => $poly([[10, 20], [60, 20], [60, 40], [10, 40]])],
    ['boundingPoly' => $poly([[60, 20], [300, 20], [300, 90], [60, 90]])],
]]])) === [10.0, 20.0, 300.0, 90.0]);
$cell = fn(int $r, array $box, string $txt) => ['rowIndex' => $r, 'boundingPoly' => ['vertices' => [['x' => $box[0], 'y' => $box[1]], ['x' => $box[2], 'y' => $box[3]]]],
    'cellTextLines' => [['cellWords' => [['inferText' => $txt]]]]];
ok('종이 전체가 표면 머리글 줄(품명)부터 숫자 있는 마지막 줄까지', chat_photo_table_box($clova([['boundingPoly' => $poly([[50, 50], [1600, 50], [1600, 1350], [50, 1350]]),
    'cells' => [$cell(0, [50, 50, 1600, 150], '견적서'), $cell(1, [50, 150, 1600, 250], '○○자재 010-0000-0000'), $cell(2, [50, 250, 1600, 330], '품명 규격 수량'),
                $cell(3, [50, 330, 1600, 420], '그레이팅 300*1000 20개'), $cell(4, [50, 420, 1600, 500], '측구수로관 15본'), $cell(5, [50, 500, 1600, 600], '납품 일정은 전화 주세요')]]])) === [50.0, 250.0, 1600.0, 500.0]);
ok('표 없음·이상한 글 → null', chat_photo_table_box($clova([])) === null && chat_photo_table_box('x') === null && chat_photo_table_box('{"images":[]}') === null);

echo "[가릴 글자]\n";
$fields = json_encode(['images' => [['fields' => [
    ['inferText' => '010-1234-5678', 'boundingPoly' => $poly([[300, 420], [500, 420], [500, 450], [300, 450]])],
    ['inferText' => 'a@b.co.kr', 'boundingPoly' => $poly([[10, 10], [90, 10], [90, 30], [10, 30]])],
    ['inferText' => '300*1000*50', 'boundingPoly' => $poly([[600, 600], [700, 600], [700, 630], [600, 630]])],
    ['inferText' => '1,960,000', 'boundingPoly' => $poly([[800, 600], [900, 600], [900, 630], [800, 630]])],
]]]]);
ok('전화·이메일 모양만 가림(규격·금액은 그대로)', chat_photo_mask_boxes($fields) === [[300.0, 420.0, 500.0, 450.0], [10.0, 10.0, 90.0, 30.0]], chat_photo_mask_boxes($fields));

echo "[자를 영역]\n";
ok('여백 2% 더함', chat_photo_crop_rect([100.0, 200.0, 900.0, 700.0], 1000, 1500) === ['x' => 80, 'y' => 170, 'width' => 840, 'height' => 560]);
ok('사진 밖으로 안 나감', chat_photo_crop_rect([0.0, 0.0, 1000.0, 1500.0], 1000, 1500) === ['x' => 0, 'y' => 0, 'width' => 1000, 'height' => 1500]);
ok('너무 작으면 null', chat_photo_crop_rect([10.0, 10.0, 12.0, 12.0], 100, 100) === null);

echo "[사진 키]\n";
$sid = 'qc' . bin2hex(random_bytes(15));
$k = chat_photo_prefix($sid) . '-' . bin2hex(random_bytes(8));
ok('이 상담 키의 사진 키 통과', chat_photo_key_ok($k, $sid));
ok('다른 상담 키·형식 다름·경로 문자 거부', !chat_photo_key_ok($k, $sid . 'x') && !chat_photo_key_ok('../' . $k, $sid) && !chat_photo_key_ok(strtoupper($k), $sid) && !chat_photo_key_ok($k, ''));
ok('파일 이름에 상담 키가 그대로 들어가지 않음', !str_contains(chat_photo_path($k), $sid));

echo "[시행일]\n";
$kst = fn(string $d) => (new DateTimeImmutable($d, new DateTimeZone('Asia/Seoul')))->getTimestamp();
ok('12-09 23:59(한국) 전 = 보관 안 함, 12-10 00:00 = 보관', !chat_photo_started($kst('2026-12-09 23:59:59')) && chat_photo_started($kst('2026-12-10 00:00:00')));

echo "[저장]\n";
if (!function_exists('imagecreatetruecolor')) {
    echo "  - GD 없음: 저장 시험 건너뜀\n";
} else {
    $im = imagecreatetruecolor(1600, 1200);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imagefilledrectangle($im, 300, 400, 1300, 900, imagecolorallocate($im, 0, 0, 0));   // 표 자리
    ob_start(); imagepng($im); $png = (string) ob_get_clean();
    imagedestroy($im);
    $box = [300.0, 400.0, 1300.0, 900.0];
    $after = $kst('2026-12-10 09:00:00');
    ok('시행일 전에는 저장 안 함', chat_photo_save($png, $box, $sid, $kst('2026-12-09 09:00:00')) === null);
    ok('저장 못 한 까닭: 시행일 전', chat_photo_why() === '시행일 전');
    ok('저장 못 한 까닭: 표 없음', chat_photo_save($png, null, $sid, $after) === null && chat_photo_why() === '표를 찾지 못함');
    ok('저장 못 한 까닭: 깨진 사진', chat_photo_save('xx', $box, $sid, $after) === null && str_starts_with(chat_photo_why(), '사진을 열지 못함'));
    ok('표 없으면 저장 안 함', chat_photo_save($png, null, $sid, $after) === null);
    $key = chat_photo_save($png, $box, $sid, $after);
    ok('저장 → 이 상담 키의 사진 키', is_string($key) && chat_photo_key_ok($key, $sid), $key);
    $info = $key ? getimagesize(chat_photo_path($key)) : false;
    // 자른 영역 = 1000+64 × 500+48 → 긴 변 1064 ≤ 1200 그대로
    $keyM = chat_photo_save($png, $box, $sid, $after, [[400.0, 450.0, 600.0, 500.0]]);
    $mi = $keyM ? imagecreatefromjpeg(chat_photo_path($keyM)) : false;
    // 가린 자리(400,450) → 자른 사진 안 (400-268, 450-376) 은 흰색(검은 표 자리였음)
    $rgb = $mi ? imagecolorat($mi, 400 - 268 + 50, 450 - 376 + 20) : 0;
    ok('가릴 자리는 흰색', $mi && (($rgb >> 16) & 255) > 230, dechex($rgb));
    if ($keyM) { unlink(chat_photo_path($keyM)); }
    ok('표 부분만(여백 포함) JPEG', is_array($info) && $info['mime'] === 'image/jpeg' && $info[0] === 1064 && $info[1] === 548, $info);
    $big = imagecreatetruecolor(3000, 2000);
    ob_start(); imagejpeg($big); $jpg = (string) ob_get_clean();
    imagedestroy($big);
    $key2 = chat_photo_save($jpg, [0.0, 0.0, 3000.0, 2000.0], $sid, $after);
    $info2 = $key2 ? getimagesize(chat_photo_path($key2)) : false;
    ok('큰 표는 긴 변 1200 으로 줄임', is_array($info2) && max($info2[0], $info2[1]) === 1200, $info2);
    $pal = imagecreate(2400, 1000);   // 팔레트 PNG(화면 캡처에 흔함)도 줄여 저장 — 12-10 운영 '사진을 줄이지 못함' 뒤 imagecopyresampled 로
    imagecolorallocate($pal, 255, 255, 255);
    ob_start(); imagepng($pal); $palPng = (string) ob_get_clean();
    imagedestroy($pal);
    $keyP = chat_photo_save($palPng, [0.0, 0.0, 2400.0, 1000.0], $sid, $after);
    $infoP = $keyP ? getimagesize(chat_photo_path($keyP)) : false;
    ok('팔레트 PNG 도 줄여 JPEG 저장', is_array($infoP) && $infoP[0] === 1200 && $infoP['mime'] === 'image/jpeg', [$infoP, chat_photo_why()]);
    if ($keyP) { unlink(chat_photo_path($keyP)); }
    $sid2 = 'qc' . bin2hex(random_bytes(15));
    $key3 = chat_photo_save($png, $box, $sid2, $after);
    ok('탈퇴: 그 회원 대화의 사진만 삭제', chat_photo_delete_sessions([$sid]) === 2 && !is_file(chat_photo_path((string) $key)) && is_file(chat_photo_path((string) $key3)));
    touch(chat_photo_path((string) $key3), time() - 366 * 86400);
    ok('1년 지난 사진 정리', chat_photo_purge(365) >= 1 && !is_file(chat_photo_path((string) $key3)));
    @rmdir(CHAT_PHOTO_DIR);
    @rmdir(dirname(CHAT_PHOTO_DIR));
}

echo "\n결과: {$pass} 통과, {$fail} 실패\n";
exit($fail ? 1 : 0);
