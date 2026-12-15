<?php
declare(strict_types=1);
/**
 * 서버 PDF 만들기(dompdf — 마스터님 12-15 결정 A안): 발주서·배송의뢰서 팩스, 견적서 PDF 저장이 같은 HTML 을 쓴다.
 * - 글꼴: app/fonts/Paperlogy-*.ttf(사이트 글꼴 woff2 를 TTF 로 바꾼 것, OFL) — 문서에 쓰는 글자만 PDF 에 넣음(subset)
 * - 글꼴 캐시: app/cache/dompdf(처음 만들 때 자동 생성, 쓰기 권한 필요)
 * - 외부 주소(http) 읽기 끔, 읽을 수 있는 파일은 app/fonts 안만
 */

require_once __DIR__ . '/vendor/autoload.php';

/**
 * PDF 용 <head> 추가분: @font-face(파일 경로 — 화면용 /assets/fonts.css 대신) + 쪽 여백.
 * 문서 HTML(.doc = 794px 폭 + 안쪽 여백 48px, 화면 기준)을 dompdf 에서는 @page 여백 48px·폭 자동으로 바꿔 A4 한 장에 맞춘다
 * (dompdf 는 box-sizing 을 무시해 폭이 넘침). 띄어쓰기 없는 한글 긴 이름은 칸 안에서 줄바꿈. 표는 auto 배치(고정 배치에서 칸 폭이 어긋남).
 */
function pdf_head(): string
{
    $dir = __DIR__ . '/fonts';
    $css = '';
    foreach ([400 => '4Regular', 600 => '6SemiBold', 700 => '7Bold'] as $w => $f) {
        $css .= "@font-face{font-family:'Paperlogy';font-style:normal;font-weight:{$w};src:url('{$dir}/Paperlogy-{$f}.ttf') format('truetype')}";
    }
    $css .= '@page{size:A4;margin:48px}body{margin:0}.doc{width:auto;min-height:0;padding:0}td,th{word-wrap:break-word}.tb,.two{table-layout:auto}.two td.col{width:341px}.two td.gap{width:16px}.leg td{white-space:normal}'
        // dompdf 는 행간을 화면보다 약 1.33배 크게 그림(96dpi 설정 때 px·pt 차이) — 화면 행간 1.4/1.3/1.5 를 0.75배로 맞춤
        . '.doc,.foot{line-height:1.05}.ttl,.sec,.leg-n{line-height:0.98}.notes{line-height:1.13}';
    return '<style>' . $css . '</style>';
}

/** A4 HTML → PDF 바이트. 실패하면 RuntimeException */
function pdf_render(string $html): string
{
    $cache = __DIR__ . '/cache/dompdf';
    if (!is_dir($cache) && !@mkdir($cache, 0775, true) && !is_dir($cache)) {
        throw new RuntimeException('PDF 글꼴 캐시 폴더를 만들지 못했습니다.');
    }
    $opt = new \Dompdf\Options();
    $opt->setChroot([__DIR__ . '/fonts']);
    $opt->setFontDir($cache);
    $opt->setFontCache($cache);
    $opt->setTempDir($cache);
    $opt->setIsRemoteEnabled(false);
    $opt->setIsPhpEnabled(false);
    $opt->setIsJavascriptEnabled(false);
    $opt->setDefaultFont('Paperlogy');
    $opt->setDpi(96);   // 문서 CSS 가 794×1123px(96dpi A4) 기준
    // 표 머리 칸 폭(style="width:Npx")은 화면에서 안쪽 여백 8px×2 를 포함한 폭(border-box) — dompdf 는 box-sizing 을 무시하므로 16px 를 빼서 같은 폭으로
    $html = (string) preg_replace_callback('/<th style="width:(\d+)px"/', static fn(array $m): string => '<th style="width:' . max(8, (int) $m[1] - 16) . 'px"', $html);
    $pdf = new \Dompdf\Dompdf($opt);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'portrait');
    $pdf->render();
    $out = $pdf->output();
    if (!is_string($out) || $out === '') {
        throw new RuntimeException('PDF 를 만들지 못했습니다.');
    }
    return $out;
}

/** PDF 내려받기 응답(파일 이름은 한글 가능 — RFC 5987) */
function pdf_send_download(string $bytes, string $fileName, bool $inline = false): void
{
    $ascii = trim((string) preg_replace('/[^A-Za-z0-9.-]+/', '_', $fileName), '_');   // 옛 브라우저용(한글은 filename* 로)
    $ascii = $ascii === '' || $ascii[0] === '.' ? 'document' . $ascii : $ascii;
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($fileName));
    header('Cache-Control: private, no-store');
    echo $bytes;
}
