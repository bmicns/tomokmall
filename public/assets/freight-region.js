/**
 * 운반비 계산 지역 선택(시·도 + 시·군 + 돋보기 검색) — 상품 상세 운반비 계산기·견적 요청 화면 공통.
 * 시안: 토목몰 홈 디자인 '피드백' FreightDetailAfter·FreightEstAfter(12-07). 지역 자료 = app/freight.php freight_region_js_data().
 *
 * var r = FreightRegion(host, { data, cls:{sel,ic,qw,q,sg}, name:'도착지', value:'경기 수원', onChange:function(key){} });
 * r.get() → 지역 키(없으면 '')
 */
(function () {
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
  window.FreightRegion = function (host, opt) {
    var data = opt.data, c = opt.cls, key = opt.value || '', sido = key ? key.slice(0, key.indexOf(' ')) : '';
    function setKey(k) { key = k; if (opt.onChange) opt.onChange(key); }
    function pick() {
      host.innerHTML = '';
      var s1 = el('select', { 'aria-label': opt.name + ' 시·도' }); if (c.sel) s1.className = c.sel;
      s1.appendChild(el('option', { value: '', text: '시·도' }));
      data.sidos.forEach(function (s) { var o = el('option', { value: s, text: s }); if (s === sido) o.selected = true; s1.appendChild(o); });
      var s2 = el('select', { 'aria-label': opt.name + ' 시·군·구' }); if (c.sel) s2.className = c.sel;
      function fill() {
        s2.innerHTML = ''; s2.appendChild(el('option', { value: '', text: '시·군·구' }));
        (data.gus[sido] || []).forEach(function (g) { var o = el('option', { value: g[0], text: g[1] }); if (g[0] === key) o.selected = true; s2.appendChild(o); });
      }
      fill();
      s1.onchange = function () {
        sido = s1.value; var gs = data.gus[sido] || [];
        fill();
        if (gs.length === 1) { s2.value = gs[0][0]; setKey(gs[0][0]); } else { setKey(''); }  // 시·군이 하나뿐인 시·도(부산·대전 등)는 바로 고름
      };
      s2.onchange = function () { setKey(s2.value); };
      var b = el('button', { type: 'button', 'class': c.ic, 'aria-label': opt.name + ' 지역 검색', html: SVG });
      b.onclick = srch;
      host.appendChild(s1); host.appendChild(s2); host.appendChild(b);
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
