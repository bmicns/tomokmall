/**
 * AI 채팅 클라이언트 로직
 * 의존: window.SID (chat_renderer.php 인라인 스크립트에서 주입)
 * 방식: AJAX fetch (SSE 아님) — 서버 버퍼링 환경에서 안정적
 */

let isStreaming = false;
let accText     = '';

function setInput(text) {
  document.getElementById('inp').value = text;
  document.getElementById('inp').focus();
}

/** 메시지 행 추가. { bubble, content } 반환 */
function addMsg(role, text) {
  const wrap   = document.getElementById('messages');
  const row    = document.createElement('div');
  row.className = `msg ${role}`;

  const avatar = document.createElement('div');
  avatar.className = 'msg-avatar';
  avatar.textContent = role === 'user' ? '나' : 'AI';

  const content = document.createElement('div');
  content.className = 'msg-content';

  const bubble = document.createElement('div');
  bubble.className = 'msg-bubble';
  if (text) bubble.textContent = text;

  content.appendChild(bubble);
  row.appendChild(avatar);
  row.appendChild(content);
  wrap.appendChild(row);
  wrap.scrollTop = wrap.scrollHeight;
  return { bubble, content };
}

/**
 * 답변 글 형식 정리 — 말풍선은 글자 그대로 보여 주므로 마크다운 기호가 남지 않게.
 * 굵게(**…**)·제목(#) 기호 제거, 문장 끝 콜론('…제품입니다:')은 마침표로. 목록의 '제품명: 설명' 은 그대로.
 * 서버(app/rag.php rag_clean_answer_format)와 같은 규칙 — 이전 상담 복원(서버 정리 전 저장분)에도 적용.
 */
function cleanChatText(text) {
  return String(text ?? '')
    .replace(/\*\*([^*\n]+?)\*\*/g, '$1')
    .replace(/\*\*/g, '')
    .replace(/^[ \t]*#{1,6}[ \t]+/gm, '')
    .replace(/([다요죠])[ \t]*[:：][ \t]*$/gm, '$1.');
}

/** 첫 문장(~니다.) 뒤 줄 내림 — 뒤에 글이 더 있을 때만. 끝 빈 줄은 지움(말풍선 아래 한 줄 여백, 2026-11-26) */
function formatChatText(text) {
  if (!text) return '';
  // 첫 번째 "니다." 또는 "니다!" 뒤에 이어지는 글이 있으면 빈 줄 하나로 띄움(답이 그 문장으로 끝나면 줄을 더하지 않음)
  return cleanChatText(text).replace(/^(.*?니다[.!])\s*(?=\S)/, '$1\n\n').replace(/\s+$/, '');
}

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
    ${tip.rows.map(([k, v]) => `<div class="qty-tip-row"><span>${escHtml(k)}</span><b>${escHtml(v)}</b></div>`).join('')}
    ${tip.perRun ? '<div class="qty-tip-ft">줄마다 끝을 잘라 쓰는 기준입니다.</div>' : ''}`;
  document.body.appendChild(lay);
  lay.querySelector('.qty-tip-x').addEventListener('click', () => closeQtyTip(true));
  const r = btn.getBoundingClientRect();
  const w = lay.offsetWidth, h = lay.offsetHeight, vw = document.documentElement.clientWidth, vh = window.innerHeight;
  const left = Math.max(8, Math.min(r.right - w + 8, vw - w - 8));
  const top  = (r.bottom + 6 + h > vh - 8 && r.top - 6 - h > 8) ? r.top - 6 - h : r.bottom + 6;
  lay.style.left = left + 'px';
  lay.style.top  = top + 'px';
  btn.setAttribute('aria-expanded', 'true');
  qtyTipOpen = { lay, btn };
}
document.addEventListener('keydown', e => { if (e.key === 'Escape' && qtyTipOpen) closeQtyTip(true); });
document.addEventListener('click', e => {
  if (qtyTipOpen && !qtyTipOpen.lay.contains(e.target) && !qtyTipOpen.btn.contains(e.target)) closeQtyTip(false);
});
window.addEventListener('resize', () => closeQtyTip(false));
document.addEventListener('scroll', e => { if (qtyTipOpen && !qtyTipOpen.lay.contains(e.target)) closeQtyTip(false); }, true);

/** XSS 방지용 이스케이프 */
function escHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

/** 왼쪽 견적 패널 갱신 */
async function refreshEstPanel() {
  try {
    const r = await fetch('/api/cart.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ action: 'get' }),
    });
    const d = await r.json();
    if (d.ok) renderEstPanel(d.cart.items || [], d.cart.total || 0);
  } catch {}
}

function renderEstPanel(items, total) {
  const list     = document.getElementById('est-item-list');
  const empty    = document.getElementById('est-empty');
  const totalRow = document.getElementById('est-total-row');
  const totalEl  = document.getElementById('est-total');
  const btn      = document.getElementById('btn-est-req');

  // 기존 품목 행 제거
  list.querySelectorAll('.est-item').forEach(el => el.remove());

  if (!items || items.length === 0) {
    empty.style.display = '';
    totalRow.style.display = 'none';
    btn.classList.add('disabled');
    return;
  }

  empty.style.display = 'none';
  totalRow.style.display = '';
  btn.classList.remove('disabled');

  items.forEach(item => {
    const row = document.createElement('div');
    row.className = 'est-item';

    // 단가 0원 = 가격 문의 (견적 요청 페이지와 같은 규칙, 금액에서 제외)
    const subtotal = item.unit_price > 0 ? '₩' + new Intl.NumberFormat('ko-KR').format(item.subtotal) : '가격 문의';

    const thumbHtml = item.image_url
      ? `<img src="${escHtml(item.image_url)}" class="est-item-thumb" alt="">`
      : `<div class="est-item-thumb est-item-thumb-ph"></div>`;

    row.innerHTML = `
      <div class="est-item-top">
        ${thumbHtml}
        <div class="est-item-info">
          <div class="est-item-info-left">
            <div class="est-item-name">${escHtml(item.name)}</div>
            ${item.spec ? `<div class="est-item-spec">${escHtml(item.spec)}</div>` : ''}
          </div>
          <div class="est-item-info-right">
            <div class="est-item-qty-wrap">
              <input type="number" class="est-item-qty" value="${item.quantity}" min="1" max="999" data-pid="${item.product_id}">
              <button class="btn-est-remove" data-pid="${item.product_id}" title="삭제">×</button>
            </div>
            <span class="est-item-subtotal">${subtotal}</span>
          </div>
        </div>
      </div>
    `;

    row.querySelector('.est-item-qty').addEventListener('change', async (e) => {
      const qty = Math.max(1, Math.min(999, parseInt(e.target.value, 10) || 1));
      await cartAction('update', item.product_id, qty);
    });

    row.querySelector('.btn-est-remove').addEventListener('click', async () => {
      await cartAction('remove', item.product_id);
    });

    list.appendChild(row);
  });

  const hasInquiry = items.some(it => !(it.unit_price > 0));
  totalEl.textContent = total > 0
    ? '₩' + new Intl.NumberFormat('ko-KR').format(total) + (hasInquiry ? ' + 문의' : '')
    : '담당자 문의';
}

async function cartAction(action, productId, quantity) {
  try {
    const body = { action, product_id: productId };
    if (quantity !== undefined) body.quantity = quantity;
    const r = await fetch('/api/cart.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify(body),
    });
    // 오류는 200 + ok:false + error 로 온다. JSON 이 아니면(서버 오류 페이지 등) 일반 문구
    const d = await r.json().catch(() => null);
    if (!d || !d.ok) alert((d && d.error) || '변경한 내용을 저장하지 못했습니다.');
    await refreshEstPanel();
  } catch {}
}

async function clearEstimate() {
  if (!confirm('견적서를 모두 비우시겠습니까?')) return;
  try {
    await fetch('/api/cart.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'clear' }),
    });
    await refreshEstPanel();
  } catch {}
}

/** POST /api/cart.php — 견적서에 담기 */
async function addToEstimate(productId, qty, btn) {
  // 버튼 글자는 바꾸지 않음(사용자 요청 2026-11-30 — '담는 중…'·'추가됨 ✓' 없앰). 담는 동안 두 번 눌림만 막음
  btn.disabled    = true;
  try {
    const res  = await fetch('/api/cart.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ action: 'add', product_id: productId, quantity: qty }),
    });
    const data = await res.json();
    if (data.ok) {
      // 항상 파란 버튼 그대로, 누를 때마다 그 수량만큼 더 담김(사용자 요청 2026-11-24 — 초록 '담김 ✓'·비활성 없앰)
      btn.disabled    = false;
      await refreshEstPanel();
    } else {
      btn.disabled    = false;
      alert(data.error || '오류가 발생했습니다.');
    }
  } catch {
    btn.disabled    = false;
    // 서버에서 가격·판매 상태를 확인하지 못함(조회 실패 등) — 담기지 않았음을 안내
    alert('상품 가격·판매 상태를 확인하지 못해 담지 못했습니다. 잠시 후 다시 시도해 주세요.');
  }
}

/** 비교표 가격 칸: 현재가 대신 표시할 상태 문구 */
const PRICE_STATE_LABEL = {
  inquiry: '가격 문의',
  stopped: '판매 중지',
  changed: '판매 상품 변경',
  unknown: '가격 확인 불가',
};

/** product_cards 이벤트 → 비교 테이블 DOM */
function renderProductCards(products, container) {
  if (!products || products.length === 0) return;

  const wrap = document.createElement('div');
  wrap.className = 'compare-table';

  const fmt = n => new Intl.NumberFormat('ko-KR').format(n);
  // 화면 단가: 서버가 넣은 price_member(로그인 등급 단가 — 회원은 할인가, 비회원은 판매가)가 있으면 그 값, 없으면 판매가.
  // 예상 비용도 같은 단가 × 권장 수량(이전 상담 복원 화면에서 단가가 현재 기준으로 바뀌어도 표 금액이 서로 맞게)
  const viewPrice = p => (p.price_member != null ? Number(p.price_member) : Number(p.price_b2c));
  const viewCost  = p => (p.est_cost && p.est_cost > 0 && p.suggested_qty > 0) ? p.suggested_qty * viewPrice(p) : null;
  const rows = products.map(p => {
    // 가격 상태: 이전 상담 복원 시 서버가 현재가 기준 price_state를 넣음. 실시간 상담은 0원만 '가격 문의'
    const state   = p.price_state || (Number(p.price_b2c) > 0 ? 'ok' : 'inquiry');
    const blocked = state === 'stopped' || state === 'changed';
    const price   = state === 'ok'
      ? '₩' + fmt(viewPrice(p))
      : (PRICE_STATE_LABEL[state] || PRICE_STATE_LABEL.unknown);
    // 단위·예상 비용은 판매가가 있는 상품만(가격 문의·판매 중지·변경 상품에는 금액을 보이지 않음)
    // 'AI 상담 답변 개선(After)' 시안: 예상 비용 한 줄만(최저 표시·최저와의 차이·요약 박스·권장수량 계산식은 표에 펼쳐 두지 않음 — 수량 칸 아래 '권장 N개' 안내 버튼의 레이어로, 2026-11-30)
    const unitHtml = (state === 'ok' && p.unit) ? `<span class="compare-unit">/${escHtml(p.unit)}</span>` : '';
    const cost     = state === 'ok' ? viewCost(p) : null;   // 화면 단가(회원은 할인가) × 권장 수량
    const costHtml = (cost && cost > 0)
      ? `<div class="compare-cost">예상 비용 ₩${fmt(cost)}</div>`
      : '';
    const stateNote = state === 'changed'
      ? '<div class="compare-state-note">상담 이후 상품 규격이 바뀌어 담을 수 없습니다. 다시 상담해 주세요.</div>'
      : '';
    const detailUrl = `/product.php?id=${parseInt(p.id, 10)}`;
    // 사진·제품명 = 상품 상세 링크(새 창)
    const imgHtml = p.image_url
      ? `<a class="compare-img-link" href="${detailUrl}" target="_blank" rel="noopener" title="제품 상세 보기" tabindex="-1" aria-hidden="true"><img class="compare-img" src="${escHtml(p.image_url)}" alt="" loading="lazy" onerror="this.className='compare-img-ph';this.removeAttribute('src')"></a>`
      : `<div class="compare-img-ph"></div>`;
    // 수량 칸 = 답변 글에서 안내한 권장 수량(suggested_qty, 사용자 요청 2026-11-25). 계산할 수 없으면 1. 장바구니 상한 999 를 넘으면 999
    const startQty = (Number(p.suggested_qty) > 0) ? Math.min(999, Math.floor(Number(p.suggested_qty))) : 1;
    // 수량 칸 아래 '권장 N개' + 수량 안내 버튼(계산식은 답변 글 대신 레이어로 — 사용자 결정 2026-11-30 QtyBasis After)
    const tip = (Number(p.suggested_qty) > 0 && !blocked) ? qtyTipRows(p.qty_basis) : null;
    const recUnit = (tip && (tip.rows[tip.rows.length - 1][1].match(/\d(\D+)$/) || [])[1]) || p.unit || '개';
    const recHtml = (Number(p.suggested_qty) > 0 && !blocked)
      ? `<div class="compare-rec">권장 ${fmt(Math.floor(Number(p.suggested_qty)))}${escHtml(recUnit)}${tip ? `<button type="button" class="compare-rec-info" aria-label="수량 안내 보기" aria-expanded="false"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9.5"></circle><path d="M12 11v6" stroke-linecap="round"></path><circle cx="12" cy="7.6" r="1.1" fill="currentColor" stroke="none"></circle></svg></button>` : ''}</div>`
      : '';
    return `
      <tr data-pid="${p.id}">
        <td>${imgHtml}</td>
        <td>
          <a class="compare-name" href="${detailUrl}" target="_blank" rel="noopener" title="제품 상세 보기">${escHtml(p.name)}</a>
          ${(p.spec_label || p.spec) ? `<div class="compare-spec">${escHtml(p.spec_label || p.spec)}</div>` : ''}
          ${p.dim_note ? `<div class="compare-dim-note">${escHtml(p.dim_note)}</div>` : ''}
          ${p.load_note ? `<div class="compare-dim-note">${escHtml(p.load_note)}</div>` : ''}
          ${stateNote}
        </td>
        <td class="compare-price${state === 'ok' ? '' : ' is-state'}">${price}${unitHtml}${costHtml}</td>
        <td><input type="number" class="compare-qty" value="${startQty}" min="1" max="999" aria-label="${escHtml(p.name)} 수량"${blocked ? ' disabled' : ''}>${recHtml}</td>
        <td><button class="btn-compare-add"${blocked ? ' disabled' : ''}>견적추가</button></td>
      </tr>`;
  }).join('');

  wrap.innerHTML = `
    <table>
      <thead><tr>
        <th style="width:68px"></th>
        <th>제품명 / 규격</th>
        <th>가격</th>
        <th style="width:84px">수량</th>
        <th></th>
      </tr></thead>
      <tbody>${rows}</tbody>
    </table>`;

  wrap.querySelectorAll('tr[data-pid]').forEach(row => {
    const pid = parseInt(row.dataset.pid, 10);
    const btn = row.querySelector('.btn-compare-add');
    const qty = row.querySelector('.compare-qty');
    btn.addEventListener('click', () => {
      const q = Math.max(1, parseInt(qty.value, 10) || 1);   // 상한(999)은 장바구니 API 가 검증
      addToEstimate(pid, q, btn);
    });
    const info = row.querySelector('.compare-rec-info');
    const p = products.find(x => parseInt(x.id, 10) === pid);
    const tip = info && p ? qtyTipRows(p.qty_basis) : null;
    if (info && tip) info.addEventListener('click', e => { e.stopPropagation(); openQtyTip(info, tip); });
  });

  container.appendChild(wrap);
  document.getElementById('messages').scrollTop = 9999;
}

/** estimate_created 이벤트 → 견적 완료 카드 */
function renderEstimateCard(estimateId, container) {
  const card = document.createElement('div');
  card.className = 'estimate-card';
  card.innerHTML = `
    <div class="estimate-card-icon">✓</div>
    <div>
      <div class="estimate-card-title">견적 접수 완료</div>
      <div class="estimate-card-sub">견적번호 #${parseInt(estimateId, 10)} — 담당자가 연락드립니다.</div>
    </div>
  `;
  container.appendChild(card);
  document.getElementById('messages').scrollTop = 9999;
}

/** quote_draft 이벤트 → 한 장 견적 카드(금액은 서버 계산 그대로 — app/quote_draft.php, 2026-11-23 A8) */
function renderQuoteDraft(q, container) {
  const items = q.items || [];
  if (!items.length) return;
  const won = n => new Intl.NumberFormat('ko-KR').format(parseInt(n, 10) || 0) + '원';
  const f = q.freight || {};
  const rows = items.map(it => {
    const unit = parseInt(it.unit_price, 10) || 0;
    const qty  = parseInt(it.quantity, 10) || 0;
    const sub  = unit > 0 ? `${won(unit)} × ${qty}` : `수량 ${qty}`;
    return `<li class="quote-card-item">
        <div><div class="quote-card-name">${escHtml(it.name)}</div>
          <div class="quote-card-sub">${it.spec ? escHtml(it.spec) + ' · ' : ''}<span class="quote-card-nowrap">${escHtml(sub)}</span></div></div>
        <div class="quote-card-amt${unit > 0 ? '' : ' is-inquiry'}">${unit > 0 ? won(it.subtotal) : '가격 문의'}</div>
      </li>`;
  }).join('');
  const goods = parseInt(q.goods_total, 10) || 0;
  const goodsText = goods > 0 ? won(goods) + (q.has_inquiry ? ' + 문의' : '') : '담당자 문의';
  const fOk = f.status === 'ok';
  const freightLabel = '예상 운임' + (q.region ? ` (${escHtml(q.region)})` : '');
  const finalText = q.final === null || q.final === undefined ? '담당자 문의' : won(q.final);
  const card = document.createElement('div');
  card.className = 'quote-card';
  card.innerHTML = `
    <div class="quote-card-head"><span class="quote-card-title">견적서 (예상)</span>
      <span class="quote-card-region">${items.length}개 품목</span></div>
    ${q.restored ? '<div class="quote-card-old">이전 상담 때 계산한 금액입니다. 지금 금액은 견적 요청 화면에서 확인해 주세요.</div>' : ''}
    <ul class="quote-card-items">${rows}</ul>
    <div class="quote-card-sum">
      <div class="quote-card-row"><span>상품 합계</span><span>${escHtml(goodsText)}</span></div>
      <div class="quote-card-row"><span>${freightLabel}</span><span class="${fOk ? '' : 'is-pending'}">${escHtml(f.text || '')}</span></div>
      <div class="quote-card-row"><span>부가세 10% <small>(${escHtml(q.vat_basis || '')})</small></span><span>${q.vat === null || q.vat === undefined ? '-' : won(q.vat)}</span></div>
      <div class="quote-card-row quote-card-final"><span>최종 예상 금액</span>
        <span class="quote-card-final-val">${escHtml(finalText)}<small>${escHtml(q.final_suffix || '')}</small></span></div>
    </div>
    <div class="quote-card-notes">${(q.notes || []).map(n => `<div>※ ${escHtml(n)}</div>`).join('')}</div>
    <div class="quote-card-foot"><a class="quote-card-btn" href="/estimate.php">견적 요청하기</a></div>`;
  container.appendChild(card);
  document.getElementById('messages').scrollTop = 9999;
}

/** 답을 받지 못했을 때 고객 문구 — 기술 용어 없이(서버 app/rag.php rag_customer_error_text 와 같은 문장). 로그인 계정(카카오톡 안내 스크립트가 있음)은 카카오톡 채널 1:1 상담 끝말 */
function aiFailText() {
  return typeof renderConsultCta === 'function'
    ? '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주시거나 하단의 카카오톡 채널 1:1 상담을 통해 문의해주시면 안내 도와드립니다.'
    : '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.';
}

/** 답 글이 '하단의 카카오톡 채널 1:1 상담' 안내로 끝나면(미등록 답변 등) 그 답 아래에도 카카오톡 안내 — 추천표 아래 안내가 이미 있으면 그대로(consult-request.js, 로그인한 계정만) */
function consultCtaForText(text, content) {
  if (typeof renderConsultCta !== 'function' || !content || content.querySelector('.consult-cta')) return;
  if (consultCtaNeeded(text)) renderConsultCta(content);
}

/** SSE 이벤트 처리 (tool 결과 렌더링) */
function processEvent(event, content) {
  switch (event.type) {
    case 'product_cards':
      renderProductCards(event.products, content);
      // 상품이 추천될 때마다 추천표 바로 아래 '상담원 연결 유도' (consult-request.js)
      if (event.products && event.products.length && typeof renderConsultCta === 'function') {
        renderConsultCta(content);
      }
      break;
    case 'cart_update':
      refreshEstPanel();
      break;
    case 'quote_draft':
      renderQuoteDraft(event, content);
      break;
    case 'estimate_created':
      renderEstimateCard(event.estimate_id, content);
      refreshEstPanel();
      break;
    case 'spec_unavailable':
      renderSpecUnavailable(event, content);
      break;
    case 'legal_sources':
      renderLegalSources(event.sources, content);
      break;
    case 'material_sources':
      renderMaterialSources(event.sources, content);   // 2026-11-12: 답 글에는 '~에 따르면'을 쓰지 않고 출처는 한 줄 + 펼치기로(큰 박스는 2026-11-10 제거)
      break;
    case 'basic_sources':
      renderBasicSources(event, content);
      break;
  }
}

/** spec_unavailable 이벤트 → 기준 두께 적합 상품 미등록 안내(대체품 없음, 설계도서 확인·별도 견적) */
function renderSpecUnavailable(event, container) {
  const mm = parseInt(event.spec_mm, 10) || 0;
  const wrap = document.createElement('div');
  wrap.className = 'spec-unavailable';
  wrap.innerHTML = `<div class="spec-unavailable-title">두께 ${mm}mm 포장 블록 — 현재 등록된 적합 상품이 없습니다</div>
    <div class="spec-unavailable-body">${escHtml(event.item || '')} · 기준보다 얇은 제품은 대체로 추천하지 않습니다.<br>발주처 설계도서·시방서의 블록 규격(두께·크기·수량)을 확인해 주세요. 해당 규격은 별도 견적이 필요합니다.</div>`;
  container.appendChild(wrap);
}

/** material_sources 이벤트 → 답 아래 한 줄 '참고 자료: 제조사 제품 자료 · 출처 보기'(누르면 제조사·원문 목록). 판매 상품·가격 아님 */
function renderMaterialSources(sources, container) {
  if (!sources || sources.length === 0) return;
  // 같은 제조사는 한 줄로 묶고 원문 링크를 이어 붙인다(원문이 여러 개면 '원문 1·2')
  const byMaker = new Map();
  for (const s of sources.slice(0, 8)) {
    const m = s.maker || '';
    if (!byMaker.has(m)) byMaker.set(m, { links: [], pages: [] });
    const g = byMaker.get(m);
    const url = /^https?:\/\//.test(s.url || '') ? s.url : '';
    const cat = /^catalog:.*#p(\d+)$/.exec(s.url || '');   // 허락받은 제조사 카탈로그 — 링크 없이 쪽만
    if (url && !g.links.includes(url)) g.links.push(url);
    if (cat && !g.pages.includes(cat[1])) g.pages.push(cat[1]);
  }
  const items = [...byMaker.entries()].slice(0, 5).map(([maker, g]) => {
    const links = g.links.map((u, i) => `<a href="${escHtml(u)}" target="_blank" rel="noopener noreferrer">원문 보기${g.links.length > 1 ? ' ' + (i + 1) : ''}</a>`).join(' · ');
    return `<li>${escHtml(maker)}${links ? ' · ' + links : ''}${g.pages.length ? ' · 제조사 카탈로그 ' + g.pages.map(escHtml).join('·') + '쪽' : ''}</li>`;
  }).join('');
  const wrap = document.createElement('details');
  wrap.className = 'ref-sources';
  wrap.innerHTML = `<summary><span class="ref-sources-label"><svg class="ref-sources-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M2 5.5C4.5 4 8 4 12 6c4-2 7.5-2 10-.5V19c-2.5-1.5-6-1.5-10 .5-4-2-7.5-2-10-.5z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M12 6v13.5" fill="none" stroke="currentColor" stroke-width="1.6"/></svg>참고 자료: 제조사 제품 자료</span><span class="ref-sources-btn">출처 보기<svg class="ref-sources-chev" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span></summary><ul>${items}</ul>`;
  container.appendChild(wrap);
}

/** basic_sources 이벤트 → 답에 쓴 확인된 기본 정보(국가표준 번호·이름, 토목몰 등록 상품) — 제조사 자료·법령과 구분 */
function renderBasicSources(ev, container) {
  const st = (ev.standards || []).slice(0, 3);
  const pr = (ev.products || []).slice(0, 5);
  const pc = (ev.procurement || []).slice(0, 2);   // 공공조달 등록 현황(조달청 공공데이터 집계) — 다른 회사 품목, 토목몰 상품 인증 아님
  if (!st.length && !pr.length && !pc.length) return;
  const wrap = document.createElement('div');
  wrap.className = 'legal-sources basic-sources';
  const items = st.map(s => {
    const url = /^https?:\/\//.test(s.url || '') ? s.url : '';
    return `<li>${escHtml(s.ref || '')} ${escHtml(s.name || '')} · 국가표준 목록(표준 번호·이름 확인)${url ? ` · <a href="${escHtml(url)}" target="_blank" rel="noopener noreferrer">표준 정보</a>` : ''}</li>`;
  }).concat(pr.map(p => `<li>${escHtml(p.name || '')} · 토목몰 등록 상품${p.count ? ' ' + (parseInt(p.count, 10) || 0) + '개 규격' : ''}</li>`))
    .concat(pc.map(c => `<li>${escHtml(c.name || '')} · 조달청 품목 등록 현황 ${(parseInt(c.items, 10) || 0).toLocaleString('ko-KR')}개 품목${c.as_of ? ' (' + escHtml(c.as_of) + ' 기준)' : ''} · <a href="https://www.data.go.kr/data/15142663/fileData.do" target="_blank" rel="noopener noreferrer">공공데이터</a></li>`)).join('');
  const kinds = [st.length ? '국가표준 목록' : '', pr.length ? '토목몰 등록 상품' : '', pc.length ? '공공조달 등록 현황' : ''].filter(Boolean).join(' · ');
  wrap.innerHTML = `<div class="legal-sources-title">확인된 기본 정보 (${kinds})</div><ul>${items}</ul>`;
  container.appendChild(wrap);
}

/** legal_sources 이벤트 → 답변이 실제로 인용한 공식 법령 근거(기준명·조항·시행일·적용 조건·원문 링크) */
function renderLegalSources(sources, container) {
  if (!sources || sources.length === 0) return;
  const levelLabel = { original_verified: '공식 원문 검증', api_text_verified: '법제처 원문 조문 확인' };
  const wrap = document.createElement('div');
  wrap.className = 'legal-sources';
  const items = sources.map(s => {
    const url = /^https?:\/\//.test(s.url || '') ? s.url : '';
    return `
      <li class="legal-source">
        <div class="legal-source-head">
          <span class="legal-badge">법령</span>
          <strong>${escHtml(s.name)} ${escHtml(s.ref)}</strong>
        </div>
        <div class="legal-source-meta">${s.effective_date ? '시행 ' + escHtml(s.effective_date) + ' · ' : ''}${escHtml(levelLabel[s.verify_level] || '')}${url ? ` · <a href="${escHtml(url)}" target="_blank" rel="noopener">원문 보기</a>` : ''}</div>
        <div class="legal-source-cond">적용 조건: ${escHtml(s.applies_to)}</div>
      </li>`;
  }).join('');
  wrap.innerHTML = `<div class="legal-sources-title">공식 법령 근거 ${sources.length}건</div><ul>${items}</ul>`;
  container.appendChild(wrap);
}

async function send() {
  if (isStreaming) return;
  const inp = document.getElementById('inp');
  const msg = inp.value.trim();
  if (!msg) return;

  inp.value = '';
  document.getElementById('btn-send').disabled = true;
  document.getElementById('hints').style.display = 'none';
  isStreaming = true;
  accText     = '';
  let hasEvents = false;

  addMsg('user', msg);
  // 대화가 시작되면 '새 상담' 버튼 활성화
  const btnNew = document.getElementById('btn-new-chat');
  if (btnNew) btnNew.disabled = false;
  const { bubble, content } = addMsg('assistant', '');

  // 답변 기다리는 동안: 깜빡이는 커서 대신 '답변을 준비하고 있어요.' → '..' → '...' 반복(사용자 요청 2026-11-25)
  const cursor = document.createElement('span');
  cursor.className = 'chat-waiting';
  cursor.setAttribute('role', 'status');
  let dots = 1;
  const waitText = () => { cursor.textContent = '답변을 준비하고 있어요' + '.'.repeat(dots); };
  waitText();
  const waitTimer = setInterval(() => { dots = dots % 3 + 1; waitText(); }, 500);
  const stopWaiting = () => { clearInterval(waitTimer); cursor.remove(); };
  bubble.appendChild(cursor);

  try {
    const controller = new AbortController();
    const tid = setTimeout(() => controller.abort(), 85000);

    const r = await fetch('/chat.php?ask=1', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ sid: window.SID, msg }),
      signal:  controller.signal,
    });
    clearTimeout(tid);

    if (!r.ok) throw new Error('HTTP ' + r.status);
    const data = await r.json();

    stopWaiting();

    if (!data.ok) {
      bubble.textContent = data.error || aiFailText();
      consultCtaForText(bubble.textContent, content);
    } else {
      accText = data.text || '';
      bubble.textContent = formatChatText(accText);

      for (const event of (data.events || [])) {
        processEvent(event, content);
      }
      consultCtaForText(accText, content);
      hasEvents = (data.events || []).length > 0;

      if (!accText && !(data.events || []).length) {
        bubble.textContent = aiFailText();
        consultCtaForText(bubble.textContent, content);
      }
    }
  } catch (err) {
    stopWaiting();
    // 기다림 한도(85초)·연결 끊김·서버 오류 모두 같은 고객 문구 — 원인은 서버 로그 파일에 남김
    bubble.textContent = aiFailText();
    consultCtaForText(bubble.textContent, content);
  }

  document.getElementById('messages').scrollTop = 9999;
  await finalize(msg, accText, hasEvents);
}

async function finalize(userMsg, assistantMsg, hasEvents) {
  // 텍스트 없이 상품 추천표·견적 카드만 온 답변도 저장 (카드 내용은 서버 chat_logs에 기록됨)
  if (assistantMsg || hasEvents) {
    try {
      await fetch('/chat.php', {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({ sid: window.SID, user: userMsg, assistant: assistantMsg, has_events: !!hasEvents }),
      });
    } catch {}
  }
  isStreaming = false;
  document.getElementById('btn-send').disabled = false;
  document.getElementById('inp').focus();
}

function resetChat() {
  if (!confirm('대화를 초기화할까요?')) return;
  // 새 상담 키를 받도록 ?sid= 없이 다시 열기 (복원한 이전 상담에서도 새 상담 시작)
  location.href = '/chat.php';
}

// 페이지 로드 시 기존 견적 품목 반영
(async () => { await refreshEstPanel(); })();
