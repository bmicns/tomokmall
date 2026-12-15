# 외부 PHP 라이브러리 (Composer 없이 직접 넣음)

닷홈 공유호스팅에는 Composer 가 없어 라이브러리 파일을 그대로 넣고 `app/vendor/autoload.php` 로 읽는다.
도입 결정: 마스터님 2026-12-15 — 팩스·PDF 는 서버에서 만듦(dompdf), 팝빌 SDK 로 e-팩스.
라이브러리 파일은 고치지 않는다. 새 버전은 폴더째 바꾸고 아래 표를 고친다(받은 곳: packagist 버전 → 소스 커밋을 jsdelivr 로 받음, 테스트 폴더 제외).

| 패키지 | 버전 | 라이선스 | 소스 |
|---|---|---|---|
| dompdf/dompdf | v3.1.6 | LGPL-2.1 | github.com/dompdf/dompdf @ 6d4b4eb8500f |
| masterminds/html5 | 2.13.0 | MIT | github.com/Masterminds/html5-php @ a0d4fa584963 |
| dompdf/php-font-lib | 1.0.2 | LGPL-2.1-or-later | github.com/dompdf/php-font-lib @ a6e9a688a2a8 |
| dompdf/php-svg-lib | 1.0.2 | LGPL-3.0-or-later | github.com/dompdf/php-svg-lib @ 8259ffb93081 |
| sabberworm/php-css-parser | v9.5.0 | MIT | github.com/MyIntervals/PHP-CSS-Parser @ f284e63b6e89 |
| linkhub/popbill | 1.68.2 | MIT | github.com/linkhub-sdk/popbill.sdk.php7 @ 1c35e3a58eac |
| linkhub/linkhub | 1.5.3 | MIT | github.com/linkhub-sdk/linkhub.auth.php7 @ 46f044d693d1 |

- 글꼴 `app/fonts/Paperlogy-*.ttf`: 사이트 글꼴(Paperlogy, SIL OFL 1.1 — 무료·수정 허용)의 woff2 를 TTF 로 바꾼 것(dompdf 는 woff2 를 못 읽음). 400·600·700 세 굵기.
- dompdf 글꼴 캐시·보낸 팩스 PDF: `app/cache/dompdf`, `app/cache/fax-docs`(서버에서 자동 생성, Git 제외).
- 팝빌 SDK 는 PHP 8.4 에서 선언 방식 경고(E_DEPRECATED)를 내므로 autoload 가 읽는 동안만 경고를 끈다. 통신 방식 상수 `LINKHUB_COMM_MODE` = CURL.
