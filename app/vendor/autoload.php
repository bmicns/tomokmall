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
