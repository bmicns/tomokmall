<?php
declare(strict_types=1);
/**
 * 회원가입 창 약관·처리방침 본문 조각(app/legal.php, 회원가입 2안 — 사용자 결정 2026-11-30) 테스트 — DB 불필요.
 *
 * 확인:
 *  - legal_embed_fragment(): article·제목·시행일 줄·목차를 빼고 id 를 지움(가입 창에서 id 중복 방지), 본문은 그대로
 *  - /terms.php?embed=1·/privacy.php?embed=1 출력: 사이트 머리·꼬리 없이 본문(제1장·제1조…), 목차·id 없음
 * 실행: php tests/legal_embed.test.php
 */
require __DIR__ . '/../app/legal.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$name}\n"; } else { $fail++; echo "  ✗ {$name}\n"; }
}

echo "legal_embed_fragment\n";
$src = '<article class="legal-page"><h1 class="legal-title">이용약관</h1><p class="legal-meta">시행일 · <a href="/privacy.php">보기</a></p>'
     . '<nav class="legal-toc" aria-label="목차"><ol><li><a href="#t1">제1장</a></li></ol></nav>'
     . '<h2 id="t1">제1장 총칙</h2><p>본문 <a href="/privacy.php">처리방침</a></p><div class="legal-table-wrap"><table class="legal-table"><tr><th scope="col">구분</th></tr></table></div></article>';
$out = legal_embed_fragment($src);
ok('article 없음', stripos($out, '<article') === false && stripos($out, '</article>') === false);
ok('페이지 제목(h1) 없음', stripos($out, '<h1') === false);
ok('시행일 줄 없음', strpos($out, 'legal-meta') === false);
ok('목차 없음', strpos($out, 'legal-toc') === false);
ok('id 없음', !preg_match('/\sid="/', $out));
ok('본문 제목·문단·표·링크 그대로', strpos($out, '<h2>제1장 총칙</h2>') !== false && strpos($out, '<a href="/privacy.php">처리방침</a>') !== false && strpos($out, 'legal-table') !== false && strpos($out, 'scope="col"') !== false);

foreach ([['terms.php', '제1조 (목적)'], ['privacy.php', '제1조 처리하는 개인정보의 항목과 처리 목적']] as [$page, $needle]) {
    echo "{$page}?embed=1\n";
    $php = escapeshellarg(PHP_BINARY);
    $dir = escapeshellarg(realpath(__DIR__ . '/../public'));
    $code = escapeshellarg('$_GET["embed"]="1"; $_SERVER["REQUEST_METHOD"]="GET"; include "' . $page . '";');
    $html = (string) shell_exec("cd {$dir} && {$php} -r {$code} 2>/dev/null");
    ok('본문 있음', strpos($html, $needle) !== false);
    ok('사이트 머리·꼬리 없음', stripos($html, '<html') === false && stripos($html, '<header') === false && stripos($html, '<footer') === false);
    ok('목차·id 없음', strpos($html, 'legal-toc') === false && !preg_match('/\sid="/', $html));
}

echo "\n결과: {$pass} 통과, {$fail} 실패\n";
exit($fail > 0 ? 1 : 0);
