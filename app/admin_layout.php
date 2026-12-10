<?php
declare(strict_types=1);

function render_admin_header(string $title, string $activeMenu = ''): void
{
    $menus = [
        ['section' => '현황'],
        ['key' => 'dashboard',  'label' => '대시보드',   'url' => '/admin.php'],
        ['key' => 'stats',      'label' => '통계',       'url' => '/admin-stats.php'],
        ['section' => '운영'],
        ['key' => 'users',      'label' => '회원관리',   'url' => '/admin-users.php'],
        ['key' => 'orders',     'label' => '주문관리',   'url' => '/admin-orders.php'],
        ['key' => 'estimates',  'label' => '견적관리',   'url' => '/admin-estimates.php'],
        ['key' => 'withdraw-reasons', 'label' => '탈퇴 사유', 'url' => '/admin-withdraw-reasons.php'],
        ['section' => '콘텐츠'],
        ['key' => 'products',   'label' => '제품관리',   'url' => '/admin-products.php'],
        ['key' => 'categories', 'label' => '카테고리',   'url' => '/admin-categories.php'],
        ['section' => 'AI/데이터'],
        ['key' => 'chat-logs',  'label' => 'AI 상담로그','url' => '/admin-chat-logs.php'],
        ['key' => 'compare-reports', 'label' => '비교견적 오류 신고', 'url' => '/admin-compare-reports.php'],
        ['key' => 'rag-docs',   'label' => 'RAG 문서',   'url' => '/admin-rag-docs.php'],
    ];
    ?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= htmlspecialchars($title, ENT_QUOTES) ?> — 관리자</title>
    <link rel="stylesheet" href="/assets/fonts.css">
    <style>
    *{box-sizing:border-box;margin:0;padding:0}
    body{font-family:'Paperlogy',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#f0f2f5;color:#1a2035}
    .adm-layout{display:flex;min-height:100vh}
    /* 사이드바 */
    .adm-sidebar{width:220px;background:#1a2035;flex-shrink:0;display:flex;flex-direction:column;position:sticky;top:0;height:100vh;overflow-y:auto}
    .adm-logo{padding:22px 20px 18px;border-bottom:1px solid rgba(255,255,255,.08)}
    .adm-logo-mark{font-size:18px;font-weight:800;color:#fff;letter-spacing:-.5px}
    .adm-logo-sub{font-size:10px;color:rgba(255,255,255,.35);margin-top:3px;letter-spacing:1.5px;text-transform:uppercase}
    .adm-nav{padding:10px 0;flex:1}
    .adm-nav-section{font-size:10px;font-weight:700;color:rgba(255,255,255,.22);padding:14px 20px 5px;letter-spacing:1px;text-transform:uppercase}
    .adm-nav a{display:flex;align-items:center;gap:10px;padding:11px 20px;font-size:13px;font-weight:600;color:rgba(255,255,255,.5);text-decoration:none;border-left:3px solid transparent;transition:all .15s}
    .adm-nav a:hover{color:rgba(255,255,255,.9);background:rgba(255,255,255,.04)}
    .adm-nav a.active{color:#fff;background:rgba(0,78,161,.4);border-left-color:#004EA1}
    .adm-nav a svg{flex-shrink:0;opacity:.7}
    .adm-nav a.active svg{opacity:1}
    .adm-sidebar-foot{padding:16px 20px;border-top:1px solid rgba(255,255,255,.07)}
    .adm-sidebar-foot a{font-size:12px;color:rgba(255,255,255,.35);text-decoration:none;display:flex;align-items:center;gap:6px}
    .adm-sidebar-foot a:hover{color:rgba(255,255,255,.65)}
    /* 메인 */
    .adm-main{flex:1;min-width:0;display:flex;flex-direction:column}
    .adm-topbar{background:#fff;border-bottom:1px solid #e8eaed;padding:0 28px;height:52px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100}
    .adm-topbar-title{font-size:14px;font-weight:700;color:#1a2035}
    .adm-topbar-user{font-size:12px;color:#888}
    .adm-src{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
    .adm-src form{margin:0}
    .adm-src-l{font-size:12px;color:#888}
    .adm-src-b{height:32px;padding:0 10px;border:1px solid #c5cad3;border-radius:4px;background:#fff;color:#444;font-size:12px;font-weight:600;cursor:pointer;font-family:inherit;white-space:nowrap}
    .adm-src-b:hover{border-color:#004EA1;color:#004EA1}
    .adm-src-b.on{background:#004EA1;border-color:#004EA1;color:#fff}
    @media (max-width:640px){.adm-topbar{height:auto;min-height:52px;flex-wrap:wrap;gap:6px 10px;padding:8px 16px}}   /* 좁은 화면: '사이트 보기' 버튼이 다음 줄로(가로 넘침 방지) */
    .adm-content{padding:24px 28px;flex:1}
    /* 공통 컴포넌트 */
    .page-heading{font-size:20px;font-weight:800;color:#1a2035;margin-bottom:20px}
    .card{background:#fff;border-radius:8px;border:1px solid #e8eaed;overflow:hidden}
    .card-header{display:flex;align-items:center;justify-content:space-between;padding:14px 20px;border-bottom:1px solid #e8eaed}
    .card-title{font-size:14px;font-weight:700;color:#1a2035}
    .adm-table{width:100%;border-collapse:collapse;font-size:13px}
    .adm-table th{background:#f8f9fb;padding:9px 14px;text-align:left;font-weight:600;color:#555;border-bottom:1px solid #e8eaed;white-space:nowrap}
    .adm-table td{padding:9px 14px;border-bottom:1px solid #f0f0f0;color:#333;vertical-align:middle}
    .adm-table tr:last-child td{border-bottom:none}
    .adm-table tr:hover td{background:#f8f9fb}
    .badge{display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600}
    .badge-on{background:#e8f5e9;color:#2e7d32}
    .badge-off{background:#fce4ec;color:#c62828}
    .badge-pending{background:#fff3e0;color:#e65100}
    .badge-done{background:#e8f5e9;color:#2e7d32}
    .btn{height:36px;padding:0 16px;border:none;border-radius:4px;font-size:13px;font-weight:600;cursor:pointer}
    .btn-primary{background:#004EA1;color:#fff}
    .btn-primary:hover{background:#003A7A}
    .btn-secondary{background:#f0f2f5;color:#444}
    .btn-secondary:hover{background:#e4e6ea}
    .btn-danger{background:#fce4ec;color:#c62828}
    .btn-sm{height:28px;padding:0 10px;font-size:12px;border:none;border-radius:4px;cursor:pointer;font-weight:600}
    .btn-sm-edit{background:#e8f0fe;color:#004EA1}
    .btn-sm-del{background:#fce4ec;color:#c62828}
    /* 툴바 */
    .toolbar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px}
    .toolbar input,.toolbar select{height:36px;border:1px solid #e8eaed;border-radius:4px;padding:0 12px;font-size:13px;background:#fff;outline:none}
    .toolbar input:focus,.toolbar select:focus{border-color:#004EA1}
    .toolbar input{min-width:200px}
    /* 모달 */
    .modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:9000;align-items:center;justify-content:center}
    .modal-overlay.open{display:flex}
    .modal-box{background:#fff;border-radius:8px;padding:28px;width:560px;max-width:95vw;max-height:90vh;overflow-y:auto;position:relative}
    .modal-box h3{font-size:16px;font-weight:700;margin-bottom:20px}
    .modal-close{position:absolute;top:14px;right:16px;background:none;border:none;cursor:pointer;color:#888;line-height:1}
    .form-field{display:flex;flex-direction:column;gap:4px;margin-bottom:14px}
    .form-field label{font-size:12px;font-weight:600;color:#666}
    .form-field input,.form-field select,.form-field textarea{border:1px solid #e8eaed;border-radius:4px;padding:8px 10px;font-size:13px;width:100%;background:#fff;outline:none}
    .form-field input:focus,.form-field select:focus,.form-field textarea:focus{border-color:#004EA1}
    .form-2col{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    .form-3col{display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px}
    .modal-footer{display:flex;justify-content:flex-end;gap:10px;margin-top:20px}
    /* 페이지네이션 */
    .pagination{display:flex;gap:5px;justify-content:center;align-items:center;margin-top:16px;flex-wrap:wrap}
    .page-btn{min-width:32px;height:32px;padding:0 6px;border:1px solid #e8eaed;border-radius:4px;background:#fff;cursor:pointer;font-size:13px;color:#444}
    .page-btn.active{background:#004EA1;color:#fff;border-color:#004EA1}
    .page-btn.page-nav{padding:0 12px}
    .page-btn:disabled{opacity:.4;cursor:default}
    .page-gap{align-self:center;padding:0 2px;color:#aaa;font-size:13px}
    /* 숫자 카드(대시보드·통계 공통) — 2026-11-17 admin.php 에서 옮김(통계 화면에 스타일이 없어 깨져 보였음) */
    .kpi-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(200px,100%),1fr));gap:14px;margin-bottom:24px}   /* 좁은 화면에서도 화면 폭을 넘지 않게 */
    .kpi-card{background:#fff;border-radius:8px;padding:18px 20px;display:flex;align-items:center;gap:14px;border:1px solid #e8eaed}
    .kpi-icon{width:44px;height:44px;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
    .kpi-icon.blue{background:#e8f0fe;color:#004EA1}
    .kpi-icon.green{background:#e8f5e9;color:#2e7d32}
    .kpi-icon.orange{background:#fff3e0;color:#e65100}
    .kpi-icon.purple{background:#f3e8ff;color:#6d28d9}
    .kpi-icon.red{background:#fce4ec;color:#c62828}
    .kpi-val{font-size:26px;font-weight:800;color:#1a2035;line-height:1}
    .kpi-label{font-size:11px;color:#888;margin-top:3px}
    /* 폰·태블릿(900px 이하, 2026-11-17): 왼쪽 메뉴를 숨기고 위쪽 '메뉴' 버튼으로 여닫는다. 표는 카드 안에서 가로로 밀어 본다 */
    .adm-menu-btn{display:none}
    .adm-backdrop{display:none}
    @media (max-width:900px){
        .adm-sidebar{position:fixed;left:0;top:0;bottom:0;width:240px;max-width:82vw;z-index:9500;transform:translateX(-100%);transition:transform .2s;visibility:hidden}
        body.adm-nav-open .adm-sidebar{transform:none;visibility:visible}
        body.adm-nav-open .adm-backdrop{display:block;position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:9400}
        body.adm-nav-open{overflow:hidden}
        .adm-menu-btn{display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;margin-left:-8px;border:none;background:none;color:#1a2035;cursor:pointer;border-radius:4px;flex-shrink:0}
        .adm-menu-btn:focus-visible{outline:2px solid #004EA1}
        .adm-topbar-l{display:flex;align-items:center;gap:4px;min-width:0}
        .adm-content{padding:16px}
        .card{overflow-x:auto}
        .toolbar input,.toolbar select{min-width:0;max-width:100%;flex:1 1 140px}
        .form-2col,.form-3col{grid-template-columns:1fr}
        .modal-box{padding:22px 18px}
    }
    </style>
</head>
<body>
<div class="adm-layout">
    <aside class="adm-sidebar" id="adm-sidebar">
        <div class="adm-logo">
            <div class="adm-logo-mark">비엠아이</div>
            <div class="adm-logo-sub">Admin Panel</div>
        </div>
        <nav class="adm-nav">
            <?php foreach ($menus as $m): ?>
            <?php if (isset($m['section'])): ?>
            <div class="adm-nav-section"><?= $m['section'] ?></div>
            <?php else: ?>
            <a href="<?= $m['url'] ?>" class="<?= $activeMenu === $m['key'] ? 'active' : '' ?>">
                <?= _adm_icon($m['key']) ?><?= $m['label'] ?>
            </a>
            <?php endif; ?>
            <?php endforeach; ?>
        </nav>
        <div class="adm-sidebar-foot">
            <a href="/index.php">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
                사이트로 돌아가기
            </a>
        </div>
    </aside>
    <main class="adm-main">
        <div class="adm-topbar">
            <div class="adm-topbar-l"><button type="button" class="adm-menu-btn" aria-label="메뉴 열기" aria-expanded="false" aria-controls="adm-sidebar" onclick="admNav(true)"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button><span class="adm-topbar-title"><?= htmlspecialchars($title, ENT_QUOTES) ?></span></div>
            <?php // 사이트 보기 출처(이 관리자 세션에만): 케이토목 = 기존 화면, 상용콘크리트 = 상용콘크리트 목록·상세 미리보기(app/syc_catalog.php)
            // 고객 화면을 상용콘크리트로 전환한 뒤(app/syc_publish.php)에는 미리보기가 필요 없어 버튼을 숨긴다
            require_once __DIR__ . '/syc_catalog.php';
            $sycOn = ($_SESSION['site_source'] ?? 'syc') !== 'ktomok';   // 관리자 기본 = 상용콘크리트 보기 ?>
            <?php if (syc_catalog_mode() === 'ktomok'): ?>
            <div class="adm-src" role="group" aria-label="사이트 보기">
                <span class="adm-src-l">사이트 보기</span>
                <form method="post" action="/api/admin/site-source.php"><input type="hidden" name="source" value="ktomok"><input type="hidden" name="return" value="/index.php"><button type="submit" class="adm-src-b<?= $sycOn ? '' : ' on' ?>" aria-pressed="<?= $sycOn ? 'false' : 'true' ?>" formtarget="_blank">케이토목으로 보기</button></form>
                <form method="post" action="/api/admin/site-source.php"><input type="hidden" name="source" value="syc"><input type="hidden" name="return" value="/syc-products.php"><button type="submit" class="adm-src-b<?= $sycOn ? ' on' : '' ?>" aria-pressed="<?= $sycOn ? 'true' : 'false' ?>" formtarget="_blank">상용콘크리트로 보기</button></form>
            </div>
            <?php endif; ?>
        </div>
        <div class="adm-content">
<?php
}

function _adm_icon(string $key): string
{
    return match($key) {
        'dashboard'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>',
        'products'   => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>',
        'categories' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>',
        'estimates'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14,2 14,8 20,8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>',
        'users'      => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'orders'     => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><rect x="1" y="3" width="15" height="13" rx="1"/><path d="M16 8h4l3 5v3h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>',
        'stats'      => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
        'chat-logs'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
        'rag-docs'   => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>',
        // 탈퇴 사유(11-30 디자인 확정): 회원관리와 같은 선 모양, 사람 + X
        'withdraw-reasons' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="flex-shrink:0"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="18" y1="8" x2="23" y2="13"/><line x1="23" y1="8" x2="18" y2="13"/></svg>',
        // 비교견적 오류 신고(12-10): 고객 화면 '오류 신고하기'와 같은 경광등 모양
        'compare-reports' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0"><path d="M7 18v-5a5 5 0 0 1 10 0v5"/><path d="M5 18h14v3H5z"/><path d="M12 2v2M4.5 5.5l1.4 1.4M19.5 5.5l-1.4 1.4M2 12h2M20 12h2"/></svg>',
        default      => '',
    };
}

function render_admin_footer(): void
{
    ?>
        </div>
    </main>
</div>
<div class="adm-backdrop" onclick="admNav(false)"></div>
<script>
// 폰·태블릿 왼쪽 메뉴 여닫기(900px 이하에서만 버튼이 보임)
function admNav(open){document.body.classList.toggle('adm-nav-open',open);var b=document.querySelector('.adm-menu-btn');if(b)b.setAttribute('aria-expanded',open?'true':'false');}
document.addEventListener('keydown',function(e){if(e.key==='Escape')admNavClose();});
function admNavClose(){if(document.body.classList.contains('adm-nav-open')){admNav(false);var b=document.querySelector('.adm-menu-btn');if(b)b.focus();}}
</script>
</body>
</html>
<?php
}
