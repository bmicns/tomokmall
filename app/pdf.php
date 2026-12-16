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

/** 팩스 고해상도(fine) A4 한 쪽 = 가로 1728점(204dpi) × 세로 2292줄(196dpi) — 팩스 업체가 이 크기로 바꿔 보냄(12-16 받은 팩스로 확인) */
const PDF_FAX_W = 1728;
const PDF_FAX_H = 2292;

/**
 * 팩스용 그림 그리기(dompdf GD) — A4 한 쪽을 세로 2292줄에 꼭 맞는 배율로 그린다(가로 약 1621점).
 * - 부모 생성자는 그림을 배율의 제곱 크기로 만들어 메모리를 많이 쓰므로(dompdf 3.1.6), 배율 1 로 만든 뒤 값을 바꿔 필요한 크기로만 다시 만든다.
 * - 글자는 회색 테두리(안티에일리어싱) 없이 검정 점으로만 그린다(imagettftext 음수 색 = 가는 획이 끊기지 않게 그리는 흑백 방식).
 */
class TmFaxCanvas extends \Dompdf\Adapter\GD
{
    public function __construct($paper = 'A4', string $orientation = 'portrait', ?\Dompdf\Dompdf $dompdf = null)
    {
        parent::__construct($paper, $orientation, $dompdf, 1.0);
        $scale = PDF_FAX_H / ($this->_height * $this->dpi / 72);   // 세로를 팩스 줄 수에 맞춤(96dpi 1123px → 2292줄, 약 2.04배)
        $this->_aa_factor = $scale;
        $this->_actual_width = (int) round($this->_width * $this->dpi / 72 * $scale);
        $this->_actual_height = PDF_FAX_H;
        $this->_width *= $scale;
        $this->_height *= $scale;
        $this->_imgs = [];
        $this->_page_number = $this->_page_count = 0;
        $this->new_page();
    }

    public function text($x, $y, $text, $font, $size, $color = [0, 0, 0], $word_spacing = 0.0, $char_spacing = 0.0, $angle = 0.0)
    {
        $x = $this->_upscale($x);
        $y = $this->_upscale($y);
        $size = $this->_upscale($size) * self::FONT_SCALE;
        $h = round($this->get_font_height_actual($font, $size));
        // 부모와 같은 글자 처리(숫자 엔티티 보존)
        $text = preg_replace('/&(#(?:x[a-fA-F0-9]+|[0-9]+);)/', '&#38;\1', $text);
        $text = mb_encode_numericentity($text, [0x0080, 0xff, 0, 0xff], 'UTF-8');
        // 색 -1 = 검정에 가장 가까운 색(0x000001)을 회색 테두리 없이. 글자 색(#333 등)은 팩스에서 모두 검정
        imagettftext($this->get_image(), $size, $angle, (int) $x, (int) ($y + $h), -1, $this->get_ttf_file($font), $text);
    }

    /** @return \GdImage[] 쪽마다 그림 */
    public function page_images(): array
    {
        return $this->_imgs;
    }
}

/**
 * A4 HTML → 팩스로 보낼 쪽별 PNG(흑백 두 색, 세로 2292줄 × 가로 약 1620점 = A4 비율보다 조금 좁게).
 * - PDF 를 보내면 팩스 업체가 그림으로 바꾸며 글자 테두리의 회색을 점 무늬로 만들어 털이 난 것처럼 보임(12-16 1·2차)
 * - 팝빌은 받은 그림을 A4 한 장에 비율대로 맞춘 뒤 팩스 규격(가로 1728점·세로 2292줄)으로 다시 그린다(12-16 3·4차 받은 팩스로 확인).
 *   A4 보다 넓은 그림(1728×2292, 4차)은 가로에 맞춰져 세로가 2150줄로 줄며(약 6% — 줄이 빠지고 문서가 A4 의 94% 크기)
 *   → A4 보다 아주 조금 좁게(가로 1620점 이하) 보내면 세로에 맞춰져 세로 2292줄이 그대로, 가로는 약 6.7% 늘어남(줄어들지 않아 획이 빠지지 않음)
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
    $out = [];
    // A4(595.28×841.89pt) 보다 좁아야 팝빌이 세로에 맞춤 — 2292줄이면 가로 1620점까지
    $maxW = (int) floor(PDF_FAX_H * 595.28 / 841.89);
    foreach ($canvas->page_images() as $img) {
        $sw = min($maxW, imagesx($img));
        $sh = min(PDF_FAX_H, imagesy($img));
        $ox = 0;
        $bw = imagecreate($sw, PDF_FAX_H);
        $white = imagecolorallocate($bw, 255, 255, 255);
        $black = imagecolorallocate($bw, 0, 0, 0);
        imagefill($bw, 0, 0, $white);
        // 밝기 60% 미만은 검정(회색 선 #666 포함), 점 무늬(디더링) 없음
        for ($y = 0; $y < $sh; $y++) {
            for ($x = 0; $x < $sw; $x++) {
                if (((imagecolorat($img, $x, $y) >> 8) & 0xFF) < 153) {
                    imagesetpixel($bw, $x + $ox, $y, $black);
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
