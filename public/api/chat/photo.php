<?php
declare(strict_types=1);
/**
 * GET /api/chat/photo.php?sid={상담 키}&k={사진 키}   보관한 비교견적 사진(표 부분, JPEG) 보기 — 12-09 마스터님 결정
 *
 * 인증: 로그인 회원 본인의 빠른 상담 대화(ai_sessions.user_id)만. 비교견적은 회원 전용이라 비회원 사진은 없다.
 * 검증: 사진 키 형식 + 그 상담 키의 사진인지(파일 이름 앞부분 = 상담 키 해시, app/chat_photo.php). 실패는 모두 404.
 */

require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/auth.php';
require __DIR__ . '/../../../app/chat_photo.php';

function chat_photo_not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'Not found';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    exit;
}
$user = current_user();
$uid  = isset($user['id']) ? (int) $user['id'] : 0;
$sid  = (string) ($_GET['sid'] ?? '');
$key  = (string) ($_GET['k'] ?? '');
if ($uid <= 0 || !preg_match('/^qc[a-zA-Z0-9_-]{1,62}$/', $sid) || !chat_photo_key_ok($key, $sid)) {
    chat_photo_not_found();
}
$pdo = db();
if (!$pdo) {
    chat_photo_not_found();
}
$st = $pdo->prepare('SELECT 1 FROM ai_sessions WHERE session_key = :sid AND user_id = :uid LIMIT 1');
$st->execute(['sid' => $sid, 'uid' => $uid]);
$file = chat_photo_path($key);
if ($st->fetchColumn() === false || !is_file($file)) {
    chat_photo_not_found();
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . (string) filesize($file));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($file);
