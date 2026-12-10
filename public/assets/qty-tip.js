/**
 * 권장 수량 '수량 안내' 레이어 (public/assets/qty-tip.js) — 기존 AI 상담 추천표(chat-ai.js)·AI 빠른 상담 견적 목록(quick-chat.js) 공통.
 * 사용자 결정 2026-11-30 시안 'QtyBasis After'(기존 상담) · 2026-12-01 빠른 상담에도 같게, 구분선·안내 문장 뺌.
 * 서버 계산 근거(qty_basis)를 나눠 보일 뿐 — 수량·가격 계산은 하지 않는다.
 */

function qtyTipEsc(str) {
  return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

/** 레이어 마지막 줄(권장 수량)의 끝 값 — '10개 × 2줄 = 20개' → '20개' */
function qtyTipRec(tip) {
  const v = tip && tip.rows.length ? tip.rows[tip.rows.length - 1][1] : '';
  const m = v.match(/(\d[\d,]*)(\D+)$/);
  return m ? m[1] + m[2] : '';
}

/** 안내 버튼(동그라미 i) — 두 화면 같은 모양 */
const QTY_TIP_ICON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9.5"></circle><path d="M12 11v6" stroke-linecap="round"></path><circle cx="12" cy="7.6" r="1.1" fill="currentColor" stroke="none"></circle></svg>';

/**
 * 권장 수량 계산식(서버 qty_basis 그대로 — app/install_runs.php install_runs_piece_qty)을 '수량 안내' 레이어 줄로 (순수 함수, 사용자 결정 2026-11-30 QtyBasis After).
 * 길이로 나누는 수량만(면적 ㎡·모르는 형식은 null → 안내 버튼 없음). 계산식은 바꾸지 않고 서버 글을 나눠 보일 뿐이다.
 * @return {null|{rows: Array<[string,string]>, perRun: boolean}}
 */
function qtyTipRows(basis) {
  let b = String(basis || '').trim();
  if (!b || b.includes('㎡') || b.includes('자투리를 다른 줄에 이어')) return null;
  b = b.replace(/\(줄 끝은 잘라 쓰고[^)]*\)/g, '').trim();
  const perNote = b.match(/\(줄마다 ÷ ([\d.]+m) 올림\)$/);
  b = b.replace(/\(줄마다 ÷ [\d.]+m 올림\)$/, '').trim();
  const ci = b.indexOf(': ');
  const label = ci > 0 ? b.slice(0, ci).trim() : '';
  const body  = ci > 0 ? b.slice(ci + 2).trim() : b;
  const sp = t => t.replace(/(\d)m×(\d)/g, '$1m × $2');
  let m;
  // 같은 길이 여러 줄: '한 줄 10m ÷ 1m = 10개 × 2줄 = 20개'
  if ((m = body.match(/^한 줄 ([\d.]+m) ÷ ([\d.]+m) = (\d+)(\S+?) × (\d+)줄 = (\d+)(\S+)$/))) {
    return { perRun: true, rows: [
      ['설치 길이', sp(label || `${m[1]} × ${m[5]}줄`)],
      ['한 줄 수량', `${m[1]} ÷ ${m[2]} = ${m[3]}${m[4]}`],
      ['권장 수량', `${m[3]}${m[4]} × ${m[5]}줄 = ${m[6]}${m[7]}`],
    ] };
  }
  // 줄마다 다른 길이: '10m 4본 + 15m 6본 = 10본' (+ '(줄마다 ÷ 2.5m 올림)')
  if (perNote && (m = body.match(/^(.+) = (\d+)(\S+)$/))) {
    const parts = m[1].split(' + ').map(x => x.match(/^([\d.]+m) (\d+)(\S+)$/));
    if (parts.length < 2 || parts.some(x => !x)) return null;
    return { perRun: true, rows: [
      ['설치 길이', parts.map(x => x[1]).join(', ') + ` (${parts.length}줄)`],
      ...parts.map((x, i) => [`${i + 1}번째 줄`, `${x[1]} ÷ ${perNote[1]} = ${x[2]}${x[3]}`]),
      ['권장 수량', parts.map(x => x[2] + x[3]).join(' + ') + ` = ${m[2]}${m[3]}`],
    ] };
  }
  // 한 줄(또는 줄마다 길이 모름 — 합계): '10m ÷ 1m = 10개'
  if ((m = body.match(/^([\d.]+m) ÷ ([\d.]+m) = (\d+)(\S+)$/))) {
    return { perRun: false, rows: [
      ['설치 길이', sp(label || m[1])],
      ['권장 수량', `${m[1]} ÷ ${m[2]} = ${m[3]}${m[4]}`],
    ] };
  }
  return null;
}

/** 수량 안내 레이어(한 번에 하나) — 화면에 고정해 표 스크롤에 잘리지 않게, ×·Esc·스크롤·다른 곳 누르기로 닫힘 */
let qtyTipOpen = null;   // { lay, btn }
function closeQtyTip(focusBtn) {
  if (!qtyTipOpen) return;
  const { lay, btn } = qtyTipOpen;
  qtyTipOpen = null;
  lay.remove();
  btn.setAttribute('aria-expanded', 'false');
  if (focusBtn) btn.focus();
}
function openQtyTip(btn, tip) {
  const same = qtyTipOpen && qtyTipOpen.btn === btn;
  closeQtyTip(false);
  if (same) return;
  const lay = document.createElement('div');
  lay.className = 'qty-tip';
  lay.setAttribute('role', 'dialog');
  lay.setAttribute('aria-label', '수량 안내');
  lay.innerHTML = `<h3 class="qty-tip-title">수량 안내</h3>
    <button type="button" class="qty-tip-x" aria-label="수량 안내 닫기">×</button>
    ${tip.rows.map(([k, v]) => `<div class="qty-tip-row"><span>${qtyTipEsc(k)}</span><b>${qtyTipEsc(v)}</b></div>`).join('')}`;   // 구분선·'줄마다 끝을 잘라 쓰는 기준입니다.' 없음(12-01 사용자 요청)
  document.body.appendChild(lay);
  lay.querySelector('.qty-tip-x').addEventListener('click', () => closeQtyTip(true));
  const r = btn.getBoundingClientRect();
  const w = lay.offsetWidth, h = lay.offsetHeight, vw = document.documentElement.clientWidth, vh = window.innerHeight;
  const left = Math.max(8, Math.min(r.left - 8, vw - w - 8));   // 버튼 오른쪽 아래로 펼침(마스터님 12-10)
  const top  = (r.bottom + 6 + h > vh - 8 && r.top - 6 - h > 8) ? r.top - 6 - h : r.bottom + 6;
  lay.style.left = left + 'px';
  lay.style.top  = top + 'px';
  btn.setAttribute('aria-expanded', 'true');
  qtyTipOpen = { lay, btn };
}
// Esc: 레이어만 닫고 빠른 상담 창은 그대로(캡처 단계에서 먼저 받음)
document.addEventListener('keydown', e => { if (e.key === 'Escape' && qtyTipOpen) { e.stopPropagation(); e.preventDefault(); closeQtyTip(true); } }, true);
document.addEventListener('click', e => {
  if (qtyTipOpen && !qtyTipOpen.lay.contains(e.target) && !qtyTipOpen.btn.contains(e.target)) closeQtyTip(false);
});
window.addEventListener('resize', () => closeQtyTip(false));
document.addEventListener('scroll', e => { if (qtyTipOpen && !qtyTipOpen.lay.contains(e.target)) closeQtyTip(false); }, true);
