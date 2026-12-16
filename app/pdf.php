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

/** dompdf 공통 설정·HTML 보정 → 아직 그리지 않은 Dompdf */
function pdf_prepare(string $html, string $backend = 'CPDF'): \Dompdf\Dompdf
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
    $opt->setPdfBackend($backend);
    // 표 머리 칸 폭(style="width:Npx")은 화면에서 안쪽 여백 8px×2 를 포함한 폭(border-box) — dompdf 는 box-sizing 을 무시하므로 16px 를 빼서 같은 폭으로
    $html = (string) preg_replace_callback('/<th style="width:(\d+)px"/', static fn(array $m): string => '<th style="width:' . max(8, (int) $m[1] - 16) . 'px"', $html);
    $pdf = new \Dompdf\Dompdf($opt);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'portrait');
    return $pdf;
}

/** A4 HTML → PDF 바이트. 실패하면 RuntimeException */
function pdf_render(string $html): string
{
    $pdf = pdf_prepare($html);
    $pdf->render();
    $out = $pdf->output();
    if (!is_string($out) || $out === '') {
        throw new RuntimeException('PDF 를 만들지 못했습니다.');
    }
    return $out;
}

/**
 * 팩스용 그림 그리기(dompdf GD) — A4 를 200dpi(팩스 고해상도)로 그린다.
 * GD 어댑터는 그림 크기를 배율의 제곱으로, 내용은 배율만큼 키워 왼쪽 위에 그리므로(dompdf 3.1.6 동작)
 * 배율 = 200/96 로 그리고 왼쪽 위 A4 200dpi(1654×2339) 만 잘라 쓴다.
 */
class TmFaxCanvas extends \Dompdf\Adapter\GD
{
    public const SCALE = 200 / 96;

    public function __construct($paper = 'A4', string $orientation = 'portrait', ?\Dompdf\Dompdf $dompdf = null)
    {
        parent::__construct($paper, $orientation, $dompdf, self::SCALE);
    }

    /** @return \GdImage[] 쪽마다 그림 */
    public function page_images(): array
    {
        return $this->_imgs;
    }
}

/**
 * A4 HTML → 팩스로 보낼 쪽별 PNG(흑백 두 색, 200dpi).
 * PDF 를 팩스 업체가 그림으로 바꾸면 글자 테두리의 회색이 점 무늬로 바뀌어 털이 난 것처럼 보이고
 * 가는 획이 사라짐(12-16 시험 전송) → 우리가 직접 고해상도로 그려 회색 없이 검정·흰색만 남긴다.
 * 디자인(글자 크기·굵기)은 인쇄본 그대로. 제목 글자 간격(letter-spacing)은 GD 가 그리지 않아 띄어쓰기로 대신.
 */
function pdf_render_fax_images(string $html): array
{
    if (!extension_loaded('gd')) {
        throw new RuntimeException('GD 확장이 없어 팩스 그림을 만들 수 없습니다.');
    }
    $html = (string) preg_replace_callback('/<div class="ttl">([^<]+)<\/div>/u', static function (array $m): string {
        $chars = preg_split('//u', html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return '<div class="ttl" style="letter-spacing:0">' . htmlspecialchars(implode(' ', $chars), ENT_QUOTES) . '</div>';
    }, $html);
    $pdf = pdf_prepare($html, TmFaxCanvas::class);
    $pdf->render();
    $canvas = $pdf->getCanvas();
    if (!$canvas instanceof TmFaxCanvas) {
        throw new RuntimeException('팩스 그림을 만들지 못했습니다.');
    }
    $w = 1654;
    $h = 2339;
    $out = [];
    foreach ($canvas->page_images() as $img) {
        $page = imagecreatetruecolor($w, $h);
        imagefill($page, 0, 0, imagecolorallocate($page, 255, 255, 255));
        imagecopy($page, $img, 0, 0, 0, 0, min($w, imagesx($img)), min($h, imagesy($img)));
        // 회색 → 검정/흰색(밝기 60% 미만은 검정 — 1px 회색 선·가는 획이 남도록), 점 무늬(디더링) 없음
        imagefilter($page, IMG_FILTER_GRAYSCALE);
        $bw = imagecreate($w, $h);
        $white = imagecolorallocate($bw, 255, 255, 255);
        $black = imagecolorallocate($bw, 0, 0, 0);
        imagefill($bw, 0, 0, $white);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ((imagecolorat($page, $x, $y) & 0xFF) < 153) {
                    imagesetpixel($bw, $x, $y, $black);
                }
            }
        }
        ob_start();
        imagepng($bw, null, 9);
        $out[] = (string) ob_get_clean();
    }
    if ($out === []) {
        throw new RuntimeException('팩스 그림을 만들지 못했습니다.');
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
