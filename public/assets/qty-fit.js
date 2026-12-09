/**
 * 수량 칸 글자 크기 맞추기(마스터님 12-09): 수량 한도를 99,999 로 올리면서 칸 폭은 지금(세 자리 기준)대로 두고,
 * 네 자리 이상이라 글자가 칸을 넘으면 글자 크기만 줄인다(칸이 넓어지지 않음). 세 자리 이하면 원래 크기.
 * 대상: 상품 상세 견적 수량·운반비 계산기 수량, 견적 요청 화면, 기업회원 홈, AI 상담 견적·추천 표, AI 빠른 상담 견적 목록.
 * 로드: app/layout.php render_header(모든 화면 공통, defer)
 */
(function () {
  var SEL = '.pd-qty-input, #frQty, input.qty-input, .ch-qty, input.est-item-qty, input.compare-qty, .qc-qty';
  var MIN_PX = 8;

  var ctx2d = null;
  // 입력칸은 넘쳐도 scrollWidth 가 늘지 않는 브라우저가 있어 글자 폭을 직접 잰다
  function overflows(el) {
    if (el.tagName !== 'INPUT') return el.scrollWidth > el.clientWidth;
    var cs = getComputedStyle(el);
    ctx2d = ctx2d || document.createElement('canvas').getContext('2d');
    ctx2d.font = cs.fontStyle + ' ' + cs.fontWeight + ' ' + cs.fontSize + ' ' + cs.fontFamily;
    // 칸 바깥 폭에서 테두리·안쪽 여백을 뺀 글자 자리(입력칸의 clientWidth 는 브라우저마다 여백 포함이 달라 쓰지 않음)
    var room = el.getBoundingClientRect().width - parseFloat(cs.borderLeftWidth) - parseFloat(cs.borderRightWidth)
      - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) - 2;
    return ctx2d.measureText(el.value).width > room;
  }
  function fit(el) {
    el.style.fontSize = '';                       // 원래 크기(CSS)에서 다시 잰다
    var txt = el.tagName === 'INPUT' ? el.value : el.textContent;
    if (String(txt || '').replace(/\D/g, '').length <= 3 || !el.clientWidth) return;
    var size = parseFloat(getComputedStyle(el).fontSize) || 14;
    while (overflows(el) && size > MIN_PX) {
      size -= 0.5;
      el.style.fontSize = size + 'px';
    }
    el.dataset.qtyFit = size;                     // 확인용(화면에는 영향 없음)
  }
  function fitAll(root) {
    (root && root.querySelectorAll ? root : document).querySelectorAll(SEL).forEach(fit);
  }
  window.qtyFit = fitAll;

  function onEvent(e) {
    var t = e.target;
    if (t && t.matches && t.matches(SEL)) fit(t);
  }
  document.addEventListener('input', onEvent, true);
  document.addEventListener('change', onEvent, true);
  // −/+ 버튼처럼 스크립트가 값을 바꾸는 경우 — 누른 뒤 한 번 더 잰다
  document.addEventListener('click', function () { requestAnimationFrame(function () { fitAll(); }); }, true);
  // 목록을 새로 그리면(견적 목록·추천 표) 그 안의 수량 칸을 잰다
  var pending = false;
  new MutationObserver(function () {
    if (pending) return;
    pending = true;
    requestAnimationFrame(function () { pending = false; fitAll(); });
  }).observe(document.documentElement, { childList: true, subtree: true, characterData: true });
  window.addEventListener('resize', function () { fitAll(); });
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { fitAll(); });   // 글꼴을 받은 뒤 다시 잰다
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { fitAll(); });
  else fitAll();
})();
