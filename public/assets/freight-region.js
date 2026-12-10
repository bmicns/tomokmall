/**
 * 운반비 계산 지역 선택(시·도 + 시·군 + 돋보기 검색) — 상품 상세 운반비 계산기·견적 요청 화면 공통.
 * 시안: 토목몰 홈 디자인 '피드백' FreightDetailAfter·FreightEstAfter(12-07). 지역 자료 = app/freight.php freight_region_js_data().
 *
 * 시·도·시·군 목록 모양 = public/assets/freight-region.css (.dd·.dd-btn·.dd-list — 두 화면 공통)
 * var r = FreightRegion(host, { data, cls:{ic,qw,q,sg}, name:'도착지', value:'경기 수원', autoOpen:true, onChange:function(key){} });
 * autoOpen: 시·도를 고르면 시·군·구 목록을 바로 엶 — 고객 화면(상품 상세·견적 요청)만 켬, 직원 화면은 끔(마스터님 12-10)
 * noSearch: true 면 돋보기 검색 버튼 없음(빠른 상담 견적 목록)
 * r.get() → 지역 키(없으면 '')
 */
(function () {
  if (window.FreightRegion) return;   // 빠른 상담 창(app/layout.php)과 화면이 함께 불러도 한 번만
  var SVG = '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="5" fill="none" stroke="currentColor" stroke-width="1.6"></circle><path d="M11 11l3.5 3.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"></path></svg>';
  function el(tag, attrs) { var e = document.createElement(tag); for (var k in attrs) { if (k === 'text') e.textContent = attrs[k]; else if (k === 'html') e.innerHTML = attrs[k]; else e.setAttribute(k, attrs[k]); } return e; }
  function label(data, key) {
    var i = key.indexOf(' '), s = key.slice(0, i), g = key.slice(i + 1);
    return s === g ? s : key;
  }
  function search(data, q) {
    q = (q || '').replace(/\s/g, ''); if (!q) return [];
    var out = [], seen = {};
    function add(k, hint) { if (seen[k] || out.length >= 6) return; seen[k] = 1; out.push({ key: k, label: label(data, k) + (hint ? ' (' + hint + ')' : '') }); }
    Object.keys(data.alias).forEach(function (a) { if (a.indexOf(q) >= 0 || q.indexOf(a) >= 0) add(data.alias[a], data.alias[a].indexOf(a) >= 0 ? '' : a); });
    data.sidos.forEach(function (s) { (data.gus[s] || []).forEach(function (g) { if (g[1].indexOf(q) >= 0 || (s + g[1]).indexOf(q) >= 0) add(g[0], ''); }); });
    return out;
  }
  var openDd = null;   // 열려 있는 목록 닫기 함수(한 번에 하나만 열림)
  document.addEventListener('click', function (e) { if (openDd && !(e.target.closest && e.target.closest('.dd'))) openDd(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && openDd) openDd(true); });
  window.FreightRegion = function (host, opt) {
    var data = opt.data, c = opt.cls, key = opt.value || '', sido = key ? key.slice(0, key.indexOf(' ')) : '';
    function setKey(k) { key = k; if (opt.onChange) opt.onChange(key); }
    // 시·도·시·군 = 직접 만든 목록(시안 12-08: 한 번에 8개 보이고 나머지는 스크롤, 모서리 직각, 포커스 파란 테두리 없음)
    function dd(label, ph, items, cur, onPick) {
      var w = el('span', { 'class': 'dd' });
      var curItem = items.filter(function (it) { return it[0] === cur; })[0];
      var b = el('button', { type: 'button', 'class': 'dd-btn' + (curItem ? '' : ' ph'), 'aria-label': label, 'aria-haspopup': 'listbox', 'aria-expanded': 'false', text: curItem ? curItem[1] : ph });
      var ul = el('ul', { 'class': 'dd-list', role: 'listbox', 'aria-label': label }); ul.hidden = true;
      items.forEach(function (it) {
        var li = el('li', {}), o = el('button', { type: 'button', role: 'option', 'aria-selected': it[0] === cur ? 'true' : 'false', text: it[1] });
        if (it[0] === cur) o.className = 'on';
        o.onclick = function () { close(true); onPick(it[0]); };
        li.appendChild(o); ul.appendChild(li);
      });
      function opts() { return Array.prototype.slice.call(ul.querySelectorAll('button')); }
      function open() {
        if (openDd && openDd !== close) openDd();
        ul.hidden = false; b.setAttribute('aria-expanded', 'true'); b.classList.add('open'); openDd = close;
        var on = ul.querySelector('.on'); if (on) ul.scrollTop = on.parentNode.offsetTop - ul.clientHeight / 2 + 17;
      }
      function close(focusBtn) {
        if (ul.hidden) return;
        ul.hidden = true; b.setAttribute('aria-expanded', 'false'); b.classList.remove('open');
        if (openDd === close) openDd = null;
        if (focusBtn === true) b.focus();
      }
      b.onclick = function () { if (ul.hidden) open(); else close(); };
      b.onkeydown = function (e) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); open(); var o = ul.querySelector('.on') || opts()[0]; if (o) o.focus(); }
      };
      ul.onkeydown = function (e) {
        var list = opts(), i = list.indexOf(document.activeElement);
        if (e.key === 'ArrowDown') { e.preventDefault(); if (list[i + 1]) list[i + 1].focus(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); if (i > 0) list[i - 1].focus(); else close(true); }
        else if (e.key === 'Escape') { e.preventDefault(); close(true); }
        else if (e.key === 'Tab') { close(); }
      };
      w.appendChild(b); w.appendChild(ul);
      w.openList = function () { open(); b.focus(); };
      return w;
    }
    function pick(openGu) {
      host.innerHTML = '';
      var d1 = dd(opt.name + ' 시·도', '시·도', data.sidos.map(function (s) { return [s, s]; }), sido, function (v) {
        sido = v; var gs = data.gus[sido] || [];
        if (gs.length === 1) { key = gs[0][0]; pick(); setKey(key); } else { key = ''; pick(opt.autoOpen === true); setKey(''); }  // 시·군이 하나뿐인 시·도(부산·대전 등)는 바로 고름, 아니면 autoOpen 이면 시·군·구 목록을 바로 엶(고객 화면만 — 마스터님 12-10)
      });
      var d2 = dd(opt.name + ' 시·군·구', '시·군·구', (data.gus[sido] || []).map(function (g) { return [g[0], g[1]]; }), key, function (v) {
        key = v; pick(); setKey(v);
      });
      var b = el('button', { type: 'button', 'class': c.ic, 'aria-label': opt.name + ' 지역 검색', html: SVG });
      b.onclick = srch;
      host.appendChild(d1); host.appendChild(d2); if (!opt.noSearch) host.appendChild(b);   // noSearch: 돋보기 검색 없음(빠른 상담 견적 목록 — 시안 12-10)
      if (openGu === true) d2.openList();
    }
    function srch() {
      host.innerHTML = '';
      var w = el('span', { 'class': c.qw });
      var q = el('input', { 'class': c.q, 'aria-label': opt.name + ' 지역명 검색', placeholder: '지역명 입력 (예: 해운대, 일산)' });
      var ul = el('ul', { 'class': c.sg }); ul.hidden = true;
      q.oninput = function () {
        var r = search(data, q.value); ul.innerHTML = ''; ul.hidden = r.length === 0;  // 입력 전·결과 없음 = 목록 없음
        r.forEach(function (o) {
          var li = el('li', {}), bt = el('button', { type: 'button', text: o.label });
          bt.onclick = function () { sido = o.key.slice(0, o.key.indexOf(' ')); key = o.key; pick(); setKey(o.key); };
          li.appendChild(bt); ul.appendChild(li);
        });
      };
      w.appendChild(q); w.appendChild(ul);
      var x = el('button', { type: 'button', 'class': c.ic, text: '취소' });
      x.onclick = pick;
      host.appendChild(w); host.appendChild(x); q.focus();
    }
    pick();
    return { get: function () { return key; }, label: function (k) { return label(data, k || key); } };
  };
})();
