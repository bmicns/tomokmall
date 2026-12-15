<?php
declare(strict_types=1);
/**
 * 외부 PHP 라이브러리 자동 로딩(Composer 없이 — 닷홈 공유호스팅, 마스터님 12-15 결정).
 * 버전·출처·라이선스는 app/vendor/VENDORS.md. 라이브러리 파일은 고치지 않는다(새 버전은 통째로 교체).
 */
(static function (): void {
    $base = __DIR__;
    $psr4 = [
        'Dompdf\\'            => $base . '/dompdf/dompdf/src/',
        'FontLib\\'           => $base . '/dompdf/php-font-lib/src/FontLib/',
        'Svg\\'               => $base . '/dompdf/php-svg-lib/src/Svg/',
        'Masterminds\\'       => $base . '/masterminds/html5/src/',
        'Sabberworm\\CSS\\'   => $base . '/sabberworm/php-css-parser/src/',
    ];
    $classmap = [
        'Dompdf\\Cpdf' => $base . '/dompdf/dompdf/lib/Cpdf.php',
    ];
    spl_autoload_register(static function (string $class) use ($psr4, $classmap, $base): void {
        if (isset($classmap[$class])) { require $classmap[$class]; return; }
        // 팝빌 SDK 는 한 파일에 여러 클래스 — 파일 단위로 읽음(팩스만 씀)
        // SDK 가 PHP 8.4 에서 내는 '선언 방식' 경고(E_DEPRECATED)는 화면에 나오지 않게 읽는 동안만 끔. 통신 방식 = curl
        if (strncmp($class, 'Linkhub\\', 8) === 0) {
            if (!defined('LINKHUB_COMM_MODE')) { define('LINKHUB_COMM_MODE', 'CURL'); }
            $old = error_reporting(error_reporting() & ~E_DEPRECATED);
            require_once $base . '/linkhub/linkhub/src/Authority.php';
            if (strncmp($class, 'Linkhub\\Popbill\\', 16) === 0) {
                require_once $base . '/linkhub/popbill/src/PopbillBase.php';
                require_once $base . '/linkhub/popbill/src/PopbillFax.php';
            }
            error_reporting($old);
            return;
        }
        foreach ($psr4 as $prefix => $dir) {
            if (strncmp($class, $prefix, strlen($prefix)) === 0) {
                $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) { require $file; }
                return;
            }
        }
    });
    // composer.json 'files' 자동 로딩(php-css-parser)
    require_once $base . '/sabberworm/php-css-parser/src/Rule/Rule.php';
    require_once $base . '/sabberworm/php-css-parser/src/RuleSet/RuleContainer.php';
})();
