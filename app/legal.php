<?php
declare(strict_types=1);
/**
 * 이용약관·개인정보 처리방침 본문 끼워 넣기(embed)
 *
 * 책임: /terms.php?embed=1·/privacy.php?embed=1 이 사이트 머리·꼬리 없이 본문 조각만 내보내게 한다.
 *       회원가입 창(app/layout.php #modal-register)이 열릴 때 이 조각을 불러와 스크롤 칸에 보여 준다
 *       — 회원가입 2안(케이토목 방식, 사용자 결정 2026-11-30). 본문은 한 곳(각 페이지 파일)에만 둔다.
 * 금지: 본문 문구를 여기서 바꾸지 않는다(페이지 파일이 원본).
 */

/** ?embed=1 로 불렀는지 */
function legal_embed_requested(): bool
{
    return ($_GET['embed'] ?? '') === '1';
}

/** 조각 출력 시작 — 페이지 파일의 render_header() 대신 부른다 */
function legal_embed_begin(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');   // 조각 주소가 검색에 따로 잡히지 않게
    ob_start();
}

/**
 * 조각 출력 끝 — 페이지 파일의 render_footer() 대신 부른다.
 * 페이지용 머리(제목·시행일 줄·목차)와 감싸는 article 을 빼고, id 를 지운다
 * (처리방침 페이지에서 가입 창을 열어도 같은 id 가 두 번 생기지 않게).
 */
function legal_embed_end(): void
{
    $html = (string) ob_get_clean();
    echo legal_embed_fragment($html);
}

/** 페이지 본문 HTML → 가입 창용 조각(순수 함수 — tests/legal_embed.test.php) */
function legal_embed_fragment(string $html): string
{
    $html = (string) preg_replace('~<article\b[^>]*>|</article>~i', '', $html);
    $html = (string) preg_replace('~<h1\b[^>]*>.*?</h1>~is', '', $html);
    $html = (string) preg_replace('~<p class="legal-meta">.*?</p>~is', '', $html);
    $html = (string) preg_replace('~<nav class="legal-toc"[^>]*>.*?</nav>~is', '', $html);
    $html = (string) preg_replace('~\s(id)="[^"]*"~i', '', $html);
    return trim($html) . "\n";
}
