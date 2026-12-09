// 기업회원 메인화면(빠른 견적하기) — app/corp_home_renderer.php 에서만 로드
// 데이터: #ch-data(JSON: 카테고리 트리·단골품목·이전 견적서)
// API: GET /api/products/by-category.php, POST /api/estimate/quick-items.php, POST /api/estimate/reorder.php
(function () {
  'use strict';

  var dataEl = document.getElementById('ch-data');
  if (!dataEl) return;
  var DATA = {};
  try { DATA = JSON.parse(dataEl.textContent || '{}'); } catch (e) { DATA = {}; }

  var PROD_PER_PAGE = 10, FAV_PER_PAGE = 10, CART_PER_PAGE = 5;
  var HISTORY_FIRST = 2, HISTORY_STEP = 5;
  var QTY_MAX = 99999; // api/estimate/quick-items.php 수량 상한과 동일

  var byParent = DATA.byParent || {};
  var regulars = Array.isArray(DATA.regulars) ? DATA.regulars : [];
  var history  = Array.isArray(DATA.history) ? DATA.history : [];

  var $ = function (id) { return document.getElementById(id); };
  var live = $('ch-live');

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function won(n) { return Number(n || 0).toLocaleString('ko-KR'); }
  function announce(msg) { if (live) { live.textContent = ''; setTimeout(function () { live.textContent = msg; }, 30); } }
  // 수량 입력값 → 1~QTY_MAX 정수, 아니면 null
  function toQty(v) {
    var s = String(v == null ? '' : v).replace(/[^0-9]/g, '');
    if (s === '') return null;
    var n = parseInt(s, 10);
    return n >= 1 && n <= QTY_MAX ? n : null;
  }
  function natCmp(a, b) { return String(a).localeCompare(String(b), 'ko', { numeric: true }); }

  var ICON_X = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"></path></svg>';
  var ICON_PREV = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7"></path></svg>';
  var ICON_NEXT = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 5l7 7-7 7"></path></svg>';

  function thumbHtml(url) {
    return url
      ? '<img class="ch-thumb" src="' + esc(url) + '" alt="" loading="lazy">'
      : '<span class="ch-thumb ch-thumb--ph">이미지 없음</span>';
  }
  function priceHtml(price) {
    return price > 0 ? esc(won(price)) + '원' : '<span class="ch-price--ask">견적문의</span>';
  }
  // 단가 칸: 기업회원가가 판매가보다 낮으면 한 줄로 [판매가(취소선)] → [기업회원가(빨강)] (단위 '본' 옆 배치가 어색하지 않게 아래로 쌓지 않음).
  // price_list·price_member: API(by-category)·서버 데이터(단골품목)의 화면 표시 가격(상품 상세와 같은 규칙). 없으면 기존 단가(price)
  function priceCellHtml(p) {
    var member = p.price_member != null ? p.price_member : p.price;
    var list = p.price_list != null ? p.price_list : 0;
    if (!(member > 0)) return priceHtml(0);
    if (list > member) {
      return '<span class="ch-price-pair">' +
        '<span class="ch-sr">판매가 </span><del class="ch-price-was">' + esc(won(list)) + '</del>' +
        '<span class="ch-price-arrow" aria-hidden="true">→</span>' +
        '<span class="ch-sr">할인가 </span><strong class="ch-price-sale">' + esc(won(member)) + '</strong>' +
      '</span>';
    }
    return priceHtml(member);
  }

  // ── 페이지 이동 ─────────────────────────────────────────────
  function renderPager(nav, page, pages, onGo) {
    if (pages <= 1) { nav.innerHTML = ''; return; }
    var start = Math.max(1, Math.min(page - 2, pages - 4));
    var end = Math.min(pages, start + 4);
    var h = '<button type="button" class="ch-page ch-page--nav" data-go="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>' + ICON_PREV + '이전</button>';
    for (var i = start; i <= end; i++) {
      h += '<button type="button" class="ch-page ch-page--num" data-go="' + i + '"' + (i === page ? ' aria-current="page"' : '') + ' aria-label="' + i + '페이지">' + i + '</button>';
    }
    h += '<button type="button" class="ch-page ch-page--nav" data-go="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>다음' + ICON_NEXT + '</button>';
    nav.innerHTML = h;
    nav.onclick = function (e) {
      var b = e.target.closest('[data-go]');
      if (!b || b.disabled || b.hasAttribute('aria-current')) return;
      onGo(parseInt(b.getAttribute('data-go'), 10));
    };
  }

  // ── 탭(신규 선택 / 단골품목) ────────────────────────────────
  var tabs = [$('ch-tab-new'), $('ch-tab-fav')];
  function showTab(idx, focus) {
    tabs.forEach(function (t, i) {
      var on = i === idx;
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
      $(t.getAttribute('aria-controls')).hidden = !on;
    });
    if (focus) tabs[idx].focus();
  }
  tabs.forEach(function (t, i) {
    t.addEventListener('click', function () { showTab(i, false); });
    t.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
        e.preventDefault();
        showTab((i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length, true);
      }
    });
  });

  // ── 분류 선택(대분류 → 중분류 → 품목) ────────────────────────
  var sel1 = $('ch-sel1'), sel2 = $('ch-sel2'), sel3 = $('ch-sel3');
  function fillSelect(sel, list, emptyText) {
    if (!list.length) {
      sel.innerHTML = '<option value="">' + esc(emptyText) + '</option>';
      sel.disabled = true;
      return;
    }
    sel.innerHTML = list.map(function (c) { return '<option value="' + c.id + '">' + esc(c.name) + '</option>'; }).join('');
    sel.disabled = false;
  }
  function onLv1() {
    fillSelect(sel2, byParent[sel1.value] || [], '중분류 없음');
    onLv2();
  }
  function onLv2() {
    var subs = byParent[sel2.value] || [];
    fillSelect(sel3, subs, sel2.value ? '세부 품목 없음' : '품목 없음');
    // 세부 품목이 없는 중분류(예: 1련암거)는 중분류 자체의 상품을 보여준다
    loadProducts(subs.length ? sel3.value : sel2.value);
  }
  sel1.addEventListener('change', onLv1);
  sel2.addEventListener('change', onLv2);
  sel3.addEventListener('change', function () { loadProducts(sel3.value); });

  // ── 규격별 상품 + 규격 필터 ─────────────────────────────────
  var products = [], filtered = [], prodPage = 1, fltDims = [], loadSeq = 0, axesDef = null;
  var prodBody = $('ch-prod-body'), prodCount = $('ch-prod-count');
  var fltToggle = $('ch-flt-toggle'), fltBox = $('ch-flt'), fltGrid = $('ch-flt-grid');
  // 모바일(640px 이하, corp-home.css 모바일 기준): 규격 필터를 접은 상태로 시작 → 상품 카드가 바로 보이게. 데스크톱은 기존처럼 펼침
  if (window.matchMedia && window.matchMedia('(max-width: 640px)').matches) {
    fltToggle.setAttribute('aria-expanded', 'false');
    $('ch-flt-chevron').setAttribute('d', 'M6 9l6 6 6-6');
  }

  // 규격 치수 분해: '200×150×2000×35T_국산' → dims ['200','150','2000','35T'], opt '국산'
  function parseSize(size) {
    var s = String(size || '');
    var u = s.indexOf('_');
    var base = u >= 0 ? s.slice(0, u) : s;
    return {
      dims: base.split('×').map(function (x) { return x.trim(); }).filter(Boolean),
      opt: u >= 0 ? s.slice(u + 1).trim() : ''
    };
  }

  // 실제 상품 규격에서 필터 항목 생성(값이 2개 이상인 치수만). 폭·높이·길이·두께 명칭은
  // 모든 상품이 '숫자×숫자×숫자×숫자T' 형식(플륨관·수로관류)일 때만 붙이고, 그 외는 '치수 n'.
  var NONE = '__none__';   // 규격외정보가 없는 상품을 고르는 값
  function buildFilters() {
    // 규격(치수)·규격외정보(모델 코드·옵션 등) 두 칸 — 고객 상품 목록과 같은 기준(API spec_main·spec_info, 사용자 결정 S17·2026-11-17).
    // 예전 '치수 1·치수 2' 나누기는 업체·분류가 섞이면 이름을 붙일 수 없어 쓰지 않음(API 가 두 값을 주지 않을 때만 아래 예전 방식)
    if (products.length && products[0].spec_main !== undefined) {
      fltDims = [];
      var sv = {}, iv = {}, noInfo = false;
      products.forEach(function (p) { if (p.spec_main) sv[p.spec_main] = 1; if (p.spec_info) iv[p.spec_info] = 1; else noInfo = true; });
      var sl = Object.keys(sv).sort(natCmp), il = Object.keys(iv).sort(natCmp);
      // 치수: 분류에 이름표(폭 W·높이 H…)가 있고 상품 대부분이 그 값을 가지면 칸별 선택(폭·높이·길이…), 아니면 '규격 (치수)' 하나
      var axF = [];
      (axesDef || []).forEach(function (a) {
        if (a.key === '_code') return;   // 모델 코드는 규격외정보 칸에 있음
        var vals = {}, has = 0;
        products.forEach(function (p) { var v = (p.ax || {})[a.key]; if (v) { vals[v] = 1; has++; } });
        var list = Object.keys(vals).sort(natCmp);
        if (list.length < 2 || has < products.length * 0.8) return;
        axF.push({ key: 'a_' + a.key, label: a.label, values: list, pick: function (p) { return (p.ax || {})[a.key] || ''; } });
      });
      if (axF.length) fltDims = axF;
      else if (sl.length >= 2) fltDims.push({ key: 'spec', label: '규격 (치수)', values: sl, pick: function (p) { return p.spec_main || ''; } });
      if (il.length >= 2 || (il.length === 1 && noInfo)) {
        fltDims.push({ key: 'info', label: '규격외정보 (형식·옵션)', values: noInfo ? il.concat([NONE]) : il,
          pick: function (p) { return p.spec_info || NONE; } });
      }
      return renderFilterGrid();
    }
    // 상용콘크리트 카테고리: API 가 준 이름표(axes)·치수 값(ax)·옵션(opt)으로 필터(값이 2개 이상인 칸만) — 화면 모양은 같음
    if (axesDef && axesDef.length) {
      fltDims = [];
      axesDef.forEach(function (a) {
        var vals = {};
        products.forEach(function (p) { var v = (p.ax || {})[a.key]; if (v) vals[v] = 1; });
        var list = Object.keys(vals).sort(natCmp);
        if (list.length < 2) return;
        fltDims.push({ key: 'a_' + a.key, label: a.label, values: list, pick: function (p) { return (p.ax || {})[a.key] || ''; } });
      });
      var ov = {};
      products.forEach(function (p) { if (p.opt) ov[p.opt] = 1; });
      var ol = Object.keys(ov).sort(natCmp);
      if (ol.length >= 2) fltDims.push({ key: 'opt', label: '옵션', values: ol, pick: function (p) { return p.opt || ''; } });
      return renderFilterGrid();
    }
    var parsed = products.map(function (p) { return parseSize(p.size); });
    var n = parsed.reduce(function (m, x) { return Math.max(m, x.dims.length); }, 0);
    var whlt = parsed.length > 0 && parsed.every(function (x) { return x.dims.length === 4 && /^\d[\d.]*T$/i.test(x.dims[3]); });
    var names = ['폭 (mm)', '높이 (mm)', '길이 (mm)', '두께 (T)'];
    fltDims = [];
    for (var i = 0; i < n; i++) {
      var vals = {};
      parsed.forEach(function (x) { if (x.dims[i]) vals[x.dims[i]] = 1; });
      var list = Object.keys(vals).sort(natCmp);
      if (list.length < 2) continue;
      var allD = list.every(function (v) { return /^D/i.test(v); });
      var allT = list.every(function (v) { return /T$/i.test(v); });
      var label = whlt ? names[i] : allD ? '관경 (D)' : allT ? '두께 (T)' : '치수 ' + (i + 1);
      fltDims.push({ key: 'd' + i, label: label, values: list, pick: (function (idx) { return function (p) { return parseSize(p.size).dims[idx] || ''; }; })(i) });
    }
    var opts = {};
    parsed.forEach(function (x) { if (x.opt) opts[x.opt] = 1; });
    var optList = Object.keys(opts).sort(natCmp);
    if (optList.length >= 2 || (optList.length === 1 && parsed.some(function (x) { return !x.opt; }))) {
      fltDims.push({ key: 'opt', label: '옵션', values: optList, pick: function (p) { return parseSize(p.size).opt; } });
    }
    renderFilterGrid();
  }

  function renderFilterGrid() {
    fltGrid.innerHTML = fltDims.map(function (f) {
      var id = 'ch-flt-' + f.key;
      return '<div class="ch-field"><label for="' + id + '">' + esc(f.label) + '</label><div class="ch-select">' +
        '<select id="' + id + '" data-flt="' + f.key + '"></select><svg class="ch-select-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"></path></svg></div></div>';
    }).join('');
    fltToggle.hidden = fltDims.length === 0;
    fltBox.hidden = fltDims.length === 0 || fltToggle.getAttribute('aria-expanded') !== 'true';
    refreshFilterOptions();
  }

  function filterConds() {
    return fltDims.map(function (f) {
      var el = fltGrid.querySelector('[data-flt="' + f.key + '"]');
      return { f: f, v: el ? el.value : '' };
    }).filter(function (c) { return c.v !== ''; });
  }
  // 항목마다 상품 수(다른 칸에서 고른 조건 기준) — 0개인 항목은 고를 수 없게(고른 값은 그대로 둠)
  function refreshFilterOptions() {
    var conds = filterConds();
    fltDims.forEach(function (f) {
      var el = fltGrid.querySelector('[data-flt="' + f.key + '"]');
      if (!el) return;
      var cur = el.value;
      var others = conds.filter(function (c) { return c.f !== f; });
      var base = products.filter(function (p) { return others.every(function (c) { return c.f.pick(p) === c.v; }); });
      var cnt = {};
      base.forEach(function (p) { var v = f.pick(p); cnt[v] = (cnt[v] || 0) + 1; });
      el.innerHTML = '<option value="">전체 (' + base.length + ')</option>' + f.values.map(function (v) {
        var n = cnt[v] || 0;
        return '<option value="' + esc(v) + '"' + (n === 0 && v !== cur ? ' disabled' : '') + '>' + esc(v === NONE ? '없음' : v) + ' (' + n + ')</option>';
      }).join('');
      el.value = cur;
    });
  }

  function applyFilters() {
    var conds = filterConds();
    filtered = products.filter(function (p) {
      return conds.every(function (c) { return c.f.pick(p) === c.v; });
    });
    prodPage = 1;
    refreshFilterOptions();
    renderProducts();
  }

  fltToggle.addEventListener('click', function () {
    var open = fltToggle.getAttribute('aria-expanded') !== 'true';
    fltToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    $('ch-flt-chevron').setAttribute('d', open ? 'M6 15l6-6 6 6' : 'M6 9l6 6 6-6');
    fltBox.hidden = !open;
  });
  // 고르는 즉시 적용(적용 버튼 없음 — 2026-11-17)
  fltGrid.addEventListener('change', function () {
    applyFilters();
    announce('규격 필터를 적용했습니다. ' + filtered.length + '개 상품');
  });
  $('ch-flt-reset').addEventListener('click', function () {
    fltGrid.querySelectorAll('select').forEach(function (s) { s.value = ''; });
    applyFilters();
    announce('규격 필터를 초기화했습니다.');
  });

  function qtyCell(pid, qty, label) {
    return '<input class="ch-qty" type="text" inputmode="numeric" maxlength="5" value="' + qty + '" data-qty="' + pid + '" aria-label="' + esc(label) + ' 수량">';
  }
  function addCell(pid, label) {
    return '<button type="button" class="ch-btn-add" data-add="' + pid + '" aria-label="' + esc(label) + ' 담기">+ 담기</button>';
  }

  function renderProducts() {
    prodCount.textContent = '총 ' + filtered.length + '개';
    var pages = Math.max(1, Math.ceil(filtered.length / PROD_PER_PAGE));
    prodPage = Math.min(Math.max(1, prodPage), pages);
    var rows = filtered.slice((prodPage - 1) * PROD_PER_PAGE, prodPage * PROD_PER_PAGE);
    prodBody.innerHTML = rows.length ? rows.map(function (p) {
      var label = p.name + (p.size ? ' ' + p.size : '');
      return '<tr>' +
        '<td>' + thumbHtml(p.image_url) + '</td>' +
        '<td class="ch-name-cell"><div class="ch-name" title="' + esc(p.name) + '">' + esc(p.name) + '</div><div class="ch-spec" title="' + esc(p.size) + '">' + esc(p.size || '-') + '</div></td>' +
        '<td class="ch-unit">' + esc(p.unit || '-') + '</td>' +
        '<td class="ch-price">' + priceCellHtml(p) + '</td>' +
        '<td>' + qtyCell(p.id, 1, label) + '</td>' +
        '<td>' + addCell(p.id, label) + '</td>' +
      '</tr>';
    }).join('') : '<tr><td colspan="6" class="ch-empty">' + (products.length ? '조건에 맞는 상품이 없습니다. 규격 필터를 바꿔 보세요.' : '등록된 상품이 없습니다.') + '</td></tr>';
    renderPager($('ch-prod-pager'), prodPage, pages, function (p) { prodPage = p; renderProducts(); });
  }

  function loadProducts(catId) {
    var seq = ++loadSeq;
    products = []; filtered = []; axesDef = null;
    prodCount.textContent = '총 0개';
    $('ch-prod-pager').innerHTML = '';
    if (!catId) {
      buildFilters();
      prodBody.innerHTML = '<tr><td colspan="6" class="ch-empty">품목을 선택해 주세요.</td></tr>';
      return;
    }
    prodBody.innerHTML = '<tr><td colspan="6" class="ch-empty">불러오는 중...</td></tr>';
    fetch('/api/products/by-category.php?category_id=' + encodeURIComponent(catId))
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (seq !== loadSeq) return; // 그 사이 다른 품목을 선택함
        if (!d || !d.ok) throw new Error((d && d.error) || 'load');
        axesDef = d.axes || null;
        products = (d.products || []).map(function (p) {
          return {
            id: p.id, name: p.name, size: p.size || '', unit: p.unit || '',
            price: p.price_b2b != null ? p.price_b2b : p.price_b2c, image_url: p.image_url || '',
            price_list: p.price_list, price_member: p.price_member, ax: p.ax || null, opt: p.opt || '',
            spec_main: p.spec_main, spec_info: p.spec_info || ''   // 규격 필터 두 칸(API 가 주지 않으면 undefined → 예전 방식)
          };
        });
        buildFilters();
        applyFilters();
      })
      .catch(function () {
        if (seq !== loadSeq) return;
        buildFilters();
        prodBody.innerHTML = '<tr><td colspan="6" class="ch-empty">상품을 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.</td></tr>';
      });
  }

  // ── 단골품목 ───────────────────────────────────────────────
  var favPage = 1;
  function renderFavorites() {
    $('ch-fav-count').textContent = '총 ' + regulars.length + '개';
    var pages = Math.max(1, Math.ceil(regulars.length / FAV_PER_PAGE));
    favPage = Math.min(Math.max(1, favPage), pages);
    var rows = regulars.slice((favPage - 1) * FAV_PER_PAGE, favPage * FAV_PER_PAGE);
    $('ch-fav-body').innerHTML = rows.length ? rows.map(function (p) {
      var label = p.name + (p.size ? ' ' + p.size : '');
      return '<tr>' +
        '<td>' + thumbHtml(p.image_url) + '</td>' +
        '<td class="ch-name-cell"><div class="ch-name" title="' + esc(p.name) + '">' + esc(p.name) + '</div><div class="ch-spec" title="' + esc(p.size) + '">' + esc(p.size || '-') + '</div></td>' +
        '<td class="ch-unit">' + esc(p.unit || '-') + '</td>' +
        '<td class="ch-price">' + priceCellHtml(p) + '</td>' +
        '<td>' + esc(p.buy_count) + '회</td>' +
        '<td>' + esc(p.last_buy || '-') + '</td>' +
        '<td>' + qtyCell(p.product_id, p.quantity || 1, label) + '</td>' +
        '<td>' + addCell(p.product_id, label) + '</td>' +
      '</tr>';
    }).join('') : '<tr><td colspan="8" class="ch-empty">등록된 단골품목이 없습니다. 상품 목록·상세에서 관심상품으로 추가하면 여기에 표시됩니다.</td></tr>';
    renderPager($('ch-fav-pager'), favPage, pages, function (p) { favPage = p; renderFavorites(); });
  }

  // ── 담은 품목(즉시견적 세션) ─────────────────────────────────
  var cart = [], cartPage = 1;
  var pendingQty = {}, saveChain = {}; // 담기: 저장 대기 중인 누적 수량(상품별)·저장 순서 보장용
  var cartBody = $('ch-cart-body'), submitBtn = $('ch-submit');

  // 담은 품목 화면 금액은 기업회원가(API display_price·display_subtotal — 상품 상세와 같은 규칙).
  // API 의 unit_price·subtotal(기업가 컬럼 price_b2b 값)은 화면에 쓰지 않는다 — 표시 전용(저장 단가·관리자 화면은 원래대로). 필드가 없으면(이전 API) 기존 값 그대로
  function cartViewItem(it) {
    return it.display_price != null ? Object.assign({}, it, { unit_price: it.display_price, subtotal: it.display_subtotal }) : it;
  }

  function quickItems(body) {
    return fetch('/api/estimate/quick-items.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false }; }).then(function (d) {
        if (d && d.ok) { cart = (d.items || []).map(cartViewItem); renderCart(); return d; }
        throw new Error((d && d.error) || '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.');
      });
    });
  }

  function renderCart() {
    // 저장 대기 중인 수량을 화면에 먼저 반영(서버 응답 후 같은 값으로 확정됨)
    var view = cart.map(function (it) {
      var q = pendingQty[it.product_id];
      return q != null ? Object.assign({}, it, { quantity: q, subtotal: it.unit_price * q }) : it;
    });
    var viewTotal = view.reduce(function (sum, it) { return sum + (it.subtotal || 0); }, 0);
    var n = view.length;
    $('ch-cart-count').textContent = '총 ' + n + '개';
    $('ch-sum-basis').textContent = '총 ' + n + '개 품목 기준';
    var hasAsk = view.some(function (it) { return !(it.unit_price > 0); });
    $('ch-sum-total').textContent = won(viewTotal) + '원' + (hasAsk ? ' + 문의' : '');
    submitBtn.setAttribute('aria-disabled', n ? 'false' : 'true');

    var pages = Math.max(1, Math.ceil(n / CART_PER_PAGE));
    cartPage = Math.min(Math.max(1, cartPage), pages);
    var rows = view.slice((cartPage - 1) * CART_PER_PAGE, cartPage * CART_PER_PAGE);
    cartBody.innerHTML = rows.length ? rows.map(function (it) {
      var size = it.size || '';
      var label = it.name + (size ? ' ' + size : '');
      return '<tr data-cart-row="' + it.product_id + '">' +
        '<td class="t-left"><div class="ch-cart-item">' + thumbHtml(it.image_url) +
          '<div><div class="ch-name" title="' + esc(it.name) + '">' + esc(it.name) + '</div><div class="ch-spec" title="' + esc(size) + '">' + esc(size || '-') + '</div></div></div></td>' +
        '<td><input class="ch-qty" type="text" inputmode="numeric" maxlength="5" value="' + it.quantity + '" data-cart-qty="' + it.product_id + '" data-prev="' + it.quantity + '" aria-label="' + esc(label) + ' 수량"></td>' +
        '<td class="ch-amt">' + (it.unit_price > 0 ? esc(won(it.subtotal)) + '원' : '문의') + '</td>' +
        '<td><button type="button" class="ch-btn-del" data-del="' + it.product_id + '" aria-label="' + esc(label) + ' 삭제">' + ICON_X + '</button></td>' +
      '</tr>';
    }).join('') : '<tr><td colspan="4" class="ch-empty">담은 품목이 없습니다.<br>왼쪽 목록에서 수량을 입력하고 담아 주세요.</td></tr>';
    renderPager($('ch-cart-pager'), cartPage, pages, function (p) { cartPage = p; renderCart(); });
  }

  // 방금 담은 품목이 있는 페이지로 이동해 행을 잠시 강조
  function showCartItem(pid) {
    var idx = -1;
    cart.forEach(function (it, i) { if (it.product_id === pid) idx = i; });
    if (idx < 0) return;
    var page = Math.floor(idx / CART_PER_PAGE) + 1;
    if (page !== cartPage) { cartPage = page; renderCart(); }
    var row = cartBody.querySelector('[data-cart-row="' + pid + '"]');
    if (row) {
      row.classList.remove('is-added');
      void row.offsetWidth; // 연속 클릭 시 강조 다시 시작
      row.classList.add('is-added');
    }
  }

  // 숫자만 입력(최대 5자리 — 수량 한도 99,999, 12-09)
  document.querySelector('.ch').addEventListener('input', function (e) {
    var t = e.target;
    if (t.classList && t.classList.contains('ch-qty')) {
      var v = t.value.replace(/[^0-9]/g, '').slice(0, 5);
      if (v !== t.value) t.value = v;
    }
  });

  // + 담기 (신규 선택·단골품목 공통)
  function onAddClick(e) {
    var btn = e.target.closest('[data-add]');
    if (!btn) return;
    var pid = parseInt(btn.getAttribute('data-add'), 10);
    var input = btn.closest('tr').querySelector('[data-qty]');
    var qty = toQty(input && input.value);
    if (qty === null) {
      alert('수량은 1~' + won(QTY_MAX) + ' 사이의 숫자로 입력해 주세요.');
      if (input) input.focus();
      return;
    }
    // 클릭마다 기존 수량에 입력 수량을 더한다(기본 1 → 클릭마다 +1). 화면 수량은 즉시 올리고,
    // 서버 저장은 상품별로 순서대로 보낸다(빠르게 여러 번 눌러도 누락 없음).
    // quick-items.php 의 add 는 수량을 '교체'하므로(기존 즉시견적 페이지 호환) 누적 합계를 update 로 보낸다.
    var inCart = cart.filter(function (it) { return it.product_id === pid; })[0];
    var base = pendingQty[pid] != null ? pendingQty[pid] : (inCart ? inCart.quantity : 0);
    var total = base + qty;
    if (total > QTY_MAX) {
      alert('담은 수량이 최대 ' + won(QTY_MAX) + '개를 넘습니다. (현재 ' + won(base) + '개 담김)');
      return;
    }
    pendingQty[pid] = total;
    if (inCart) { renderCart(); showCartItem(pid); }
    announce('담은 품목 수량 ' + won(total) + '개');
    saveChain[pid] = (saveChain[pid] || Promise.resolve())
      .then(function () {
        if (pendingQty[pid] !== total) return; // 그 사이 더 눌렀으면 마지막 합계만 저장
        return quickItems({ action: 'update', product_id: pid, quantity: total }).then(function () {
          if (pendingQty[pid] === total) { delete pendingQty[pid]; renderCart(); showCartItem(pid); }
        });
      })
      .catch(function (err) {
        delete pendingQty[pid];
        renderCart();
        alert(err.message);
      });
  }
  prodBody.addEventListener('click', onAddClick);
  $('ch-fav-body').addEventListener('click', onAddClick);

  // 담은 품목 수량 변경·삭제
  cartBody.addEventListener('change', function (e) {
    var t = e.target;
    if (!t.hasAttribute('data-cart-qty')) return;
    var qty = toQty(t.value);
    if (qty === null) {
      alert('수량은 1~' + won(QTY_MAX) + ' 사이의 숫자로 입력해 주세요. 품목을 빼려면 X 버튼을 누르세요.');
      t.value = t.getAttribute('data-prev');
      return;
    }
    delete pendingQty[parseInt(t.getAttribute('data-cart-qty'), 10)];
    quickItems({ action: 'update', product_id: parseInt(t.getAttribute('data-cart-qty'), 10), quantity: qty })
      .catch(function (err) { t.value = t.getAttribute('data-prev'); alert(err.message); });
  });
  cartBody.addEventListener('click', function (e) {
    var b = e.target.closest('[data-del]');
    if (!b) return;
    b.disabled = true;
    delete pendingQty[parseInt(b.getAttribute('data-del'), 10)];
    quickItems({ action: 'remove', product_id: parseInt(b.getAttribute('data-del'), 10) })
      .then(function () { announce('담은 품목에서 삭제했습니다.'); })
      .catch(function (err) { b.disabled = false; alert(err.message); });
  });

  submitBtn.addEventListener('click', function (e) {
    if (!cart.length) {
      e.preventDefault();
      announce('담은 품목이 없습니다. 상품을 먼저 담아 주세요.');
      alert('담은 품목이 없습니다. 상품을 먼저 담아 주세요.');
    }
  });

  // ── 이전 견적서 ────────────────────────────────────────────
  var historyShown = HISTORY_FIRST;
  function renderHistory() {
    var list = $('ch-history-list');
    var rows = history.slice(0, historyShown);
    list.innerHTML = rows.length ? rows.map(function (h) {
      return '<li class="ch-history-item"><div>' +
        '<div class="ch-history-name">' + esc(h.date) + ' · ' + esc(h.title) + '</div>' +
        '<div class="ch-history-sub">' + esc(h.summary) + '</div></div>' +
        '<button type="button" class="ch-btn-load" data-load="' + h.estimate_id + '"' + (h.item_count > 0 ? '' : ' disabled') +
        ' aria-label="' + esc(h.date + ' ' + h.title) + ' 불러오기">불러오기</button></li>';
    }).join('') : '<li class="ch-history-empty">이전 견적서가 없습니다.</li>';
    $('ch-history-more').hidden = history.length <= historyShown;
    $('ch-history-all').hidden = !(DATA.historyHasMore && history.length <= historyShown);
  }
  $('ch-history-more').addEventListener('click', function () { historyShown += HISTORY_STEP; renderHistory(); });
  $('ch-history-list').addEventListener('click', function (e) {
    var b = e.target.closest('[data-load]');
    if (!b || b.disabled) return;
    if (cart.length && !confirm('담은 품목이 이 견적서의 품목으로 바뀝니다. 불러올까요?')) return;
    b.disabled = true;
    fetch('/api/estimate/reorder.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ estimate_id: parseInt(b.getAttribute('data-load'), 10) })
    })
      // 오류는 200 + ok:false + error 로 온다. JSON 이 아니면(서버 오류 페이지 등) 일반 문구
      .then(function (r) { return r.json().catch(function () { return null; }); })
      .then(function (d) {
        if (!d || !d.ok) throw new Error((d && d.error) || '불러오기에 실패했습니다.');
        cartPage = 1;
        // 표시용 필드(사진·규격)·단가 기준을 맞추기 위해 담은 품목을 다시 조회
        return quickItems({ action: 'get' }).then(function () { announce(d.loaded_count + '개 품목을 불러왔습니다.'); });
      })
      .catch(function (err) { alert(err.message || '불러오기에 실패했습니다.'); })
      .then(function () { b.disabled = false; });
  });

  // ── 초기화 ────────────────────────────────────────────────
  fillSelect(sel1, DATA.lv1 || [], '분류 없음');
  onLv1();
  renderFavorites();
  renderHistory();
  quickItems({ action: 'get' }).catch(function () {
    cartBody.innerHTML = '<tr><td colspan="4" class="ch-empty">담은 품목을 불러오지 못했습니다. 새로고침해 주세요.</td></tr>';
  });
})();
