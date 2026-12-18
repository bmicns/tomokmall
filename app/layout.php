<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/**
 * 메가 메뉴 화면 묶음(사용자 요청 2026-11-16): 하위 분류가 없는 중분류가 많은 대분류는 이름 없는 세로 목록 대신
 * '묶음 제목 → 중분류' 칸으로 보인다. **화면 표시만** — DB 분류(categories.parent_id, 가격 계산 입력)는 바꾸지 않는다(P0-4).
 * [대분류 id => [묶음 제목 => [중분류 slug…(보일 순서)]]] — slug 로 적는다(새 품명 std-0xx 는 환경마다 id 가 다름).
 * 여기 없는 중분류(새로 생긴 것 등)는 마지막 '그 밖의 자재' 묶음에 붙는다.
 */
const MEGA_MENU_GROUPS = [
    16 => [   // 기타
        '건축 부자재' => ['tile-supplies', 'tile', 'insulation', 'waterproof', 'structure'],   // 타일 부자재·타일·단열재·방수재·철근/시멘트
        '설비·전기'   => ['plumbing', 'electric', 'window-sealant'],                          // 배관/설비·전기/조명·창호/실란트
        '배수 부속'   => ['ktomok-7110', 'ktomok-7210', 'ktomok-7730', 'ktomok-7619', 'ktomok-7120', 'ktomok-7310'],
                         // 그레이팅덮개·플라스틱그레이팅·낙엽방지덮개·분기구밀봉캡·PE망·몰탈용고무시트
        '도로 안전'   => ['ktomok-7750', 'ktomok-7740', 'ktomok-7520', 'std-019'],            // 과속방지턱·카스토퍼·우레탄볼라드·탄성볼라드
    ],
];
const MEGA_MENU_GROUP_REST = '그 밖의 자재';

// 고객상담 전화(푸터·빠른 견적 창 안내 공통 — 사이트에 공개된 회사 대표 번호)
const SITE_CONTACT_PHONE = '010-2826-6385';
// 사업자 정보(사업자등록증과 같게 — 하단·견적서 미리보기 공통, 2026-12-02 이니시스 심사 대비)
const SITE_COMPANY_NAME    = '주식회사 비엠아이씨앤에스';
const SITE_COMPANY_ADDRESS = '서울특별시 금천구 디지털로10길 78, 8층 813호(가산동, 가산테라타워)';
const SITE_BIZ_NO          = '2638703481';   // 사업자등록번호(숫자만) — 공정위 사업자정보확인 링크에도 씀
const SITE_CONTACT_EMAIL = 'bmicns@gmail.com';   // 하단·개인정보 처리방침(보호책임자 연락처)에 같이 씀

/**
 * 묶음 대분류의 중분류를 묶음 칸으로: 각 칸 = ['mid' => ['id'=>null,'name'=>묶음 제목], 'subs' => 그 묶음의 중분류 행들, 'group' => true].
 * 하위 분류(subs)가 있는 중분류는 그 칸 안에서 중분류 자체만 링크로 보인다(메뉴 단계는 2단계까지). 순수 함수
 * @param list<array{mid:array,subs:array}> $mids
 * @return list<list<array>> colGroups
 */
function mega_menu_grouped_cols(array $mids, array $groups): array
{
    $bySlug = [];
    foreach ($mids as $m) { $bySlug[(string) ($m['mid']['slug'] ?? '#' . $m['mid']['id'])] = $m['mid']; }
    $cols = [];
    foreach ($groups as $title => $slugs) {
        $items = [];
        foreach ($slugs as $slug) {
            if (isset($bySlug[$slug])) { $items[] = $bySlug[$slug]; unset($bySlug[$slug]); }
        }
        if ($items) { $cols[] = [['mid' => ['id' => null, 'name' => $title], 'subs' => $items, 'group' => true]]; }
    }
    if ($bySlug) { $cols[] = [['mid' => ['id' => null, 'name' => MEGA_MENU_GROUP_REST], 'subs' => array_values($bySlug), 'group' => true]]; }
    return $cols;
}

function render_header(string $title, string $mode = 'normal'): void
{
    global $config;
    $GLOBALS['__layout_mode'] = $mode;   // render_footer 가 화면 종류를 알게(우측 하단 빠른 견적 창은 AI 상담 화면에서 빼기)

    $path    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

    // DB 기반 3단계 메뉴 구축 (대분류 → 중분류 → 소분류)
    $megaMenu = [];
    if (db()) {
        try {
            $rows = db()->query(
                'SELECT c.id, c.name, c.slug, c.parent_id,
                    (SELECT p.image_url FROM products p
                     WHERE p.category_id = c.id AND p.is_active = 1
                       AND p.image_url IS NOT NULL AND p.image_url <> \'\'
                     LIMIT 1) AS thumb
                 FROM categories c
                 WHERE c.is_active = 1
                   AND (
                     (c.parent_id IS NULL AND c.id IN (' . implode(',', CATALOG_ROOT_IDS) . '))
                     OR c.parent_id IN (' . implode(',', CATALOG_ROOT_IDS) . ')
                     OR c.parent_id IN (
                         SELECT id FROM categories
                         WHERE parent_id IN (' . implode(',', CATALOG_ROOT_IDS) . ') AND is_active = 1
                     )
                   )
                 ORDER BY c.parent_id IS NULL DESC, c.parent_id, c.sort_order, c.id'
            )->fetchAll();
            $roots = $midsByRoot = $subsByMid = [];
            $hideEmpty = category_empty_hidden_ids();   // 활성 상품이 없는 분류는 메뉴에서 뺌(DB 그대로, 12-15 예외 없음)
            foreach ($rows as $r) {
                if (isset($hideEmpty[(int) $r['id']])) { continue; }
                if ($r['parent_id'] === null)                   $roots[$r['id']] = $r;
                elseif (isset($roots[$r['parent_id']]))         $midsByRoot[$r['parent_id']][] = $r;
                else                                            $subsByMid[$r['parent_id']][] = $r;
            }
            foreach ($roots as $rootId => $root) {
                $mids = [];
                foreach (($midsByRoot[$rootId] ?? []) as $mid) {
                    $mids[] = ['mid' => $mid, 'subs' => $subsByMid[$mid['id']] ?? []];
                }
                // 보이는 하위 분류가 없는 대분류는 탭을 만들지 않음 — 단, 석재는 품목이 비어 있어도 메뉴에 둠(마스터님 12-04)
                if (!$mids && mb_strpos((string) $root['name'], '석재') === false) { continue; }
                $megaMenu[] = ['root' => $root, 'mids' => $mids];
            }
        } catch (\Throwable $e) {}
    }

    // ── mega-tabs HTML 캡처 (일반/채팅 공용) ──────────────────
    ob_start();
    ?>
    <div class="mega-tabs">
        <?php foreach ($megaMenu as $entry):
            $root = $entry['root'];
            $mids = $entry['mids'];
            $displayName = preg_replace('/제품$/u', '', $root['name']);
            // 1단계 링크 → 2단계 첫번째의 3단계 첫번째 카테고리로
            $firstMid  = $mids[0] ?? null;
            $tabTarget = $firstMid['subs'][0]['id'] ?? ($firstMid['mid']['id'] ?? $root['id']);
        ?>
        <div class="mega-item">
            <a href="/products.php?category=<?= $tabTarget ?>" class="mega-tab"><?= e($displayName) ?></a>
            <?php if ($mids): ?>
            <div class="mega-panel">
                <div class="mega-panel-inner">
                    <?php
                    // 묶음 대분류(기타 등 — MEGA_MENU_GROUPS)는 묶음 칸으로, 그 밖은 아래 기존 배치
                    $menuGroups = MEGA_MENU_GROUPS[(int) $root['id']] ?? null;
                    // 고강성(276)+HDPE(277), THP(279)+기타(281) 추출 → PE배수 뒤에 배치
                    $hsGroup = []; $thpGroup = []; $remainMids = [];
                    foreach ($mids as $m) {
                        $mid = (int)$m['mid']['id'];
                        if (in_array($mid, [276, 277]))      $hsGroup[]   = $m;
                        elseif (in_array($mid, [279, 281]))  $thpGroup[]  = $m;
                        else                                  $remainMids[] = $m;
                    }
                    // 나머지로 colGroups 구성 (그레이팅(266)은 절반씩 2컬럼)
                    $colGroups = []; $fewBuf = [];
                    foreach ($remainMids as $m) {
                        if ((int)$m['mid']['id'] === 266 && count($m['subs']) > 4) {
                            if ($fewBuf) { $colGroups[] = $fewBuf; $fewBuf = []; }
                            // id 126(안전중하중그레이팅수로용) 기준으로 분할
                            $half = count($m['subs']); // fallback
                            foreach ($m['subs'] as $si => $sb) { if ((int)$sb['id'] === 126) { $half = $si; break; } }
                            $m1 = $m; $m1['subs'] = array_slice($m['subs'], 0, $half);
                            $m2 = $m; $m2['subs'] = array_slice($m['subs'], $half); $m2['hide_title'] = true;
                            $colGroups[] = [$m1];
                            $colGroups[] = [$m2];
                        } elseif (count($m['subs']) <= 2) {
                            $fewBuf[] = $m;
                        } else {
                            if ($fewBuf) { $colGroups[] = $fewBuf; $fewBuf = []; }
                            $colGroups[] = [$m];
                        }
                    }
                    if ($fewBuf) $colGroups[] = $fewBuf;
                    // PE배수 뒤에 고강성+HDPE, THP+기타 순서로 추가
                    if ($hsGroup)  $colGroups[] = $hsGroup;
                    if ($thpGroup) $colGroups[] = $thpGroup;
                    if ($menuGroups !== null) { $colGroups = mega_menu_grouped_cols($mids, $menuGroups); }
                    ?>
                    <?php foreach ($colGroups as $group): ?>
                    <div class="mega-col">
                        <?php foreach ($group as $gi => $midEntry): ?>
                        <?php if ($gi > 0): ?><hr class="mega-col-divider"><?php endif; ?>
                        <?php // 이어지는 칸(그레이팅 2번째 절반)의 제목: 데스크톱은 자리만 차지(visibility:hidden), 모바일 세로 목록은 숨김(display:none) — styles.css .mega-col-title-cont ?>
                        <?php if (!empty($midEntry['group'])): // 묶음 제목(분류 아님 — 링크 없음) ?>
                        <span class="mega-col-title-link mega-col-title-group"><?= e($midEntry['mid']['name']) ?></span>
                        <?php else: ?>
                        <a href="/products.php?category=<?= $midEntry['mid']['id'] ?>" class="mega-col-title-link<?= !empty($midEntry['hide_title']) ? ' mega-col-title-cont' : '' ?>"><?= e($midEntry['mid']['name']) ?></a>
                        <?php endif; ?>
                        <div class="mega-col-items">
                            <?php foreach ($midEntry['subs'] as $sub): ?>
                            <a href="/products.php?category=<?= $sub['id'] ?>" class="mega-3item">
                                <?php if ($sub['thumb']): ?>
                                    <img src="<?= e($sub['thumb']) ?>" alt="" class="mega-3item-img">
                                <?php else: ?>
                                    <span class="mega-3item-thumb"></span>
                                <?php endif; ?>
                                <?= e($sub['name']) ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php
    $megaTabsHtml = ob_get_clean();
    require_once __DIR__ . '/syc_catalog.php';
    if (syc_preview_on()) { $megaTabsHtml = syc_mega_tabs_html() ?? $megaTabsHtml; }   // 관리자 상용콘크리트 보기: 상용콘크리트 카테고리 메뉴
    ?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> | <?= e($config['app_name']) ?></title>
    <?php
        // 캐시버스팅: 파일 수정시각을 버전으로 붙여 CSS/JS 갱신이 즉시 반영되게 함
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $assetV  = static function (string $path) use ($docRoot): string {
            $m = $docRoot ? @filemtime($docRoot . $path) : false;
            return $path . '?v=' . ($m ?: '1');
        };
    ?>
    <link rel="stylesheet" href="<?= e($assetV('/assets/fonts.css')) ?>">
    <link rel="stylesheet" href="<?= e($assetV('/assets/styles.css')) ?>">
    <?php if ($mode === 'corp'): // 기업회원 메인 전용 스타일(서체는 사이트 공통 페이퍼로지) ?>
    <link rel="stylesheet" href="<?= e($assetV('/assets/corp-home.css')) ?>">
    <?php endif; ?>
    <script src="<?= e($assetV('/assets/search-suggest.js')) ?>" defer></script>
    <script src="<?= e($assetV('/assets/qty-fit.js')) ?>" defer></script>
    <script src="<?= e($assetV('/assets/phone-format.js')) ?>" defer></script>
    <script>
    // 깨진/누락 이미지 → 브라우저 기본 깨진아이콘 대신 중립 플레이스홀더로 대체
    window.addEventListener('error', function (e) {
      var t = e.target;
      if (t && t.tagName === 'IMG' && !t.dataset.imgfb) {
        t.dataset.imgfb = '1';
        t.src = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' fill='%23f0f0f0'/%3E%3Cg fill='%23cccccc'%3E%3Ccircle cx='23' cy='23' r='6'/%3E%3Cpath d='M10 52l16-18 11 13 8-8 9 13z'/%3E%3C/g%3E%3C/svg%3E";
      }
    }, true);
    </script>
</head>
<body class="mode-<?= in_array($mode, ['chat', 'corp', 'home'], true) ? $mode : 'normal' ?>">
<?php require_once __DIR__ . '/syc_catalog.php'; syc_render_preview_bar(); // 관리자 '상용콘크리트로 보기' 미리보기 띠(그 밖에는 출력 없음) ?>

<!-- ── 상단 헤더 + GNB ───────────────────────────────────── -->
<header class="site-header">
    <div class="header-inner">
        <a class="brand" href="/index.php">
            <span class="brand-mark">TM</span>
            <span class="brand-name">비엠아이토목건축자재</span>
        </a>
        <?php if ($mode === 'corp' || $mode === 'home' || $mode === 'normal'): // 메인(기업회원 corp / 비로그인·개인회원 home)·일반 화면(normal): 대분류 메뉴를 헤더 한 줄 가운데에 배치 ?>
        <nav class="header-cats" aria-label="자재 카테고리"><?= $megaTabsHtml ?></nav>
        <?php endif; ?>
        <nav class="header-nav">
            <?php if ($mode === 'chat') echo $megaTabsHtml; ?>
            <button type="button" class="btn-header-search btn-header-search--text" aria-expanded="false" aria-controls="header-search-wrap" onclick="if(window.tomokHeaderSearch)tomokHeaderSearch.toggle();">검색</button>
            <?php if (false): // 상단 '부동산안전' 메뉴 숨김(페이지·코드는 유지 — 다시 노출하려면 false → true) ?>
            <a href="/real-estate-safety.php" class="nav-link<?= $path === '/real-estate-safety.php' ? ' active' : '' ?>">부동산안전</a>
            <?php endif; ?>
            <?php if (is_logged_in()): ?>
            <a href="/chat.php" class="btn-header-ai<?= $path === '/chat.php' ? ' active' : '' ?>">AI 상담</a>
            <a href="/estimate.php" class="btn-header-est<?= $path === '/estimate.php' ? ' active' : '' ?>">견적보기</a>
            <?php if ((current_user()['role'] ?? '') === 'admin'): // 관리자만: 관리 대시보드(/admin.php)로 가기 — 사용자 요청 2026-11-11 ?>
            <a href="/admin.php" class="nav-link" title="관리 대시보드">관리자</a>
            <?php endif; ?>
            <a href="/mypage.php" class="nav-link<?= $path === '/mypage.php' ? ' active' : '' ?>">마이페이지</a>
            <a href="#" class="nav-link" onclick="event.preventDefault();fetch('/api/auth/logout.php',{method:'POST'}).then(function(){location.href='/'});">로그아웃</a>
            <?php else: ?>
            <a href="/chat.php" class="btn-header-ai<?= $path === '/chat.php' ? ' active' : '' ?>">AI 상담</a>
            <a href="#" class="btn-header-est" onclick="event.preventDefault();openAuthModal('login');">견적보기</a>
            <a href="/register.php" class="nav-link" onclick="openAuthModal('register');return false;">회원가입</a>
            <a href="/login.php" class="nav-link" onclick="openAuthModal('login');return false;">로그인</a>
            <?php endif; ?>
        </nav>
    </div>
    <?php if (!in_array($mode, ['chat', 'corp', 'home', 'normal'], true)): // 별도 GNB 줄 — 현재 모든 모드가 헤더 한 줄(.header-cats)이라 미출력(코드는 유지) ?>
    <div class="gnb-bar">
        <?= $megaTabsHtml ?>
    </div>
    <?php endif; ?>
</header>
<div id="header-search-wrap" class="header-search-wrap">
    <form action="/products.php" method="get" class="header-search-form" role="search">
        <div class="header-search-field" data-suggest-anchor>
            <label for="header-search-input" class="gh-sr-only">검색어</label>
            <input type="text" name="q" id="header-search-input" class="header-search-input" placeholder="제품명, 규격, 카테고리 검색" autocomplete="off" data-suggest>
            <button type="button" class="header-search-x" aria-label="검색 닫기">
                <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10" fill="#C8C8C8"/><path d="M8.5 8.5l7 7M15.5 8.5l-7 7" stroke="#FFFFFF" stroke-width="2" stroke-linecap="round"/></svg>
            </button>
        </div>
        <button type="submit" class="header-search-submit" aria-label="검색">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/></svg>
        </button>
    </form>
</div>
<div id="header-search-dim" class="header-search-dim" hidden></div>

<!-- ── 로그인 모달 ───────────────────────────────────── -->
<div class="auth-overlay" id="modal-login" onclick="if(event.target===this)closeAuthModal()">
  <div class="auth-modal">
    <button class="auth-modal-close" onclick="closeAuthModal()">×</button>
    <div class="auth-modal-title">로그인</div>
    <div class="auth-modal-tabs">
      <button class="auth-modal-tab active" onclick="switchAuthTab(this)">개인회원</button>
      <button class="auth-modal-tab" onclick="switchAuthTab(this)">기업회원</button>
    </div>
    <div class="auth-modal-field">
      <label class="auth-modal-label">이메일</label>
      <input id="m-login-email" type="email" class="auth-modal-input" placeholder="hong@example.com" autocomplete="email">
    </div>
    <div class="auth-modal-field">
      <label class="auth-modal-label">비밀번호</label>
      <input id="m-login-pw" type="password" class="auth-modal-input" placeholder="비밀번호" autocomplete="current-password"
        onkeydown="if(event.key==='Enter')doAuthLogin()">
    </div>
    <p class="auth-modal-err" id="m-login-err"></p>
    <button class="auth-modal-btn" id="m-login-btn" onclick="doAuthLogin()">로그인</button>
    <p class="auth-modal-switch">계정이 없으신가요? <a onclick="openAuthModal('register')">회원가입</a></p>
    <hr class="auth-modal-divider">
    <button type="button" class="auth-modal-admin" onclick="openAuthModal('admin')">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="1.5"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
      관리자로 로그인하기
    </button>
  </div>
</div>

<!-- ── 관리자 로그인 모달 (로그인 모달에서 전환, 관리자 계정만 → /admin.php) ── -->
<div class="auth-overlay" id="modal-admin" onclick="if(event.target===this)closeAuthModal()">
  <div class="auth-modal" role="dialog" aria-modal="true" aria-labelledby="m-admin-title">
    <button class="auth-modal-close" onclick="closeAuthModal()" aria-label="닫기">×</button>
    <div class="auth-modal-title" id="m-admin-title">관리자 로그인</div>
    <div class="auth-modal-sub">관리자 계정으로만 로그인할 수 있습니다.</div>
    <div class="auth-modal-field">
      <label class="auth-modal-label" for="m-admin-email">이메일</label>
      <input id="m-admin-email" type="email" class="auth-modal-input" placeholder="admin@example.com" autocomplete="email">
    </div>
    <div class="auth-modal-field">
      <label class="auth-modal-label" for="m-admin-pw">비밀번호</label>
      <input id="m-admin-pw" type="password" class="auth-modal-input" placeholder="비밀번호" autocomplete="current-password"
        onkeydown="if(event.key==='Enter')doAdminLogin()">
    </div>
    <p class="auth-modal-err" id="m-admin-err" role="alert"></p>
    <button class="auth-modal-btn" id="m-admin-btn" onclick="doAdminLogin()">관리자 로그인</button>
    <hr class="auth-modal-divider">
    <button type="button" class="auth-modal-admin" onclick="openAuthModal('login')">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
      일반 로그인으로 돌아가기
    </button>
  </div>
</div>

<!-- ── 회원가입 모달 ─────────────────────────────────── -->
<!-- 기업회원 2단계(사업자 확인 → 회원 정보 입력)·카카오 우편번호 사업장 주소 — 시안 V6BizJoinAfter·Step2·Addr 확정(마스터님 12-18).
     개인회원은 같은 창 모양으로 회원 정보 + 약관 동의 한 번에. 이용약관·처리방침 전문 칸은 회원가입 2안(11-30) 그대로(app/legal.php) -->
<div class="auth-overlay" id="modal-register" onclick="if(event.target===this)closeAuthModal()">
  <div class="rg-modal" role="dialog" aria-modal="true" aria-labelledby="m-reg-title">
    <!-- 주소 검색(카카오 우편번호 — 창 안에 넣어 보여 줌) -->
    <div class="rg-view" id="m-reg-addr-view" hidden>
      <div class="rg-head">
        <div class="rg-head-l">
          <button class="rg-ib rg-ib-l" type="button" aria-label="뒤로" onclick="closeRegAddr()"><svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M10 3L5 8l5 5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
          <h2>주소 검색</h2>
        </div>
        <button class="rg-ib" type="button" aria-label="닫기" onclick="closeRegAddr()"><span aria-hidden="true">×</span></button>
      </div>
      <div class="rg-addr-box" id="m-reg-addr-box"></div>
    </div>

    <div class="rg-view" id="m-reg-main-view">
      <div class="rg-head">
        <h2 id="m-reg-title">회원가입</h2>
        <button class="rg-ib" type="button" aria-label="닫기" onclick="closeAuthModal()"><span aria-hidden="true">×</span></button>
      </div>
      <div class="rg-body" id="m-reg-body">
        <div class="rg-tabs" role="tablist">
          <button class="rg-tab on" type="button" role="tab" aria-selected="true" id="m-reg-tab-customer" onclick="switchRegTab(this,'customer')">개인회원</button>
          <button class="rg-tab" type="button" role="tab" aria-selected="false" id="m-reg-tab-corporate" onclick="switchRegTab(this,'corporate')">기업회원</button>
        </div>
        <input type="hidden" id="m-reg-role" value="customer">

        <!-- 기업회원 1단계: 사업자 확인(국세청 진위확인·상태조회) -->
        <div class="rg-part" id="m-reg-step1" hidden>
          <div class="rg-steps"><b>1. 사업자 확인</b><span aria-hidden="true">›</span><span>2. 회원 정보 입력</span></div>
          <div class="rg-sec">
            <p class="rg-sec-t">사업자 정보</p>
            <p class="rg-sec-d">사업자등록증에 적힌 내용 그대로 입력해 주세요. 국세청에 등록된 정보로 확인합니다.</p>
            <div class="rg-f"><label for="m-reg-bizno">사업자등록번호<em>*</em></label>
              <input id="m-reg-bizno" class="rg-in" type="text" inputmode="numeric" placeholder="숫자 10자리" maxlength="12" autocomplete="off" oninput="regBizNoInput(this)"></div>
            <div class="rg-f"><label for="m-reg-ceo">대표자명<em>*</em></label>
              <input id="m-reg-ceo" class="rg-in" type="text" placeholder="홍길동" maxlength="40" autocomplete="off" oninput="regBizChanged()">
              <p class="rg-hint">공동대표인 경우 한 분의 성함만 입력해 주세요.</p></div>
            <div class="rg-f"><label for="m-reg-open">개업일자<em>*</em></label>
              <input id="m-reg-open" class="rg-in" type="text" inputmode="numeric" placeholder="예) 20200101" maxlength="8" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'').slice(0,8);regBizChanged()" onkeydown="if(event.key==='Enter')regVerifyBiz()">
              <p class="rg-hint">사업자등록증의 개업연월일 8자리를 입력해 주세요.</p></div>
            <button class="rg-bt rg-bt-l" type="button" id="m-reg-verify" onclick="regVerifyBiz()">사업자 확인</button>
            <p class="rg-hint" id="m-reg-verifying" hidden>국세청에 확인하고 있습니다.</p>
            <div class="rg-res" id="m-reg-res" role="status" hidden></div>
            <button class="rg-tl" type="button" id="m-reg-reinput" onclick="regBizReinput()" hidden>사업자 정보 다시 입력</button>
          </div>
          <div class="rg-sec" id="m-reg-co-sec" hidden>
            <div class="rg-f"><label for="m-reg-company">상호명<em>*</em></label>
              <input id="m-reg-company" class="rg-in" type="text" placeholder="사업자등록증의 상호" maxlength="120" autocomplete="organization" oninput="regSyncNext()"></div>
          </div>
        </div>

        <!-- 회원 정보(개인회원 전체 · 기업회원 2단계) -->
        <div class="rg-part" id="m-reg-form">
          <div class="rg-steps" id="m-reg-steps2" hidden><span>1. 사업자 확인</span><span aria-hidden="true">›</span><b>2. 회원 정보 입력</b></div>
          <div class="rg-sec">
            <p class="rg-sec-t" id="m-reg-info-title">회원 정보</p>
            <div class="rg-f"><label for="m-reg-name" id="m-reg-name-label">이름<em>*</em></label>
              <input id="m-reg-name" class="rg-in" type="text" placeholder="홍길동" maxlength="80" autocomplete="name"></div>
            <div class="rg-f"><label for="m-reg-email">이메일<em>*</em></label>
              <input id="m-reg-email" class="rg-in" type="email" placeholder="hong@example.com" maxlength="160" autocomplete="email"></div>
            <div class="rg-f"><label for="m-reg-pw">비밀번호<em>*</em><span>(8자 이상)</span></label>
              <input id="m-reg-pw" class="rg-in" type="password" placeholder="비밀번호" maxlength="100" autocomplete="new-password"></div>
            <div class="rg-f"><label for="m-reg-pw2">비밀번호 확인<em>*</em></label>
              <input id="m-reg-pw2" class="rg-in" type="password" placeholder="비밀번호 재입력" maxlength="100" autocomplete="new-password"></div>
          </div>
          <!-- 사업장 주소(기업회원만 — 마스터님 12-18 '가입 때 주소 받기'). 전화번호·기본 배송지는 계속 가입 때 받지 않음(11-27) -->
          <div class="rg-sec" id="m-reg-addr-sec" hidden>
            <p class="rg-sec-t">사업장 주소</p>
            <div class="rg-f"><label for="m-reg-zip">우편번호<em>*</em></label>
              <div class="rg-row"><input id="m-reg-zip" class="rg-in" type="text" readonly placeholder="주소 검색을 눌러 주세요" onclick="openRegAddr()"><button class="rg-bt rg-bt-l" type="button" onclick="openRegAddr()">주소 검색</button></div></div>
            <div class="rg-addr-more" id="m-reg-addr-more" hidden>
              <input id="m-reg-addr" class="rg-in" type="text" readonly aria-label="기본 주소">
              <div class="rg-f"><label for="m-reg-addr-detail">상세주소</label>
                <input id="m-reg-addr-detail" class="rg-in" type="text" placeholder="동, 호수 등 나머지 주소" maxlength="255" autocomplete="off"></div>
            </div>
          </div>
          <div class="rg-sec">
            <p class="rg-sec-t">약관 동의</p>
            <div>
              <div class="auth-legal-title" id="m-reg-terms-title">이용약관</div>
              <div class="auth-legal-doc" id="m-reg-terms-doc" data-src="/terms.php?embed=1" data-full="/terms.php" tabindex="0" role="region" aria-labelledby="m-reg-terms-title"><p class="auth-legal-loading">불러오는 중...</p></div>
              <label class="auth-legal-row auth-legal-row-first"><input type="checkbox" id="m-reg-agree-terms" onchange="syncRegAgree()"><span><span class="auth-legal-req">[필수]</span> 이용약관의 내용에 동의합니다.</span></label>
              <div class="auth-legal-title" id="m-reg-privacy-title">개인정보 처리방침</div>
              <div class="auth-legal-doc" id="m-reg-privacy-doc" data-src="/privacy.php?embed=1" data-full="/privacy.php" tabindex="0" role="region" aria-labelledby="m-reg-privacy-title"><p class="auth-legal-loading">불러오는 중...</p></div>
              <label class="auth-legal-row"><input type="checkbox" id="m-reg-agree-privacy" onchange="syncRegAgree()"><span><span class="auth-legal-req">[필수]</span> 개인정보 처리방침의 내용에 동의합니다.</span></label>
              <label class="auth-legal-row"><input type="checkbox" id="m-reg-agree-age" onchange="syncRegAgree()"><span><span class="auth-legal-req">[필수]</span> 만 14세 이상입니다.</span></label>
              <label class="auth-legal-row auth-legal-all"><input type="checkbox" id="m-reg-agree-all" onchange="toggleRegAgreeAll(this.checked)"><span>위 내용에 모두 동의합니다</span></label>
            </div>
          </div>
        </div>

        <!-- 가입 완료 -->
        <div class="rg-part rg-done" id="m-reg-done" hidden>
          <svg width="48" height="48" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="7" stroke="#004EA1" stroke-width="1.5"/><path d="M5 8.2l2 2 4-4.2" stroke="#004EA1" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
          <h3 id="m-reg-done-title">회원가입이 완료되었습니다</h3>
          <p id="m-reg-done-text">로그인 후 이용해 주세요.</p>
        </div>
      </div>

      <div class="rg-foot">
        <div class="rg-foot-part" id="m-reg-foot1" hidden>
          <button class="rg-bt rg-bt-p" type="button" id="m-reg-next" disabled onclick="regGoStep2()">다음</button>
        </div>
        <div class="rg-foot-part" id="m-reg-foot2">
          <p class="rg-err" id="m-reg-err" role="alert" hidden></p>
          <div class="rg-row">
            <button class="rg-bt rg-bt-l rg-bt-44" type="button" id="m-reg-prev" onclick="regGoStep1()" hidden>이전</button>
            <button class="rg-bt rg-bt-p is-off" type="button" id="m-reg-btn" onclick="doAuthRegister()" aria-disabled="true">가입하기</button>
          </div>
          <p class="rg-switch">이미 계정이 있으신가요? <a onclick="openAuthModal('login')">로그인</a></p>
        </div>
        <div class="rg-foot-part" id="m-reg-foot3" hidden>
          <button class="rg-bt rg-bt-p" type="button" onclick="openAuthModal('login')">로그인</button>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
// 비회원은 견적 요청 불가(2026-12-02 사용자 결정): 견적 요청 화면(/estimate.php)으로 가는 링크·버튼은 이동하지 않고 로그인 창을 띄운다
// (AI 상담 견적 카드·견적 요청하기 버튼, AI 빠른 상담 창 안내 링크 공통 — 상품 상세·머리 '견적보기'와 같은 방식)
window.TM_GUEST = <?= current_user() ? 'false' : 'true' ?>;
document.addEventListener('click', function (e) {
  if (!window.TM_GUEST) return;
  var a = e.target.closest ? e.target.closest('a[href]') : null;
  if (!a) return;
  var u; try { u = new URL(a.getAttribute('href'), location.href); } catch (err) { return; }
  if (u.origin !== location.origin || u.pathname !== '/estimate.php') return;
  e.preventDefault();
  openAuthModal('login');
}, true);
function openAuthModal(type) {
  ['login','register','admin'].forEach(function(t){ document.getElementById('modal-'+t).classList.remove('open'); });
  document.getElementById('modal-'+type).classList.add('open');
  document.body.style.overflow='hidden';
  if(type==='register'){loadRegLegalDocs();if(REG.step==='done')regResetAll();closeRegAddr();}
  setTimeout(function(){ var el=document.getElementById({login:'m-login-email',admin:'m-admin-email'}[type]||'m-reg-name'); if(el)el.focus(); },80);
}
function closeAuthModal() {
  ['login','register','admin'].forEach(function(t){ document.getElementById('modal-'+t).classList.remove('open'); });
  document.body.style.overflow='';
}
document.addEventListener('keydown',function(e){ if(e.key==='Escape')closeAuthModal(); });

function switchAuthTab(btn) {
  btn.closest('.auth-modal-tabs').querySelectorAll('.auth-modal-tab').forEach(function(b){ b.classList.remove('active'); });
  btn.classList.add('active');
}
// 회원가입 창(기업회원 2단계 — 마스터님 12-18 시안 확정). 단계: 'cs'(개인회원) | 1 | 2 | 'done'
var REG = { step: 'cs', bizOk: false, bizNo: '' };
function regEl(id){ return document.getElementById(id); }
function regShow(id, on){ var el=regEl(id); if(el) el.hidden=!on; }
function regRender(){
  var corp = regEl('m-reg-role').value === 'corporate', s = REG.step;
  regShow('m-reg-step1', s === 1);
  regShow('m-reg-form', s === 'cs' || s === 2);
  regShow('m-reg-done', s === 'done');
  regShow('m-reg-steps2', s === 2);
  regShow('m-reg-addr-sec', s === 2);
  regShow('m-reg-foot1', s === 1);
  regShow('m-reg-foot2', s === 'cs' || s === 2);
  regShow('m-reg-foot3', s === 'done');
  regShow('m-reg-prev', s === 2);
  regEl('m-reg-info-title').textContent = corp ? '담당자 정보' : '회원 정보';
  regEl('m-reg-name-label').innerHTML = (corp ? '담당자명' : '이름') + '<em>*</em>';
  regEl('m-reg-body').scrollTop = 0;
}
function switchRegTab(btn, role) {
  document.querySelectorAll('#modal-register .rg-tab').forEach(function(b){ b.classList.remove('on'); b.setAttribute('aria-selected','false'); });
  btn.classList.add('on'); btn.setAttribute('aria-selected','true');
  regEl('m-reg-role').value = role;
  REG.step = role === 'corporate' ? (REG.step === 2 ? 2 : 1) : 'cs';
  regHideErr();
  regRender();
}
function regGoStep1(){ REG.step = 1; regHideErr(); regRender(); }
function regGoStep2(){
  if (!REG.bizOk || !regEl('m-reg-company').value.trim()) return;
  REG.step = 2; regHideErr(); regRender();
  setTimeout(function(){ regEl('m-reg-name').focus(); }, 30);
}
function regSyncNext(){ regEl('m-reg-next').disabled = !(REG.bizOk && regEl('m-reg-company').value.trim()); }

// 사업자등록번호: 숫자만 받아 123-45-67890 으로 자동 하이픈
function regBizNoInput(el){
  var d = el.value.replace(/\D/g,'').slice(0,10);
  el.value = d.length > 5 ? d.slice(0,3)+'-'+d.slice(3,5)+'-'+d.slice(5) : (d.length > 3 ? d.slice(0,3)+'-'+d.slice(3) : d);
  el.classList.remove('bad');
  regBizChanged();
}
// 사업자등록번호 체크섬(서버 app/biz_verify.php 와 같은 규칙 — 국세청에 보내기 전 오타 걸러냄)
function regBizNoValid(no){
  var d = no.replace(/\D/g,'');
  if (d.length !== 10 || d === '0000000000') return false;
  var w=[1,3,7,1,3,7,1,3,5], s=0;
  for (var i=0;i<9;i++) s += (+d[i])*w[i];
  s += Math.floor((+d[8])*5/10);
  return (10 - s%10)%10 === +d[9];
}
function regBizChanged(){ regShow('m-reg-res', false); }
function regBizLock(on){
  ['m-reg-bizno','m-reg-ceo','m-reg-open'].forEach(function(id){ regEl(id).readOnly = on; });
  regShow('m-reg-verify', !on);
  regShow('m-reg-reinput', on);
  regShow('m-reg-co-sec', on);
}
var REG_ICON_OK = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="7" stroke="#004EA1" stroke-width="1.5"/><path d="M5 8.2l2 2 4-4.2" stroke="#004EA1" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
var REG_ICON_NO = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="7" stroke="#C0392B" stroke-width="1.5"/><path d="M8 4.5v4.2" stroke="#C0392B" stroke-width="1.5" stroke-linecap="round"/><circle cx="8" cy="11.2" r="0.9" fill="#C0392B"/></svg>';
function regBizResult(ok, lines){
  var box = regEl('m-reg-res');
  box.className = 'rg-res ' + (ok ? 'ok' : 'no');
  box.innerHTML = (ok ? REG_ICON_OK : REG_ICON_NO) + '<div>' + lines.filter(Boolean).map(function(t){ var p=document.createElement('p'); p.textContent=t; return p.outerHTML; }).join('') + '</div>';
  box.hidden = false;
}
async function regVerifyBiz(){
  var noEl = regEl('m-reg-bizno'), no = noEl.value, ceo = regEl('m-reg-ceo').value.trim(), open = regEl('m-reg-open').value;
  if (!regBizNoValid(no)) { noEl.classList.add('bad'); regBizResult(false, ['사업자등록번호 10자리를 정확히 입력해 주세요.']); return; }
  if (!ceo) { regBizResult(false, ['대표자명을 입력해 주세요.']); return; }
  if (!/^\d{8}$/.test(open)) { regBizResult(false, ['개업일자 8자리를 정확히 입력해 주세요.']); return; }
  var btn = regEl('m-reg-verify');
  btn.disabled = true; regShow('m-reg-verifying', true); regShow('m-reg-res', false);
  var d = null;
  try {
    var r = await fetch('/api/auth/biz-verify.php', {method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
      body: JSON.stringify({b_no:no, ceo:ceo, open_date:open})});
    d = await r.json().catch(function(){ return null; });
  } catch (e) { d = null; }
  btn.disabled = false; regShow('m-reg-verifying', false);
  // 조회가 안 되면(네트워크·서버 오류 포함) 다음 단계로 가지 않는다(마스터님 12-18 '국세청 조회 안 될 때 가입 막기')
  if (!d) { regBizResult(false, ['국세청 조회가 원활하지 않습니다. 잠시 후 다시 시도해 주세요.']); return; }
  if (d.ok) {
    REG.bizOk = true; REG.bizNo = no.replace(/\D/g,'');
    regBizResult(true, [d.message, d.tax_type ? '과세유형 ' + d.tax_type : '']);
    regBizLock(true); regSyncNext();
    setTimeout(function(){ regEl('m-reg-company').focus(); }, 30);
    return;
  }
  if (d.result === 'format') noEl.classList.add('bad');
  regBizResult(false, [d.message, d.result === 'mismatch' ? '사업자등록번호, 대표자명, 개업일자를 다시 확인해 주세요.' : (d.result === 'closed' && d.end_dt ? '폐업일자 ' + d.end_dt : '')]);
}
function regBizReinput(){
  REG.bizOk = false; REG.bizNo = '';
  regBizLock(false); regShow('m-reg-res', false); regSyncNext();
  regEl('m-reg-bizno').focus();
}

// 사업장 주소: 카카오(다음) 우편번호 서비스를 창 안에 넣어 보여 준다(키 없음 — postcode.map.kakao.com/guide)
function regLoadPostcode(cb){
  if (window.daum && window.daum.Postcode) { cb(); return; }
  var s = document.createElement('script');
  s.src = 'https://t1.kakaocdn.net/mapjsapi/bundle/postcode/prod/postcode.v2.js';
  s.onload = cb;
  s.onerror = function(){ closeRegAddr(); regShowErr('주소 검색을 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.'); };
  document.head.appendChild(s);
}
function openRegAddr(){
  regShow('m-reg-main-view', false); regShow('m-reg-addr-view', true);
  var box = regEl('m-reg-addr-box');
  box.innerHTML = '';
  regLoadPostcode(function(){
    new daum.Postcode({
      width: '100%', height: '100%', animation: false, hideMapBtn: true,
      theme: { bgColor: '#FFFFFF', searchBgColor: '#FFFFFF', queryTextColor: '#222222', postcodeTextColor: '#004EA1', emphTextColor: '#004EA1', outlineColor: '#DDDDDD' },
      oncomplete: function(data){
        var addr = data.roadAddress || data.jibunAddress;
        if (data.buildingName && data.apartment === 'Y') addr += ' (' + data.buildingName + ')';
        regEl('m-reg-zip').value = data.zonecode;
        regEl('m-reg-addr').value = addr;
        regShow('m-reg-addr-more', true);
        closeRegAddr();
        regHideErr();
        setTimeout(function(){ regEl('m-reg-addr-detail').focus(); }, 30);
      }
    }).embed(box, { autoClose: false });
  });
}
// /register.php·?signup=corporate|customer 로 들어오면 가입 창을 연다(기업회원은 1단계 사업자 확인부터)
document.addEventListener('DOMContentLoaded', function(){
  var m = /[?&]signup=(corporate|customer)\b/.exec(location.search);
  if (!m || !window.TM_GUEST) return;
  openAuthModal('register');
  if (m[1] === 'corporate') switchRegTab(regEl('m-reg-tab-corporate'), 'corporate');
});
function closeRegAddr(){ regShow('m-reg-addr-view', false); regShow('m-reg-main-view', true); regEl('m-reg-addr-box').innerHTML = ''; }

function regResetAll(){
  REG = { step: 'cs', bizOk: false, bizNo: '' };
  ['m-reg-bizno','m-reg-ceo','m-reg-open','m-reg-company','m-reg-name','m-reg-email','m-reg-pw','m-reg-pw2','m-reg-zip','m-reg-addr','m-reg-addr-detail'].forEach(function(id){ regEl(id).value=''; });
  regBizLock(false); regShow('m-reg-res', false); regShow('m-reg-addr-more', false); regSyncNext();
  toggleRegAgreeAll(false);
  var b = regEl('m-reg-btn'); b.disabled = false; b.textContent = '가입하기';
  switchRegTab(regEl('m-reg-tab-customer'), 'customer');
}

async function doAuthLogin() {
  var email=document.getElementById('m-login-email').value.trim();
  var pw=document.getElementById('m-login-pw').value;
  var err=document.getElementById('m-login-err');
  var btn=document.getElementById('m-login-btn');
  if(!email||!pw){authShowErr(err,'이메일과 비밀번호를 입력해주세요.');return;}
  btn.disabled=true;btn.textContent='로그인 중...';err.style.display='none';
  try{
    var r=await fetch('/api/auth/login.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({email:email,password:pw})});
    // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). JSON 이 아니면(서버 오류 페이지 등) 일반 문구
    var d=await r.json().catch(function(){return null;});
    if(d&&d.ok){ if(d.redirect){location.href=d.redirect;} else {location.reload();} }   // 관리자 계정은 /admin.php
    else{authShowErr(err,(d&&d.error)||'로그인에 실패했습니다.');btn.disabled=false;btn.textContent='로그인';}
  }catch{authShowErr(err,'네트워크 오류가 발생했습니다.');btn.disabled=false;btn.textContent='로그인';}
}

// 관리자 로그인: admin 계정만 세션 생성(서버 admin_only) → 바로 /admin.php
async function doAdminLogin() {
  var email=document.getElementById('m-admin-email').value.trim();
  var pw=document.getElementById('m-admin-pw').value;
  var err=document.getElementById('m-admin-err');
  var btn=document.getElementById('m-admin-btn');
  if(!email||!pw){authShowErr(err,'이메일과 비밀번호를 입력해주세요.');return;}
  btn.disabled=true;btn.textContent='로그인 중...';err.style.display='none';
  try{
    var r=await fetch('/api/auth/login.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({email:email,password:pw,admin_only:true})});
    // 닷홈은 4xx 응답 본문을 기본 오류 페이지로 바꾸므로 API 는 아이디·비밀번호 불일치도 200 + ok:false 로 보낸다.
    // JSON 이 아니면(서버 오류 페이지 등) 일반 문구
    var d=await r.json().catch(function(){return null;});
    if(d&&d.ok){location.href=d.redirect||'/admin.php';return;}
    authShowErr(err,(d&&d.error)||'로그인에 실패했습니다.');
  }catch{authShowErr(err,'네트워크 오류가 발생했습니다.');}
  btn.disabled=false;btn.textContent='관리자 로그인';
}

// 회원가입 동의(2안): 필수 3개를 모두 체크해야 가입. '모두 동의'는 3개를 한 번에 켜고 끔
var REG_AGREE_IDS=['m-reg-agree-terms','m-reg-agree-privacy','m-reg-agree-age'];
function regAgreeOk(){ return REG_AGREE_IDS.every(function(id){ return document.getElementById(id).checked; }); }
function syncRegAgree(){
  var ok=regAgreeOk();
  document.getElementById('m-reg-agree-all').checked=ok;
  var btn=document.getElementById('m-reg-btn');
  btn.classList.toggle('is-off',!ok);
  btn.setAttribute('aria-disabled',ok?'false':'true');
  if(ok){var err=document.getElementById('m-reg-err');if(err.dataset.agree==='1'){regHideErr();}}
}
function toggleRegAgreeAll(on){
  REG_AGREE_IDS.forEach(function(id){ document.getElementById(id).checked=on; });
  syncRegAgree();
}
// 약관·처리방침 전문: 창을 처음 열 때 한 번 불러온다(모든 페이지에 본문을 싣지 않게). 실패하면 전문 페이지 링크
function loadRegLegalDocs(){
  ['m-reg-terms-doc','m-reg-privacy-doc'].forEach(function(id){
    var box=document.getElementById(id);
    if(!box||box.dataset.loaded==='1')return;
    box.dataset.loaded='1';
    fetch(box.dataset.src,{credentials:'same-origin'})
      .then(function(r){ if(!r.ok)throw new Error('http'); return r.text(); })
      .then(function(html){ box.innerHTML=html; })   // 같은 사이트의 고정 문서 조각(사용자 입력 없음)
      .catch(function(){
        box.dataset.loaded='';
        box.innerHTML='<p class="auth-legal-loading">내용을 불러오지 못했습니다. <a href="'+box.dataset.full+'" target="_blank" rel="noopener">전문 보기</a></p>';
      });
  });
}

function regShowErr(msg){ var e=regEl('m-reg-err'); e.textContent=msg; e.hidden=false; }
function regHideErr(){ var e=regEl('m-reg-err'); e.hidden=true; e.dataset.agree=''; }

async function doAuthRegister() {
  var role=regEl('m-reg-role').value, corp=role==='corporate';
  var name=regEl('m-reg-name').value.trim();
  var co=corp?regEl('m-reg-company').value.trim():'';
  var email=regEl('m-reg-email').value.trim();
  var pw=regEl('m-reg-pw').value;
  var pw2=regEl('m-reg-pw2').value;
  var zip=regEl('m-reg-zip').value.trim(), addr=regEl('m-reg-addr').value.trim(), addrDetail=regEl('m-reg-addr-detail').value.trim();
  var btn=regEl('m-reg-btn');
  regHideErr();
  if(corp&&(!REG.bizOk||!co)){regGoStep1();return;}
  if(!name){regShowErr(corp?'담당자명을 입력해 주세요.':'이름을 입력해 주세요.');return;}
  if(!email){regShowErr('이메일을 입력해 주세요.');return;}
  if(pw.length<8){regShowErr('비밀번호는 8자 이상이어야 합니다.');return;}
  if(pw!==pw2){regShowErr('비밀번호가 일치하지 않습니다.');return;}
  if(corp&&(!zip||!addr)){regShowErr('사업장 주소를 검색해 주세요.');return;}
  if(!regAgreeOk()){regShowErr('필수 항목에 모두 동의해 주세요.');regEl('m-reg-err').dataset.agree='1';return;}
  btn.disabled=true;btn.textContent='처리 중...';
  var body={role:role,name:name,company_name:co,email:email,password:pw,agree_terms:true,agree_privacy:true,age_14:true};
  if(corp){body.biz_no=REG.bizNo;body.biz_zip=zip;body.biz_address=addr;body.biz_address_detail=addrDetail;}
  try{
    var r=await fetch('/api/auth/register.php',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify(body)});
    // 오류도 200 + ok:false 로 온다. JSON 이 아니면(서버 오류 페이지 등) 일반 문구
    var d=await r.json().catch(function(){return null;});
    btn.disabled=false;btn.textContent='가입하기';
    if(d&&d.ok){
      regEl('m-reg-done-title').textContent=corp?'기업회원 가입이 완료되었습니다':'회원가입이 완료되었습니다';
      regEl('m-reg-done-text').innerHTML='';
      if(corp){
        regEl('m-reg-done-text').append(co+' 담당자님, 환영합니다.',document.createElement('br'),'로그인 후 기업회원 가격으로 견적을 받아 보세요.');
      }else{
        regEl('m-reg-done-text').textContent='로그인 후 이용해 주세요.';
      }
      REG.step='done';regRender();
      return;
    }
    // 사업자 확인이 만료됐으면(30분) 1단계로 돌려 다시 확인
    if(d&&d.step===1){regBizReinput();regGoStep1();regBizResult(false,[d.error]);return;}
    regShowErr((d&&d.error)||'가입에 실패했습니다.');
  }catch(e){btn.disabled=false;btn.textContent='가입하기';regShowErr('네트워크 오류가 발생했습니다.');}
}
function authShowErr(el,msg){el.textContent=msg;el.style.display='block';}

function openDaumPost(target) {
  function _open() {
    new daum.Postcode({
      oncomplete: function(data) {
        var zip = data.zonecode;
        var addr = data.roadAddress || data.jibunAddress;
        if (data.buildingName && data.apartment === 'Y') addr += ' (' + data.buildingName + ')';
        // 가입 창 주소 칸은 없앴다(2026-11-30) — 마이페이지 주소 칸만
        document.getElementById('p-zip').value = zip;
        document.getElementById('p-addr').value = addr;
        document.getElementById('p-addr-detail').focus();
      }
    }).open();
  }
  if (window.daum && window.daum.Postcode) { _open(); return; }
  var s = document.createElement('script');
  s.src = 'https://t1.kakaocdn.net/mapjsapi/bundle/postcode/prod/postcode.v2.js';
  s.onload = _open;
  document.head.appendChild(s);
}
</script>

<main>
    <?php
}

function render_footer(): void
{
    ?>
</main>

<!-- ── 푸터 ──────────────────────────────────────────────── -->
<footer class="site-footer">
    <div class="footer-inner">
        <div class="footer-company">
            <p>상호 <?= e(SITE_COMPANY_NAME) ?> &nbsp; 대표이사 김동의</p>
            <p>주소 <?= e(SITE_COMPANY_ADDRESS) ?></p>
            <p>전화 <?= e(SITE_CONTACT_PHONE) ?> &nbsp; 이메일 <?= e(SITE_CONTACT_EMAIL) ?></p>
            <p>사업자등록번호 263-87-03481 <a class="footer-bizcheck" href="https://www.ftc.go.kr/bizCommPop.do?wrkr_no=<?= e(SITE_BIZ_NO) ?>" target="_blank" rel="noopener">사업자정보확인</a> &nbsp; 통신판매업신고번호 2026-서울금천-2493</p>
            <p>호스팅 제공자 애니시큐어 주식회사(닷홈)</p>
            <p>영업시간 평일 09:00 ~ 18:00</p>
            <p class="footer-legal"><a href="/terms.php">이용약관</a><span class="footer-legal-sep" aria-hidden="true">|</span><a href="/privacy.php">개인정보 처리방침</a></p>
            <p>Copyright &copy; 2026 BMI C&amp;S Co., Ltd. All rights reserved.</p>
        </div>
    </div>
</footer>

<script>
document.addEventListener('DOMContentLoaded', () => {
    // 컬럼 너비 균등 조정 — 데스크톱 가로 배치 기준. 768px 이하는 세로 목록(styles.css)이라 재지 않고, 넓어지면(가로 회전 등) 그때 1회
    function equalizeMegaCols() {
        document.querySelectorAll('.mega-panel').forEach(panel => {
            panel.style.cssText = 'display:block;visibility:hidden;pointer-events:none';
            let maxW = 0;
            panel.querySelectorAll('.mega-col').forEach(col => {
                maxW = Math.max(maxW, col.offsetWidth);
            });
            panel.style.cssText = '';
            if (maxW > 0) {
                panel.querySelectorAll('.mega-col').forEach(col => {
                    col.style.width  = maxW + 'px';
                    col.style.minWidth = maxW + 'px';
                });
            }
        });
    }
    var megaNarrow = window.matchMedia ? window.matchMedia('(max-width: 768px)') : { matches: false };
    if (!megaNarrow.matches) {
        equalizeMegaCols();
    } else if (megaNarrow.addEventListener) {
        megaNarrow.addEventListener('change', function onWide() {
            if (megaNarrow.matches) return;
            megaNarrow.removeEventListener('change', onWide);
            equalizeMegaCols();
        });
    }

    // 메가메뉴 hover 딜레이 — 대각선 이동 시 패널이 바로 닫히는 문제 해결
    // 터치 화면(768px 이하 또는 hover 가 없는 기기)은 hover 로 열지 않고, 대분류를 누르면 하위 자재 목록을 펼치고/접는다(아래 click).
    // (탭 때 mouseenter 로 패널이 바뀌면 iOS 는 click 을 보내지 않아 두 번 눌러야 하고, Android 는 바로 첫 하위 카테고리로 이동해 버림)
    var megaTouch = window.matchMedia ? window.matchMedia('(max-width: 768px), (hover: none)') : { matches: false };
    var allItems = Array.from(document.querySelectorAll('.mega-item'));
    function closeAllMega() {
        allItems.forEach(function(it) {
            clearTimeout(it._mTimer);
            it.classList.remove('is-open');
            var t = it.querySelector('.mega-tab[aria-expanded]');
            if (t) t.setAttribute('aria-expanded', 'false');
        });
    }
    allItems.forEach(function(item) {
        var panel = item.querySelector('.mega-panel');
        var tab   = item.querySelector('.mega-tab');

        function open() {
            if (megaTouch.matches) return;
            // 다른 항목 닫기 (타이머 취소 포함)
            allItems.forEach(function(other) {
                if (other !== item) {
                    clearTimeout(other._mTimer);
                    other.classList.remove('is-open');
                }
            });
            clearTimeout(item._mTimer);
            item.classList.add('is-open');
        }
        function startClose() {
            if (megaTouch.matches) return;   // 터치 화면은 바깥 누르기·Esc·대분류 다시 누르기로 닫음
            item._mTimer = setTimeout(function() {
                item.classList.remove('is-open');
            }, 200);
        }

        item.addEventListener('mouseenter', open);
        item.addEventListener('mouseleave', startClose);
        if (panel) {
            panel.addEventListener('mouseenter', open);
            panel.addEventListener('mouseleave', startClose);
        }

        // 터치 화면: 대분류 누르기 = 하위 자재 목록 펼치기/접기 (마우스 화면은 기존처럼 링크 이동)
        if (panel && tab) {
            if (megaTouch.matches) tab.setAttribute('aria-expanded', 'false');
            tab.addEventListener('click', function(e) {
                if (!megaTouch.matches) return;
                e.preventDefault();
                var willOpen = !item.classList.contains('is-open');
                closeAllMega();
                if (willOpen) {
                    item.classList.add('is-open');
                    tab.setAttribute('aria-expanded', 'true');
                    panel.scrollTop = 0;
                }
            });
        }
    });
    // 터치 화면: 펼친 목록 밖을 누르거나 Esc → 닫기
    document.addEventListener('click', function(e) {
        if (megaTouch.matches && !(e.target.closest && e.target.closest('.mega-item.is-open'))) closeAllMega();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && megaTouch.matches) closeAllMega();
    });

    // 모바일(768px 이하): 아래로 스크롤하면 상단 헤더(로고·메뉴·대분류 2~3줄)를 숨겨 본문을 넓게, 위로 스크롤하면 다시 표시.
    // 검색 줄·로그인 창·대분류 하위 목록이 열려 있으면 숨기지 않는다. AI 상담 화면(mode-chat)은 화면 고정 배치라 제외(CSS도 제외).
    (function () {
        var header = document.querySelector('.site-header');
        if (!header || document.body.classList.contains('mode-chat') || !window.matchMedia) return;
        var mq = window.matchMedia('(max-width: 768px)');
        var lastY = window.scrollY, ticking = false;
        function busy() {
            var sw = document.getElementById('header-search-wrap');
            return (sw && sw.classList.contains('open')) || document.querySelector('.auth-overlay.open') || document.querySelector('.mega-item.is-open');
        }
        function update() {
            ticking = false;
            var y = Math.max(0, window.scrollY), dy = y - lastY;
            if (!mq.matches || busy() || y <= header.offsetHeight) {
                header.classList.remove('is-scroll-hidden');
            } else if (dy > 6) {
                header.classList.add('is-scroll-hidden');
            } else if (dy < -6) {
                header.classList.remove('is-scroll-hidden');
            } else {
                return; // 작은 움직임은 기준점 유지
            }
            lastY = y;
        }
        window.addEventListener('scroll', function () {
            if (!ticking) { ticking = true; window.requestAnimationFrame(update); }
        }, { passive: true });
        // 키보드로 헤더 안 링크에 초점이 가면 다시 표시
        header.addEventListener('focusin', function () { header.classList.remove('is-scroll-hidden'); });
    })();
});
</script>
<?php render_quick_chat(); ?>
</body>
</html>
    <?php
}

/**
 * 우측 하단 'AI 빠른 견적' 창(케이토목식 짧은 상담, 비교용 — 사용자 결정 2026-11-23). 화면은 'AI 빠른 상담 창(After)' 시안(2026-11-25):
 * 머리 아이콘 버튼·[대화|견적 목록] 탭·아래에서 올라오는 안내 시트(도움말·사진 올리기·이전 대화).
 * 기능 스위치(app/features.php FEATURE_AI_QUICK_CHAT)에 맞는 사용자에게만, AI 상담 화면(chat)에서는 빼고 출력.
 */
function render_quick_chat(): void
{
    $user = current_user();
    if (($GLOBALS['__layout_mode'] ?? '') === 'chat' || !ai_quick_chat_visible($user)) {
        return;
    }
    // 캐시버스팅: 운영은 app/ 과 웹루트(/html)가 떨어져 있어 __DIR__ 기준 경로로는 파일을 못 찾는다(빈 버전 → 옛 JS 캐시, 2026-11-24) — 웹루트 기준
    $root  = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '') ?: __DIR__ . '/../public';
    $v     = (string) @filemtime($root . '/assets/quick-chat.js') . '-' . (string) @filemtime($root . '/assets/quick-chat.css') . '-' . (string) @filemtime($root . '/assets/qty-tip.js')
           . '-' . (string) @filemtime($root . '/assets/freight-region.js') . '-' . (string) @filemtime($root . '/assets/freight-region.css');
    ?>
<link rel="stylesheet" href="/assets/freight-region.css?v=<?= e($v) ?>">
<link rel="stylesheet" href="/assets/quick-chat.css?v=<?= e($v) ?>">
<?php
    $photo   = ai_quick_photo_enabled();
    $compare = $photo && ai_compare_quote_enabled();   // 비교견적(12-09) — 사진을 토목몰 가격과 비교(회원 전용)
    $doc     = '<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg>';
    $xIcon   = '<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
    $frData  = freight_region_js_data();   // 견적 목록 도착지·경유지 = 견적 요청 화면과 같은 시·도 + 시·군·구 목록(12-10 시안 QuickListFreightAfter)
    ?>
<button type="button" class="qc-fab" id="qc-fab" aria-controls="qc-panel" aria-expanded="false">
    <?= sprintf($doc, 20) ?>
    <span>AI 빠른 상담</span>
</button>
<section class="qc-panel" id="qc-panel" data-fr="<?= e((string) json_encode($frData, JSON_UNESCAPED_UNICODE)) ?>" data-photo="<?= $photo ? '1' : '0' ?>" data-pick="<?= ai_quick_pick_table_enabled() ? '1' : '0' ?>" data-compare="<?= $compare ? '1' : '0' ?>" role="dialog" aria-labelledby="qc-title" hidden>
    <header class="qc-head">
        <span class="qc-logo"><?= sprintf($doc, 18) ?></span>
        <h2 class="qc-title" id="qc-title">AI 빠른 상담</h2>
        <button type="button" class="qc-ib qc-hb" id="qc-new"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12.5V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h2v3.5l4-3.5h2"/><path d="M18.5 15v6M15.5 18h6"/></svg><span>새 대화</span></button>
        <button type="button" class="qc-ib qc-hb" id="qc-home"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13.5V20h-6.5"/><path d="M20 20l-8-8"/><path d="M4 10V4h6"/></svg><span>처음 위치</span></button>
        <button type="button" class="qc-ib qc-hb" id="qc-help-btn"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.5a2.5 2.5 0 1 1 3.4 2.3c-.6.3-1 .8-1 1.5v.4"/><path d="M12 16.8h.01"/></svg><span>도움말</span></button>
        <button type="button" class="qc-ib qc-hb" id="qc-close"><?= sprintf($xIcon, 18) ?><span>닫기</span></button>
    </header>
    <div class="qc-tabs" role="tablist" aria-label="보기 전환">
        <button type="button" class="qc-tab" id="qc-tab-chat" role="tab" aria-controls="qc-view-chat" aria-selected="true">대화</button>
        <button type="button" class="qc-tab" id="qc-tab-list" role="tab" aria-controls="qc-view-list" aria-selected="false" tabindex="-1">견적 목록<span class="qc-badge" id="qc-badge">0</span></button>
    </div>
    <div class="qc-view" id="qc-view-chat" role="tabpanel" aria-labelledby="qc-tab-chat">
        <div class="qc-body" id="qc-body"><div class="qc-log" id="qc-log" aria-live="polite"></div></div>
        <form class="qc-composer" id="qc-form">
            <div class="qc-input-box">
<?php if ($photo): ?>
                <button type="button" class="qc-ib" id="qc-attach" aria-label="견적서 사진 첨부" title="견적서 사진 첨부"><svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11.5l-7.8 7.8a5 5 0 0 1-7.1-7.1l8.2-8.2a3.4 3.4 0 0 1 4.8 4.8l-8.1 8.1a1.7 1.7 0 0 1-2.4-2.4l7.4-7.4"/></svg></button>
<?php endif; ?>
                <label class="qc-sr" for="qc-input">자재·규격·수량</label>
                <textarea id="qc-input" rows="1" maxlength="200" placeholder="자재·규격·수량을 적어 주세요"></textarea>
                <button type="submit" class="qc-send" id="qc-send" aria-label="보내기" disabled><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M6 11l6-6 6 6"/></svg></button>
            </div>
        </form>
    </div>
    <div class="qc-view" id="qc-view-list" role="tabpanel" aria-labelledby="qc-tab-list" hidden>
        <div class="qc-list" id="qc-list"></div>
        <div class="qc-list-foot">
            <button type="button" class="qc-btn qc-sec" id="qc-back">대화로 돌아가기</button>
            <button type="button" class="qc-btn qc-pri" id="qc-request">견적 요청하기</button>
        </div>
    </div>
    <div class="qc-toast" id="qc-toast" role="status" aria-live="polite" hidden></div>
    <div class="qc-sheet-wrap" id="qc-sheet" hidden>
        <div class="qc-sheet" role="dialog" aria-modal="true" aria-labelledby="qc-sheet-title">
            <div class="qc-sheet-head">
                <h3 class="qc-sheet-title" id="qc-sheet-title"></h3>
                <button type="button" class="qc-ib" id="qc-sheet-close" aria-label="닫기"><?= sprintf($xIcon, 18) ?></button>
            </div>
            <div class="qc-sheet-part" data-sheet="help" data-title="이렇게 쓰세요" hidden>
                <ol class="qc-steps">
                    <li><b>1</b><span>현장·자재·규격·수량을 한 번에 적어 주세요. 예: 주차장 배수로 그레이팅 폭 300, 20m</span></li>
<?php if (ai_quick_pick_table_enabled()): ?>
                    <li><b>2</b><span>맞는 제품을 추천해 드려요. 원하는 제품의 [담기]를 누르면 견적 목록에 담겨요. 수량을 모르면 설치 길이·면적만 말해도 돼요.</span></li>
<?php else: ?>
                    <li><b>2</b><span>맞는 제품을 찾아 견적 목록에 바로 담아요. 수량을 모르면 설치 길이·면적만 말해도 돼요.</span></li>
<?php endif; ?>
                    <li><b>3</b><span>[견적 목록]에서 수량을 고치고 배송 지역을 고르면 운반비까지 계산돼요.</span></li>
                    <li><b>4</b><span>[견적 요청하기]를 누르면 사이트 견적 요청 화면으로 이어져요.</span></li>
                    <li><b>5</b><span>상담 버튼과 창 윗부분을 끌어서 원하는 곳으로 옮길 수 있어요. 또한, 상담창의 가장자리나 모서리를 끌어서 원하는 크기로 조절할 수 있어요.</span></li>
                </ol>
            </div>
<?php if ($photo): ?>
            <div class="qc-sheet-part" data-sheet="photo" data-title="비교견적 해보기" hidden>
                <ul class="qc-guide">
<?php if ($compare): ?>
                    <li>다른 곳에서 받은 견적서 사진을 올리면 같은 제품을 토목몰 가격으로 비교해 드려요.</li>
                    <li>사진 한 장에 품목 10개까지 읽어요. 10개가 넘으면 10개씩 나눠 찍어 올려 주세요.</li>
                    <li>사진에서 품목·규격·수량·단가만 읽고, 상호·이름·연락처 같은 정보는 사용하지 않아요.</li>
<?php else: ?>
                    <li>견적서·자재 목록 사진을 올리면 AI가 품목을 찾아 견적 목록에 바로 담아 드려요.</li>
                    <li>사진에서 품목·규격·수량만 읽고, 이름·연락처 같은 개인정보는 사용하지 않아요.</li>
<?php endif; ?>
                    <li>jpg·png 형식, 10MB 이하 사진만 올릴 수 있어요.</li>
                </ul>
                <div class="qc-drop" id="qc-drop" role="button" tabindex="0" aria-label="사진을 끌어다 놓거나 눌러서 올리기">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="1.8"/><path d="M21 16l-5-5-9 9"/></svg>
                    <span class="qc-drop-main">사진을 여기로 끌어다 놓으세요</span>
                    <span class="qc-drop-sub">jpg·png · 10MB 이하</span>
                </div>
                <button type="button" class="qc-btn qc-pri qc-pick" id="qc-pick"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>사진 업로드</button>
                <input type="file" id="qc-file" accept="image/jpeg,image/png" hidden>
            </div>
<?php endif; ?>
            <div class="qc-sheet-part" data-sheet="history" data-title="이전 대화" hidden>
                <div class="qc-hist" id="qc-hist"></div>
            </div>
        </div>
    </div>
</section>
<?php if (consult_cta_visible($user)):   // 카카오톡 채널 1:1 상담 안내 — 로그인한 계정에만(비회원 제외, 사용자 결정 2026-11-30)
        $cv = (string) @filemtime($root . '/assets/consult-request.js') . '-' . (string) @filemtime($root . '/assets/consult-request.css'); ?>
<link rel="stylesheet" href="/assets/consult-request.css?v=<?= e($cv) ?>">
<script src="/assets/consult-request.js?v=<?= e($cv) ?>"></script>
<?php endif; ?>
<script src="/assets/qty-tip.js?v=<?= e($v) ?>"></script>
<script src="/assets/freight-region.js?v=<?= e($v) ?>"></script>
<script src="/assets/quick-chat.js?v=<?= e($v) ?>"></script>
    <?php
}
