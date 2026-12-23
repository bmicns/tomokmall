/**
 * 우측 하단 'AI 빠른 상담' 창 (app/layout.php render_quick_chat, 사용자 결정 2026-11-23 — 지금 AI 상담과 비교용)
 * 화면: 'AI 빠른 상담 창(After)' 시안(2026-11-25 사용자 확정)
 * - [대화] 탭: AI 답 글 + 추천 제품 표(줄마다 [담기] — 12-09, 스위치 FEATURE_AI_QUICK_PICK_TABLE)(견적 표는 [견적 목록] 탭에), 첫 화면은 인사 + 질문 예시 칩 + 시작 타일(사진 올리기·이전 대화)
 * - [견적 목록] 탭: 창 안 목록(대화마다 서버 세션) — 수량 −/+·빼기, 배송 지역 17개 시·도, 상품 합계·예상 운반비·부가세·예상 합계.
 *   설치 길이로 수량을 맞춘 품목은 '권장 N개' + 수량 안내 레이어(qty-tip.js, 12-01).
 *   금액은 모두 서버 계산(quote_draft) 그대로 표시만 한다. [견적 요청하기] = 사이트 견적서로 옮기고 견적 요청 화면으로
 * - 아래에서 올라오는 시트: 도움말 · 견적서 사진 올리기(A10 — 안내를 보고 사진을 고르면 보냄, 긴 변 1600px JPEG 로 줄임,
 *   말풍선용 작은 사진은 이 탭 sessionStorage, 비교견적 사진은 서버에 표 부분만 보관해 이전 대화에서도 보임 — 12-09) · 이전 대화(로그인하면 서버의 내 대화 5개, 비로그인은 이 탭의 [새 대화] 전 대화 5개)
 * - 대화는 이 탭 동안(sessionStorage) 페이지를 옮겨도 이어짐
 * - 비교견적(2026-12-09, 시안 'CompareQuoteAfter'): 로그인 회원이 올린 견적서 사진 → 서버가 읽어 토목몰 회원가와 비교한 표(compare_quote)
 *   — 제품명·규격/수량/견적서 단가/구매 단가(차이 ↑↓)/[+], 일치 상품 없는 줄은 회색, '대안 상품 N개 >' 창, 금액 비교 상자, 카카오톡 상담.
 *   부가세 포함 여부를 모르면 먼저 묻는 칩 2개(compare_vat_ask). 하중 등급이 낮은 대안은 ⓘ 말풍선 + 담기 전 확인 창. 비회원은 '회원 전용 기능입니다' 창
 *   두께가 얇은 블록 대안(12-10 마스터님): 두께 차이·용도 표기 안내 줄 + 담을 때 사용 장소를 고르는 창(맞을 때만 담김). 판매 단위가 다른 줄은 가격 차이를 보이지 않음
 */
(function () {
  'use strict';
  const STORE = 'tomok.quickChat.v1';
  const MAX_LEN = 200;
  // 길이로 까는 자재는 줄 구성까지 말하는 예(10m씩 2줄·10m, 15m — 2026-11-26 설치 길이 질문 A13)
  const CHIPS = ['주차장 배수로 그레이팅 폭 300 10m씩 2줄', '차도 경계석 15m, 12m', '농경지 흄관 300 10m, 15m', '공원 보도블록 500㎡'];
  const PREV_MAX = 5;
  const PHOTO_MAX_BYTES = 10 * 1024 * 1024;
  const PHOTO_MAX_SIDE = 1600;
  const THUMB_SIDE = 480;   // 말풍선 사진(화면 160px 안팎, 선명하게 3배)
  const PHOTO_NAMES = ['견적서 사진 1장', '견적서 사진을 보냈어요'];
  const photoFull = new Map();   // 작은 사진 → 보낸 사진(크게 보기, 페이지를 옮기면 사라짐 — 그 뒤엔 서버에 보관한 사진)
  const PHOTO_PREFIX = '[견적서 사진에서 읽은 품목]';
  const CMP_PREFIX = '[비교견적 사진]';
  const API = '/api/chat/quick.php';
  const QTY_MAX = 99999;   // 견적 목록·장바구니·견적 요청 수량 상한(api/cart.php 와 같게)

  const $ = id => document.getElementById(id);
  const fab = $('qc-fab');
  const panel = $('qc-panel');
  if (!fab || !panel) return;
  const body = $('qc-body'), log = $('qc-log'), form = $('qc-form'), input = $('qc-input'), send = $('qc-send');
  const tabChat = $('qc-tab-chat'), tabList = $('qc-tab-list'), badge = $('qc-badge');
  const viewChat = $('qc-view-chat'), viewList = $('qc-view-list'), listBox = $('qc-list');
  const reqBtn = $('qc-request'), toastEl = $('qc-toast');
  const sheet = $('qc-sheet'), sheetTitle = $('qc-sheet-title'), hist = $('qc-hist');
  const file = $('qc-file'), drop = $('qc-drop');
  const PHOTO_ON = panel.dataset.photo === '1' && !!file;
  // 추천 제품 표·직접 담기(마스터님 요청 12-09 — app/features.php FEATURE_AI_QUICK_PICK_TABLE): 답 아래 추천 표, 줄마다 [담기]
  const PICK = panel.dataset.pick === '1';
  const COMPARE_ON = PHOTO_ON && panel.dataset.compare === '1';
  // 견적 목록 도착지·경유지 = 시·도 + 시·군·구(견적 요청 화면과 같은 목록 — public/assets/freight-region.js, 시안 QuickListFreightAfter 12-10)
  let FR_DATA = null;
  try { FR_DATA = JSON.parse(panel.dataset.fr || 'null'); } catch (e) {}
  let frUi = null;           // 배송 지역 칸(다시 그려도 드롭다운은 그대로 둠)

  let state = load();
  let busy = false;
  let quote = null;          // 견적 목록(서버 quote_draft) — 화면에 그대로 표시
  let listSeq = 0;           // 늦게 온 응답이 새 응답을 덮지 않게
  let sheetOpener = null;
  let toastTimer = 0;
  const qtyTimers = {};

  function load() {
    try {
      const s = JSON.parse(sessionStorage.getItem(STORE) || 'null');
      if (s && Array.isArray(s.msgs)) { if (!Array.isArray(s.prev)) s.prev = []; return s; }
    } catch (e) {}
    return { sid: '', open: false, tab: 'chat', msgs: [], prev: [] };
  }
  // 대화 글과 '견적서로 옮김' 바로가기만 남긴다(견적 표는 목록 탭이 서버에서 다시 받음)
  // 추천 제품 표(PICK)는 다시 그릴 칸만 남긴다(가격은 그때 표에 보인 값 — 담을 때 금액은 서버가 다시 계산)
  const PICK_KEYS = ['id', 'name', 'spec', 'spec_label', 'price_b2c', 'price_member', 'price_state', 'unit', 'image_url', 'suggested_qty', 'qty_basis', 'grade_mix'];
  const pickRows = ps => ps.slice(0, ps.some(p => p.grade_mix) ? 10 : 6);   // 하중 등급별 표는 뒤쪽 등급이 잘리지 않게 모두(12-23)
  const slimEvent = e => e.type === 'product_cards'
    ? { type: e.type, products: pickRows(e.products || []).map(p => Object.fromEntries(PICK_KEYS.filter(k => p[k] !== undefined).map(k => [k, p[k]]))) }
    : { type: e.type, url: e.url };
  // 보낸 견적서 사진: 작은 사진(img, 긴 변 THUMB_SIDE)은 이 탭에, 크게 보기는 서버에 보관한 표 부분(full — 비교견적 회원, 12-09)
  const slim = msgs => msgs.slice(-30).map(m => ({ role: m.role, text: m.text, img: m.img || undefined, full: m.full || undefined, error: m.error || undefined,
    events: (m.events || []).filter(e => ['estimate_moved', 'compare_quote', 'compare_vat_ask', 'weak_match'].includes(e.type) || (PICK && e.type === 'product_cards'))
      .map(e => e.type === 'estimate_moved' || e.type === 'product_cards' ? slimEvent(e) : (e.type === 'weak_match' ? { type: e.type } : e)) }));
  function save() {
    try {
      sessionStorage.setItem(STORE, JSON.stringify({ sid: state.sid, open: state.open, tab: state.tab, msgs: slim(state.msgs),
        prev: (state.prev || []).slice(0, PREV_MAX).map(c => ({ sid: c.sid, at: c.at, msgs: slim(c.msgs) })) }));
    } catch (e) {}
  }

  const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const won = n => new Intl.NumberFormat('ko-KR').format(parseInt(n, 10) || 0) + '원';
  const num = n => new Intl.NumberFormat('ko-KR').format(parseInt(n, 10) || 0);
  // 말풍선은 글자 그대로 — 마크다운 굵게·제목 기호만 정리
  const clean = t => String(t || '').replace(/\*\*(.+?)\*\*/g, '$1').replace(/^#+\s*/gm, '').trim();
  const safeUrl = u => (/^(https?:\/\/|\/(?!\/))/i.test(String(u || '')) ? String(u) : '');

  async function post(payload, opts) {
    const r = await fetch(API, Object.assign({ method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) }, opts || {}));
    try { return await r.json(); } catch (e) {   // 호스팅 오류 화면·끊긴 응답 — 실패 기록용으로 HTTP 코드를 붙임(12-09)
      const err = new Error('응답 읽기 실패'); err.http = r.status; throw err;
    }
  }

  // 화면에서 생긴 실패(응답 끊김·기다림 한도)를 서버 기록(app/logs/ai-fail.log)에 남김 — 마스터님 12-09 'AI 실패는 항상 기록'. 고객 화면에는 영향 없음
  function logFail(code, msg, startedAt, err) {
    try {
      fetch('/api/chat/fail-log.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, keepalive: true,
        body: JSON.stringify({ where: 'quick', sid: state.sid, msg: String(msg || '').slice(0, 200), code, http: (err && err.http) || 0,
          ms: Date.now() - startedAt, detail: err ? String(err.name === 'AbortError' ? '기다림 한도' : (err.message || '')).slice(0, 100) : '' }) }).catch(() => {});
    } catch (e) {}
  }

  function toast(text) {
    toastEl.textContent = text;
    toastEl.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { toastEl.hidden = true; }, 2400);
  }

  // ── 창 열고 닫기 · 탭 ──────────────────────────────
  function setOpen(open) {
    state.open = open;
    panel.hidden = !open;
    fab.setAttribute('aria-expanded', open ? 'true' : 'false');
    layout();
    save();
    if (open) {
      setTab(state.tab === 'list' ? 'list' : 'chat', false);
      render();
      refreshList();
    } else {
      closeSheet(false);
      fab.focus();
    }
  }

  function setTab(tab, focus) {
    state.tab = tab;
    const isList = tab === 'list';
    tabChat.setAttribute('aria-selected', isList ? 'false' : 'true');
    tabList.setAttribute('aria-selected', isList ? 'true' : 'false');
    tabChat.tabIndex = isList ? -1 : 0;
    tabList.tabIndex = isList ? 0 : -1;
    viewChat.hidden = isList;
    viewList.hidden = !isList;
    save();
    if (isList) { renderList(); refreshList(); }
    if (focus !== false) (isList ? tabList : input).focus();
  }

  // ── 대화 ──────────────────────────────────────────
  function aiRow(text, cls) {
    const row = document.createElement('div');
    row.className = 'qc-a' + (cls ? ' ' + cls : '');
    row.innerHTML = '<span class="qc-ai-badge" aria-hidden="true">AI</span><div class="qc-a-body"><span class="qc-sr">AI 답변: </span><div class="qc-a-text"></div></div>';
    row.querySelector('.qc-a-text').textContent = text;
    log.appendChild(row);
    return row;
  }

  function render() {
    log.textContent = '';
    const hello = aiRow('');
    hello.querySelector('.qc-a-text').innerHTML = PICK
      ? '안녕하세요. AI 빠른 상담입니다. 필요한 자재와 현장 조건을 알려 주세요. 상품 추천부터 필요 수량 계산, 견적 산출까지 빠르게 도와드립니다.'   // 첫 인사(톤 가이드 5-2, 마스터님 12-17)
      : '필요한 자재를 편하게 말씀해 주세요. 맞는 상품을 찾아 <b>견적 목록</b>에 담고, 설치 길이·면적을 알려 주시면 수량도 맞춰 드려요. 여러 줄을 설치하면 각 줄의 길이를 알려 주세요. (예: 10m씩 2줄 또는 10m, 15m)';
    if (!state.msgs.length) {
      const start = document.createElement('div');
      start.innerHTML = '<div class="qc-start-label">이렇게 물어보세요</div><div class="qc-chips"></div>';
      const chips = start.querySelector('.qc-chips');
      CHIPS.forEach(t => {
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'qc-chip'; b.textContent = t;
        b.addEventListener('click', () => ask(t));
        chips.appendChild(b);
      });
      log.appendChild(start);
      const tiles = document.createElement('div');
      tiles.className = 'qc-tiles';
      if (PHOTO_ON) tiles.appendChild(tile('<rect x="3" y="6" width="18" height="13" rx="2"/><circle cx="12" cy="12.5" r="3.2"/><path d="M8.5 6l1.5-2h4l1.5 2"/>', '비교견적 해보기', e => openSheet('photo', e.currentTarget)));
      tiles.appendChild(tile('<path d="M3.5 12a8.5 8.5 0 1 0 2.5-6"/><path d="M3.5 4v4.5H8"/><path d="M12 8v4.2l2.8 1.8"/>', '이전 대화 보기', e => openSheet('history', e.currentTarget)));
      log.appendChild(tiles);
    }
    state.msgs.forEach(m => {
      if (m.role === 'user') {
        const u = document.createElement('div');
        u.className = 'qc-u';
        u.innerHTML = '<span class="qc-sr">내 질문: </span>';
        // 견적서 사진: 아이콘·'견적서 사진 1장' 글자 대신 보낸 사진을 작게(12-09 마스터님) — 이전 대화처럼 사진이 없으면 빈 사진 자리만
        const photo = m.img || PHOTO_NAMES.includes(m.text) || String(m.text).startsWith('견적서 사진 — ');
        if (photo) {
          u.classList.add('qc-u-img');
          u.firstChild.textContent = '보낸 견적서 사진';
          if (m.img) {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'qc-u-thumb'; b.setAttribute('aria-label', '보낸 견적서 사진 크게 보기');
            const img = document.createElement('img');
            img.src = m.img; img.alt = '보낸 견적서 사진';
            b.appendChild(img);
            b.addEventListener('click', () => photoView(photoFull.get(m.img) || m.full || m.img, b));
            u.appendChild(b);
          } else {
            u.insertAdjacentHTML('beforeend', '<span class="qc-u-nophoto" aria-hidden="true"></span>');
          }
          if (!PHOTO_NAMES.includes(m.text)) {
            const t = document.createElement('span');
            t.textContent = m.text;
            u.appendChild(t);
          }
          log.appendChild(u);
          return;
        }
        u.appendChild(document.createTextNode(m.text));
        log.appendChild(u);
        return;
      }
      const cmp = (m.events || []).find(e => e.type === 'compare_quote');
      const vask = (m.events || []).find(e => e.type === 'compare_vat_ask');
      if (cmp) { log.appendChild(cmpBlock(m.text, cmp)); return; }
      const row = aiRow(clean(m.text), m.error ? 'is-error' : '');
      const picks = PICK ? (m.events || []).filter(e => e.type === 'product_cards').pop() : null;
      if (picks && (picks.products || []).length) row.querySelector('.qc-a-body').appendChild(pickTable(picks.products));
      if (vask && m === state.msgs[state.msgs.length - 1] && !busy) vatChips(row, vask);
      // '하단의 카카오톡 채널 1:1 상담' 안내가 있는 답 아래 카카오톡 안내(consult-request.js — 로그인한 계정에만 로드, 2026-11-30)
      if (typeof renderConsultCta === 'function' && (consultCtaNeeded(m.text) || (m.events || []).some(e => e.type === 'weak_match'))) {   // 제품을 잘 못 찾은 답(weak_match)에도(12-09)
          // 답을 받지 못한 안내(오류)에도 — 로그인 계정 끝말이 카카오톡 안내(11-30)
        renderConsultCta(row.querySelector('.qc-a-body'), { compact: true });
      }
      const moved = (m.events || []).find(e => e.type === 'estimate_moved');
      if (moved) {
        const a = document.createElement('a');
        a.className = 'qc-a-link';
        a.href = safeUrl(moved.url) || '/estimate.php';
        a.textContent = '견적 요청 화면으로 가기';
        row.querySelector('.qc-a-body').appendChild(a);
      }
    });
    body.scrollTop = body.scrollHeight;   // 세로 뒤집힌 칸: 브라우저마다 맨 아래 값이 달라 둘 다 맞춤
    body.scrollTop = 0;
  }

  // ── 추천 제품 표(12-09) ── 줄마다 사진·제품명·규격 | 가격 | 권장 수량 | [담기] (가격·권장 수량 열 분리 — 마스터님 12-17)(글자는 바뀌지 않음, 담았다는 알림 없음 — 11-30 결정)
  const PRICE_STATE = { inquiry: '가격 문의', stopped: '판매 중지', changed: '판매 상품 변경', unknown: '가격 확인 불가' };
  function pickTable(products) {
    const box = document.createElement('div');
    box.className = 'qc-picks';
    const rows = pickRows(products).map(p => {
      const pid = parseInt(p.id, 10) || 0;
      const price = p.price_member != null ? Number(p.price_member) : Number(p.price_b2c);
      const state = p.price_state || (Number(p.price_b2c) > 0 ? 'ok' : 'inquiry');
      const blocked = state === 'stopped' || state === 'changed';
      const unit = p.unit || '개';
      const need = Math.floor(Number(p.suggested_qty) || 0);
      const sq = Math.min(QTY_MAX, need);   // 권장 수량 그대로 담기(목록 수량 상한까지 — 12-09 마스터님: 0개로 담기던 문제)
      const tip = need > 0 && typeof qtyTipRows === 'function' && p.qty_basis ? qtyTipRows(p.qty_basis) : null;
      const rec = tip ? qtyTipRec(tip) : (need > 0 ? num(need) + unit : '');
      const spec = String(p.spec_label || p.spec || '').replace(/(\d)\s*[*xX]\s*(?=\d)/g, '$1×');
      const img = safeUrl(p.image_url);
      return `<li class="qc-pick" data-pid="${pid}" data-qty="${sq}">
          <a class="qc-pick-img" href="/product.php?id=${pid}" target="_blank" rel="noopener" tabindex="-1" aria-hidden="true">${img ? `<img src="${esc(img)}" alt="" loading="lazy" onerror="this.remove()">` : ''}</a>
          <div class="qc-pick-info">
            <a class="qc-pick-name" href="/product.php?id=${pid}" target="_blank" rel="noopener" title="${esc(p.name)}">${esc(p.name)}</a>
            ${spec ? `<div class="qc-pick-spec">${esc(spec)}</div>` : ''}
          </div>
          <div class="qc-pick-price">${state === 'ok' ? won(price) + '<span>/' + esc(unit) + '</span>' : esc(PRICE_STATE[state] || PRICE_STATE.unknown)}</div>
          <div class="qc-pick-rec">${rec && !blocked ? `<div class="qc-rec">${esc(rec)}${tip ? `<button type="button" class="qc-rec-info" data-act="tip" aria-label="수량 안내 보기" aria-expanded="false">${QTY_TIP_ICON}</button>` : ''}</div>` : '-'}</div>
          <button type="button" class="qc-pick-add" data-act="add"${blocked ? ' disabled' : ''} aria-label="${esc(p.name)} 담기">담기</button>
        </li>`;
    }).join('');
    box.innerHTML = `<div class="qc-picks-title">추천 상품</div><div class="qc-picks-head" aria-hidden="true"><span class="qc-ph-name">상품명</span><span class="qc-ph-price">가격</span><span class="qc-ph-rec">권장 수량</span><span class="qc-ph-add"></span></div><ul class="qc-picks-list">${rows}</ul>`;
    box.addEventListener('click', e => {
      const b = e.target.closest('button[data-act]');
      if (!b) return;
      const li = b.closest('[data-pid]');
      const pid = parseInt(li.dataset.pid, 10) || 0;
      if (b.dataset.act === 'tip') {
        const p = products.find(x => (parseInt(x.id, 10) || 0) === pid);
        const tip = p && typeof qtyTipRows === 'function' ? qtyTipRows(p.qty_basis) : null;
        if (tip) { e.stopPropagation(); openQtyTip(b, tip); }
        return;
      }
      addPick(pid, parseInt(li.dataset.qty, 10) || 0, b);
    });
    return box;
  }

  // [담기] → 창 안 목록(권장 수량, 없으면 수량 미정 0). 목록 탭 숫자만 바뀜
  async function addPick(pid, qty, btn) {
    if (!pid || btn.disabled) return;
    btn.disabled = true;
    if (!state.sid) await ensureSid();
    const d = await listChange({ action: 'add', product_id: pid, qty }, '담지 못했어요. 잠시 후 다시 시도해 주세요.');
    btn.disabled = false;
    if (d && d.ok) save();
  }

  async function ensureSid() {
    try {
      const d = await post({ action: 'new' });
      if (d.ok && d.sid) { state.sid = d.sid; save(); }
    } catch (e) {}
    return state.sid;
  }

  function tile(paths, label, onClick) {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'qc-tile';
    b.innerHTML = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg><span>${esc(label)}</span>`;
    b.addEventListener('click', onClick);
    return b;
  }

  function setBusy(on) {
    busy = on;
    syncSend();
    const at = $('qc-attach');
    if (at) at.disabled = on;
  }
  function syncSend() { send.disabled = busy || !input.value.trim(); }
  function grow() { input.style.height = '22px'; input.style.height = Math.min(88, input.scrollHeight) + 'px'; }

  // 답을 받지 못했을 때 고객 문구 — 기술 용어 없이(서버 app/rag.php rag_customer_error_text 와 같은 문장). 로그인 계정은 카카오톡 채널 1:1 상담 끝말
  function failText() {
    return typeof renderConsultCta === 'function'
      ? '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주시거나 하단의 카카오톡 채널 1:1 상담을 통해 문의해 주시면 안내 도와드립니다.'
      : '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.';
  }

  // 질문·사진 공통: 서버에 보내고 답 글을 붙이고, 견적 표가 오면 목록 탭을 바꿈
  async function request(payload, userText, typingText, timeoutMs, timeoutText, img) {
    setBusy(true);
    if (state.tab !== 'chat') setTab('chat', false);
    const mine = { role: 'user', text: userText };
    if (img) mine.img = img;
    state.msgs.push(mine);
    save(); render();
    // 기다리는 동안: '답변을 준비하고 있어요.' → '..' → '...' 반복(AI 상담 화면과 같게, 사용자 요청 2026-11-25)
    const typing = aiRow(typingText + '.', 'is-typing');
    typing.setAttribute('role', 'status');
    const typingEl = typing.querySelector('.qc-a-text');
    let dots = 1;
    const waitTimer = setInterval(() => { dots = dots % 3 + 1; typingEl.textContent = typingText + '.'.repeat(dots); }, 500);
    body.scrollTop = 0;
    let reply;
    const startedAt = Date.now();
    if (!state.sid) await ensureSid();   // 응답이 끊겨도 같은 대화에서 저장된 답을 다시 받을 수 있게 먼저 대화 번호를 받음(12-09)
    try {
      const ctrl = new AbortController();
      const tid = setTimeout(() => ctrl.abort(), timeoutMs);
      const d = await post(Object.assign({ sid: state.sid }, payload), { signal: ctrl.signal });
      clearTimeout(tid);
      if (d.sid) state.sid = d.sid;
      if (d.ok && d.asked) {
        const asked = String(d.asked);
        if (asked.startsWith(CMP_PREFIX)) mine.text = '견적서 사진 1장';
        else if (asked.startsWith(PHOTO_PREFIX)) mine.text = '견적서 사진 — 읽은 품목\n' + asked.replace(PHOTO_PREFIX, '').trim();
      }
      if (d.ok && typeof d.photo === 'string' && d.photo.startsWith('/api/chat/photo.php?')) mine.full = d.photo;   // 서버에 보관한 사진(이 탭을 떠나도 크게 보기)
      if (!d.ok && d.login_required) { mine.text = '견적서 사진 1장'; guestModal(); }
      reply = d.ok ? { role: 'ai', text: d.text || '', events: d.events || [] }
                   : { role: 'ai', text: d.error || failText(), error: true };
      const q = (d.events || []).filter(e => e.type === 'quote_draft').pop();
      if (q) {
        quote = q; listSeq++; syncBadge();
        // 담았다는 알림은 띄우지 않음(사용자 요청 2026-11-30) — 견적 목록 탭 숫자만 바뀜
      }
      if ((d.events || []).some(e => e.type === 'cart_update') && typeof refreshEstPanel === 'function') refreshEstPanel();
    } catch (e) {
      // 호스팅 쪽에서 응답이 중간에 끊겨도(서버는 답을 만들어 대화에 저장함 — 12-09 운영 '공원 보도블록 500㎡') 저장된 답을 다시 받아 봄
      const saved = e.name !== 'AbortError' && payload.action === 'ask' ? await recoverReply(payload.msg, startedAt + timeoutMs) : null;
      reply = saved || { role: 'ai', text: e.name === 'AbortError' && timeoutText ? timeoutText : failText(), error: true };   // 원인은 서버 로그 파일에 남김
      logFail(saved ? 'client_recovered' : (e.name === 'AbortError' ? 'client_timeout' : 'client_cut'), payload.msg || '[' + payload.action + ']', startedAt, e);
      if (saved) refreshList();
    }
    clearInterval(waitTimer);
    state.msgs.push(reply);
    save(); render();
    setBusy(false);
    input.focus();
  }

  // 끊긴 질문의 답을 서버에 저장된 이 대화(action 'load')에서 찾는다 — 마지막 질문이 같고 그 뒤에 답이 있을 때만. 기다림 한도까지 8초마다
  async function recoverReply(msg, until) {
    if (!state.sid) return null;
    while (Date.now() + 8000 < until) {
      await new Promise(r => setTimeout(r, 8000));
      let d = null;
      try { d = await post({ action: 'load', sid: state.sid }); } catch (e) {}
      const ms = d && d.ok && Array.isArray(d.msgs) ? d.msgs : [];
      const last = ms[ms.length - 1], prev = ms[ms.length - 2];
      if (last && prev && last.role === 'ai' && prev.role === 'user' && String(prev.text).trim() === String(msg).trim()) {
        return { role: 'ai', text: last.text || '', events: (last.events || []).filter(e => e.type === 'product_cards' || e.type === 'estimate_moved') };
      }
      if (d && !d.ok) return null;   // 남의 대화·기록 없음(비회원 쿠키 없음 등) — 기다리지 않음
    }
    return null;
  }

  function ask(text) {
    const msg = String(text || '').trim().slice(0, MAX_LEN);
    if (!msg || busy) return;
    input.value = ''; grow(); syncSend();
    return request({ action: 'ask', msg }, msg, '답변을 준비하고 있어요', 95000, '');
  }

  // ── 견적 목록 ──────────────────────────────────────
  function syncBadge() {
    const n = quote ? (quote.items || []).length : 0;
    badge.textContent = String(n);
    badge.classList.toggle('is-on', n > 0);
    tabList.setAttribute('aria-label', '견적 목록 ' + n + '개');
  }

  async function refreshList() {
    if (!state.sid) { quote = null; syncBadge(); if (state.tab === 'list') renderList(); return; }
    const seq = ++listSeq;
    let d = null;
    try { d = await post({ action: 'list', sid: state.sid }); } catch (e) {}
    if (seq !== listSeq || !d || !d.ok) return;
    if (d.sid) state.sid = d.sid;
    quote = d.quote || null;
    syncBadge();
    if (state.tab === 'list') renderList();
  }

  // 목록을 바꾸는 요청(수량·빼기·지역) — 응답의 견적 표로 다시 그림
  async function listChange(payload, failText) {
    const seq = ++listSeq;
    let d = null;
    try { d = await post(Object.assign({ sid: state.sid }, payload)); } catch (e) {}
    if (d && d.sid) state.sid = d.sid;
    if (d && d.quote && seq === listSeq) { quote = d.quote; syncBadge(); renderList(); }
    if (!d || !d.ok) { toast((d && d.error) || failText); if (!(d && d.quote)) refreshList(); }
    return d;
  }

  const unitOf = it => it.unit || '개';
  const subOf = it => {
    const unit = parseInt(it.unit_price, 10) || 0, qty = parseInt(it.quantity, 10) || 0;
    if (qty <= 0) return { text: '수량 미정', muted: true };
    if (unit <= 0) return { text: '가격 문의', muted: true };
    return { text: won(unit * qty), muted: false };
  };

  // 권장 수량 '수량 안내' 레이어(기존 상담 표와 같게 — public/assets/qty-tip.js, 12-01). 서버가 기억한 근거(qty_basis)가 있는 품목만
  const tipOf = it => (typeof qtyTipRows === 'function' && it.qty_basis) ? qtyTipRows(it.qty_basis) : null;

  // 하단 안내 = 견적 요청 화면과 같은 문장(마스터님 12-10)
  const FR_NOTES = [
    '※ 예상 운반비는 부가세 별도, 지게차 상하차·편도 기준입니다.',
    '※ 크레인·수작업 하차 또는 대형차 진입이 어려운 현장은 추가 운반비가 발생할 수 있습니다.',
    '※ 중량 미확인 품목은 운반비 산정에서 제외되며, 최종 운반비는 담당자 확인 후 안내·확정됩니다.',
    '※ 저상(로베드) 차량이 필요한 화물은 운반비를 별도 안내드립니다.'
  ];
  const FR_CLS = { sel: '', ic: 'qc-fic', qw: 'qc-fqw', q: 'qc-fq', sg: 'qc-fsg' };

  // 배송 지역 칸: 출발지(업체 지역, 한 줄) + 도착지 시·도·시·군·구 + '경유지 추가' 체크 → 경유지 시·도·시·군·구
  function frBuild() {
    const box = document.createElement('div');
    box.className = 'qc-region';
    box.innerHTML = '<div class="qc-region-title">배송 지역</div>'
      + '<div class="qc-fl"><span class="qc-lb">출발지</span><span class="qc-fv"></span></div>'
      + '<div class="qc-fl qc-fl-to"><span class="qc-lb">도착지</span><div class="qc-dds" data-fr="dest"></div></div>'
      + '<div class="qc-fl qc-fl-via"><span class="qc-lb"></span><label class="qc-vchk"><input type="checkbox">경유지 추가</label></div>'
      + '<div class="qc-fl qc-fl-to" data-fr="via-row" hidden><span class="qc-lb">경유지</span><div class="qc-dds" data-fr="via"></div></div>';
    const ui = {
      box, from: box.querySelector('.qc-fv'), destHost: box.querySelector('[data-fr="dest"]'),
      viaHost: box.querySelector('[data-fr="via"]'), viaRow: box.querySelector('[data-fr="via-row"]'),
      viaOn: box.querySelector('.qc-vchk input'), dest: null, via: null, sid: state.sid
    };
    ui.viaOn.addEventListener('change', () => {
      ui.viaRow.hidden = !ui.viaOn.checked;
      if (!ui.viaOn.checked && quote && quote.via) frSend();
    });
    return ui;
  }
  function frMake(host, name, value) {
    if (typeof window.FreightRegion !== 'function' || !FR_DATA) return null;
    return window.FreightRegion(host, { data: FR_DATA, cls: FR_CLS, name, value: value || '', autoOpen: true, noSearch: true, onChange: () => frSend() });
  }
  // 서버 견적 표의 지역과 화면 드롭다운 맞추기(다른 대화로 바뀌었거나 상담에서 지역을 말한 경우만 다시 만듦)
  function frSync() {
    const from = [...new Set((quote.from || []).map(o => o.vendor ? o.label + '(' + o.vendor + ')' : o.label))];   // 예: 경기도 평택시(상용콘크리트), 경기 화성시(동아산업)
    frUi.from.textContent = from.length ? from.join(', ') : '-';
    const rk = quote.region_key || '', vk = quote.via || '';
    if (!frUi.dest || frUi.dest.get() !== rk) frUi.dest = frMake(frUi.destHost, '도착지', rk);
    if (vk && !frUi.viaOn.checked) { frUi.viaOn.checked = true; frUi.viaRow.hidden = false; }
    if (!frUi.via || (vk && frUi.via.get() !== vk)) frUi.via = frMake(frUi.viaHost, '경유지', vk);
  }
  function frSend() {
    if (!frUi || !quote) return;
    const region = frUi.dest ? frUi.dest.get() : '';
    const via = frUi.viaOn.checked && frUi.via ? frUi.via.get() : '';
    if (region === (quote.region_key || '') && via === (quote.via || '')) return;
    quote.region_key = region || null; quote.region = region || null; quote.via = via || null;   // 응답 전에 다시 그려도 고른 값이 유지되게
    listChange({ action: 'region', region, via }, '배송 지역을 바꾸지 못했어요. 다시 시도해 주세요.');
  }
  // 예상 운반비 ⓘ 말풍선(마우스를 올리거나 초점·누르면): 업체마다 운임·출발지·경유지·거리·차량
  function frTip(parts, via) {
    const vr = parts.map(p => `<div class="qc-vr">
        <div class="qc-vr-h"><span>${esc(p.vendor || p.label)}</span><span>${won(parseInt(p.freight, 10) || 0)}</span></div>
        <dl><dt>출발지</dt><dd>${esc(p.label)}</dd>${via ? `<dt>경유지</dt><dd>${esc(via)}</dd>` : ''}<dt>거리</dt><dd>약 ${Math.round(Number(p.km) || 0).toLocaleString('ko-KR')}km</dd><dt>차량</dt><dd>${esc(p.trucks)}</dd></dl>
        ${p.len_note ? `<p class="qc-vr-why">${esc(p.len_note)}</p>` : ''}
      </div>`).join('');
    return `<span class="qc-tipw"><button type="button" class="qc-tipb" data-act="frtip" data-key="frtip" aria-label="업체별 운반비 보기" aria-expanded="false" aria-describedby="qc-fr-tip"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9.5"/><path d="M12 11v6" stroke-linecap="round"/><circle cx="12" cy="7.6" r="1.1" fill="currentColor" stroke="none"/></svg></button><div class="qc-tip" id="qc-fr-tip" role="tooltip"><div class="qc-tip-t">업체별 운반비</div>${vr}</div></span>`;
  }

  function renderList() {
    if (typeof closeQtyTip === 'function') closeQtyTip(false);   // 다시 그리면 버튼이 바뀌므로 열린 레이어는 닫음
    const keep = document.activeElement && listBox.contains(document.activeElement) ? document.activeElement.dataset.key : '';
    const items = quote ? (quote.items || []) : [];
    reqBtn.disabled = false;
    if (!items.length) {
      frUi = null;
      listBox.innerHTML = '<div class="qc-empty">아직 담은 상품이 없어요.<br>대화에서 자재를 물어보면 여기에 쌓여요.</div>';
      return;
    }
    const rows = items.map(it => {
      const pid = parseInt(it.product_id, 10) || 0;
      const unit = parseInt(it.unit_price, 10) || 0;
      const qty = parseInt(it.quantity, 10) || 0;
      const s = subOf(it);
      // 권장 수량은 대화 추천 표에만, 견적 목록에는 보이지 않음(마스터님 12-15)
      const spec = it.spec ? esc(String(it.spec).replace(/(\d)\s*[*xX]\s*(?=\d)/g, '$1×')) + ' · ' : '';   // 300*1000 → 300×1000(화면만)
      return `<div class="qc-item" data-pid="${pid}">
          <div class="qc-item-top">
            <div class="qc-item-info">
              <div class="qc-item-name" title="${esc(it.name)}">${esc(it.name)}</div>
              <div class="qc-item-meta">${spec}${unit > 0 ? won(unit) + '/' + esc(unitOf(it)) : '가격 문의'}</div>
            </div>
            <button type="button" class="qc-ib qc-del" data-act="del" data-key="del-${pid}" aria-label="${esc(it.name)} 빼기"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
          </div>
          <div class="qc-item-bottom">
            <div class="qc-stepper" role="group" aria-label="${esc(it.name)} 수량">
              <button type="button" class="qc-step" data-act="minus" data-key="minus-${pid}" aria-label="수량 줄이기"${qty <= 0 ? ' disabled' : ''}>−</button>
              <input type="text" class="qc-qty" inputmode="numeric" maxlength="6" value="${num(qty)}" data-key="qty-${pid}" aria-label="${esc(it.name)} 수량(${esc(unitOf(it))})">
              <button type="button" class="qc-step" data-act="plus" data-key="plus-${pid}" aria-label="수량 늘리기"${qty >= QTY_MAX ? ' disabled' : ''}>+</button>
            </div>
            <span class="qc-sub${s.muted ? ' is-muted' : ''}">${s.text}</span>
          </div>
        </div>`;
    }).join('');

    // 처음 그릴 때(또는 빈 목록 다음)만 틀을 만들고, 배송 지역 칸은 그대로 두어 열린 드롭다운·고른 값이 유지되게
    if (!frUi || !listBox.contains(frUi.box)) {
      listBox.innerHTML = '<div class="qc-items"></div>';
      frUi = frBuild();
      listBox.appendChild(frUi.box);
      const sum = document.createElement('div'); sum.className = 'qc-sum'; listBox.appendChild(sum);
      const nts = document.createElement('ul'); nts.className = 'qc-nts';
      FR_NOTES.forEach(t => { const li = document.createElement('li'); li.textContent = t; nts.appendChild(li); });
      listBox.appendChild(nts);
    }
    listBox.querySelector('.qc-items').innerHTML = rows;
    frSync();

    const f = quote.freight || {};
    const st = f.status || 'none';
    // 수량 미정(0) 품목이 있으면 서버가 운반비를 계산하지 않음(undecided) — 표기 '-'(11-26 사용자 요청)
    const fText = st === 'ok' ? won(f.amount) : st === 'negotiate' ? '별도 안내' : (st === 'missing_weight' || st === 'error') ? '별도 확인' : '-';
    const parts = st === 'ok' ? (f.parts || []) : [];
    const goods = parseInt(quote.goods_total, 10) || 0;
    const hasFinal = quote.final !== null && quote.final !== undefined;
    listBox.querySelector('.qc-sum').innerHTML = `
        <div class="qc-row"><span>상품 합계</span><span>${won(goods)}${quote.has_inquiry ? ' + 문의' : ''}</span></div>
        <div class="qc-row"><span class="qc-fz">예상 운반비${parts.length ? frTip(parts, f.via) : ''}</span><span>${esc(fText)}</span></div>
        <div class="qc-row"><span>부가세 10%</span><span>${quote.vat === null || quote.vat === undefined ? '-' : won(quote.vat)}</span></div>
        <div class="qc-total"><span>예상 합계</span><span class="qc-total-val">${hasFinal ? won(quote.final) : '담당자 문의'}${quote.has_inquiry && hasFinal ? '<small>+ 가격 문의 품목</small>' : ''}</span></div>`;
    if (keep) {
      const el = listBox.querySelector(`[data-key="${CSS.escape(keep)}"]`);
      if (el && !el.disabled) el.focus();
    }
  }

  // 수량 −/+·직접 입력: 화면은 바로 바꾸고, 서버에는 잠깐 모아서(연달아 누르면 마지막 값만) 보냄
  function bumpQty(pid, delta, absolute) {
    const it = quote && (quote.items || []).find(x => (parseInt(x.product_id, 10) || 0) === pid);
    if (!it) return;
    const base = absolute === undefined ? (parseInt(it.quantity, 10) || 0) + delta : absolute;
    const qty = Math.max(0, Math.min(QTY_MAX, base));
    if (qty === (parseInt(it.quantity, 10) || 0)) { renderList(); return; }
    it.quantity = qty;
    it.subtotal = (parseInt(it.unit_price, 10) || 0) * qty;
    listSeq++;   // 이 사이에 오는 이전 응답은 버림
    renderList();
    clearTimeout(qtyTimers[pid]);
    qtyTimers[pid] = setTimeout(() => listChange({ action: 'qty', product_id: pid, qty }, '수량을 바꾸지 못했어요. 다시 시도해 주세요.'), 350);
  }

  // 수량 칸 직접 입력(마스터님 12-09): 숫자만, 입력을 마치면(Enter·칸을 벗어남) 반영. 비우면 원래 수량
  listBox.addEventListener('input', e => {
    const t = e.target;
    if (!t.classList || !t.classList.contains('qc-qty')) return;
    const v = t.value.replace(/[^0-9]/g, '').slice(0, 5);
    if (v !== t.value) t.value = v;
  });
  listBox.addEventListener('keydown', e => {
    if (e.key === 'Enter' && e.target.classList && e.target.classList.contains('qc-qty')) { e.preventDefault(); e.target.blur(); }
  });
  listBox.addEventListener('change', e => {
    const t = e.target;
    if (!t.classList || !t.classList.contains('qc-qty')) return;
    const row = t.closest('[data-pid]');
    const pid = row ? (parseInt(row.dataset.pid, 10) || 0) : 0;
    const raw = t.value.replace(/[^0-9]/g, '');
    if (raw === '') { renderList(); return; }
    bumpQty(pid, 0, parseInt(raw, 10));
  });
  listBox.addEventListener('click', e => {
    const b = e.target.closest('button[data-act]');
    if (!b || !listBox.contains(b)) return;
    const row = b.closest('[data-pid]');
    const pid = row ? (parseInt(row.dataset.pid, 10) || 0) : 0;
    const act = b.dataset.act;
    if (act === 'plus') bumpQty(pid, 1);
    else if (act === 'minus') bumpQty(pid, -1);
    else if (act === 'tip') {
      const it = (quote.items || []).find(x => (parseInt(x.product_id, 10) || 0) === pid);
      const tip = it ? tipOf(it) : null;
      if (tip) { e.stopPropagation(); openQtyTip(b, tip); }
    }
    else if (act === 'del') {
      const it = (quote.items || []).find(x => (parseInt(x.product_id, 10) || 0) === pid);
      clearTimeout(qtyTimers[pid]);
      // 화면에서 바로 빼고(금액·운반비는 서버 응답으로 바뀜), 실패하면 응답의 목록으로 되돌림 — 마스터님 12-10 '삭제가 느림'
      quote.items = (quote.items || []).filter(x => (parseInt(x.product_id, 10) || 0) !== pid);
      listSeq++; syncBadge(); renderList(); tabList.focus();
      listChange({ action: 'remove', product_id: pid }, '빼지 못했어요. 다시 시도해 주세요.')
        .then(d => { if (d && d.ok) toast((it ? it.name : '상품') + ' 뺐어요'); });
    } else if (act === 'frtip') {
      const tip = b.parentNode.querySelector('.qc-tip');
      const on = !tip.classList.contains('is-on');
      tip.classList.toggle('is-on', on); b.setAttribute('aria-expanded', on ? 'true' : 'false');
    }
  });

  // [견적 요청하기]: 창 안 목록을 사이트 견적서로 옮기고(수량 미정 품목 제외) 견적 요청 화면으로
  async function toEstimate() {
    if (busy) return;
    // 비회원은 견적 요청 불가(2026-12-02) — 이 화면에서 로그인 창만 띄운다(app/layout.php openAuthModal)
    if (window.TM_GUEST && typeof window.openAuthModal === 'function') { window.openAuthModal('login'); return; }
    if (!quote || !(quote.items || []).some(it => (parseInt(it.quantity, 10) || 0) > 0)) {
      toast('수량이 있는 상품을 먼저 담아 주세요');
      return;
    }
    busy = true; reqBtn.disabled = true;
    let d = null;
    try { d = await post({ action: 'to_estimate', sid: state.sid }); } catch (e) {}
    busy = false; reqBtn.disabled = false;
    if (d && d.ok) {
      if ((d.skipped || []).length) {
        state.msgs.push({ role: 'ai', text: '수량이 정해지지 않아 견적서로 옮기지 않은 품목: ' + d.skipped.join(', '), error: true });
        save();
      }
      state.open = false; save();   // 견적 요청 화면으로 넘어가면 상담 창은 닫음(마스터님 12-10)
      location.href = safeUrl(d.url) || '/estimate.php';
      return;
    }
    toast((d && d.error) || '견적서로 옮기지 못했어요. 다시 시도해 주세요.');
  }

  // ── 시트(도움말·사진 올리기·이전 대화) ─────────────────
  function openSheet(name, opener) {
    if (name === 'photo' && !PHOTO_ON) return;
    if (name === 'photo' && COMPARE_ON && window.TM_GUEST) { guestModal(opener); return; }   // 비교견적은 회원 전용(12-07 결정)
    sheetOpener = opener || document.activeElement;
    let title = '';
    sheet.querySelectorAll('.qc-sheet-part').forEach(p => {
      const on = p.dataset.sheet === name;
      p.hidden = !on;
      if (on) title = p.dataset.title || '';
    });
    sheetTitle.textContent = title;
    sheet.hidden = false;
    sheet.dataset.open = name;
    if (name === 'history') loadHistory();
    $('qc-sheet-close').focus();
  }
  function closeSheet(restore) {
    if (sheet.hidden) return;
    sheet.hidden = true;
    sheet.dataset.open = '';
    if (drop) drop.classList.remove('is-over');
    if (restore !== false && sheetOpener && document.body.contains(sheetOpener)) sheetOpener.focus();
    sheetOpener = null;
  }
  sheet.addEventListener('click', e => { if (e.target === sheet) closeSheet(); });
  $('qc-sheet-close').addEventListener('click', () => closeSheet());

  // 시트 안에서 Tab 이 시트 밖으로 나가지 않게
  sheet.addEventListener('keydown', e => {
    if (e.key !== 'Tab') return;
    const els = Array.from(sheet.querySelectorAll('button, [tabindex="0"]')).filter(el => !el.disabled && el.offsetParent !== null);
    if (!els.length) return;
    const first = els[0], last = els[els.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  });

  // 이전 대화: 로그인하면 서버의 내 빠른 창 대화 5개(다른 탭·기기에서도), 비로그인은 이 탭의 [새 대화] 전 대화 5개
  const timeText = at => {
    const d = new Date(at || Date.now()), now = new Date();
    const h = d.getHours();
    const hm = (h < 12 ? '오전 ' : '오후 ') + ((h % 12) || 12) + ':' + String(d.getMinutes()).padStart(2, '0');
    const y = new Date(now); y.setDate(now.getDate() - 1);
    if (d.toDateString() === now.toDateString()) return '오늘 ' + hm;
    if (d.toDateString() === y.toDateString()) return '어제 ' + hm;
    return (d.getMonth() + 1) + '월 ' + d.getDate() + '일';
  };
  function histItem(first, at, onClick) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'qc-hist-item';
    b.innerHTML = `<span class="qc-hist-text"><span class="qc-hist-title">${esc(String(first || '').split('\n')[0])}</span><span class="qc-hist-meta">${esc(timeText(at))}</span></span><span class="qc-hist-open" aria-hidden="true">열기</span>`;
    b.addEventListener('click', onClick);
    hist.appendChild(b);
  }
  function histNote(text) {
    hist.textContent = '';
    const p = document.createElement('p');
    p.className = 'qc-hist-empty';
    p.textContent = text;
    hist.appendChild(p);
  }
  const NO_PREV = '이전 대화가 없어요. 새 대화를 시작하면 지금 대화가 여기에 남아요.';
  async function loadHistory() {
    histNote('불러오는 중…');
    let d = null;
    try { d = await post({ action: 'history', sid: state.sid }); } catch (e) {}
    if (sheet.dataset.open !== 'history') return;
    hist.textContent = '';
    if (d && d.ok && d.server) {
      if (!(d.list || []).length) histNote(NO_PREV);
      else d.list.forEach(c => histItem(c.first, c.at, () => restoreServer(c.sid)));
      if (d.guest) guestFoot();
      return;
    }
    const list = state.prev || [];
    if (!list.length) { histNote(NO_PREV); return; }
    list.forEach((c, i) => histItem((c.msgs.find(m => m.role === 'user') || {}).text || '', c.at, () => restorePrev(i)));
  }

  // 비회원: 이 기기(쿠키)에서만 30일 보관 안내 + '이 기기 상담 기록 지우기'(두 번 눌러 확인 — 브라우저 확인 창 없이)
  function guestFoot() {
    const foot = document.createElement('div');
    foot.className = 'qc-hist-foot';
    const p = document.createElement('p');
    p.textContent = '비회원 상담은 이 기기에서만 마지막 대화 후 30일 동안 보여요. 로그인하면 내 계정으로 옮겨져요.';
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'qc-hist-forget';
    b.textContent = '이 기기 상담 기록 지우기';
    b.addEventListener('click', async () => {
      if (!b.dataset.armed) { b.dataset.armed = '1'; b.textContent = '한 번 더 누르면 모두 지워요'; return; }
      b.disabled = true;
      let r = null;
      try { r = await (await fetch('/api/chat/history.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'forget' }) })).json(); } catch (e) {}
      if (!r || !r.ok) { b.disabled = false; b.textContent = '지우지 못했어요. 다시 눌러 주세요'; return; }
      state = { sid: '', open: true, tab: 'chat', msgs: [], prev: [] };
      quote = null; listSeq++; syncBadge(); save(); render();
      histNote('이 기기의 상담 기록을 지웠어요.');
    });
    foot.append(p, b);
    hist.appendChild(foot);
  }

  async function restoreServer(sid) {
    if (busy) return;
    busy = true;
    let d = null;
    try { d = await post({ action: 'load', sid }); } catch (e) {}
    busy = false;
    if (!d || !d.ok) { histNote((d && d.error) || '대화를 불러오지 못했어요.'); return; }
    state = { sid: d.sid, open: true, tab: 'chat', msgs: d.msgs || [], prev: state.prev || [] };
    afterRestore();
  }
  function restorePrev(i) {
    if (busy) return;
    const list = (state.prev || []).slice();
    const [c] = list.splice(i, 1);
    if (!c) return;
    if (state.msgs.some(m => m.role === 'user')) list.unshift({ sid: state.sid, at: Date.now(), msgs: state.msgs.slice(-30) });
    state = { sid: c.sid, open: true, tab: 'chat', msgs: c.msgs, prev: list.slice(0, PREV_MAX) };
    afterRestore();
  }
  function afterRestore() {
    quote = null; syncBadge();
    save(); closeSheet(false); setTab('chat', false); render(); refreshList(); input.focus();
  }

  async function newChat() {
    if (busy) return;
    const prev = (state.prev || []).slice();
    if (state.msgs.some(m => m.role === 'user')) prev.unshift({ sid: state.sid, at: Date.now(), msgs: state.msgs.slice(-30) });
    state = { sid: '', open: true, tab: 'chat', msgs: [], prev: prev.slice(0, PREV_MAX) };
    quote = null; listSeq++; syncBadge();
    closeSheet(false);
    setTab('chat', false);
    render();
    try {
      const d = await post({ action: 'new' });
      if (d.ok) state.sid = d.sid;
    } catch (e) {}
    save(); input.focus();
  }

  // ── 견적서 사진 올리기(A10) ─────────────────────────
  // 긴 변 1600px JPEG 로 줄임(흰 바탕 — png 투명 부분이 검게 되지 않게)
  function shrink(f) {
    return new Promise((resolve, reject) => {
      const url = URL.createObjectURL(f);
      const img = new Image();
      img.onload = () => {
        const k = Math.min(1, PHOTO_MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
        const c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(img.naturalWidth * k));
        c.height = Math.max(1, Math.round(img.naturalHeight * k));
        const g = c.getContext('2d');
        g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
        g.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        resolve(c.toDataURL('image/jpeg', 0.85));
      };
      img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('decode')); };
      img.src = url;
    });
  }

  // 보낸 사진(data URL) → 말풍선용 작은 사진
  function shrinkData(src, side, q) {
    return new Promise((resolve, reject) => {
      const img = new Image();
      img.onload = () => {
        const k = Math.min(1, side / Math.max(img.naturalWidth, img.naturalHeight));
        const c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(img.naturalWidth * k));
        c.height = Math.max(1, Math.round(img.naturalHeight * k));
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        resolve(c.toDataURL('image/jpeg', q));
      };
      img.onerror = () => reject(new Error('decode'));
      img.src = src;
    });
  }
  // 말풍선 사진을 누르면 화면 전체에서 크게(닫기 = X·바깥·Esc, 닫으면 사진으로 돌아감)
  function photoView(src, opener) {
    const wrap = document.createElement('div');
    wrap.className = 'qc-photo-view';
    wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-modal', 'true'); wrap.setAttribute('aria-label', '보낸 견적서 사진');
    wrap.innerHTML = '<button type="button" class="qc-photo-x" aria-label="닫기">' + SVG_X.replace(/18/g, '24') + '</button>';
    const img = document.createElement('img');
    img.src = src; img.alt = '보낸 견적서 사진';
    wrap.appendChild(img);
    const close = () => { wrap.remove(); document.removeEventListener('keydown', onKey, true); if (opener && document.body.contains(opener)) opener.focus(); };
    const onKey = e => {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
      else if (e.key === 'Tab') { e.preventDefault(); wrap.querySelector('button').focus(); }
    };
    wrap.addEventListener('click', e => { if (e.target !== img) close(); });
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(wrap);
    wrap.querySelector('button').focus();
  }

  // 사진 올리기 시트(안내를 본 상태)에서 고르거나 끌어다 놓은 사진 → 바로 보냄
  async function usePhoto(f) {
    if (!f || busy) return;
    if (file) file.value = '';
    if (!/^image\/(jpeg|png)$/.test(f.type)) { toast('JPG 또는 PNG 형식의 사진만 첨부할 수 있습니다.'); return; }
    if (f.size > PHOTO_MAX_BYTES) { toast('사진은 10MB 이하의 파일로 첨부해 주세요.'); return; }
    let image = '';
    try { image = await shrink(f); } catch (e) { toast('사진을 인식할 수 없습니다. 선명한 사진으로 다시 첨부해 주세요.'); return; }
    closeSheet(false);
    let thumb = '';
    try { thumb = await shrinkData(image, THUMB_SIDE, 0.75); photoFull.set(thumb, image); } catch (e) {}
    if (COMPARE_ON) {
      request({ action: 'photo', image, consent: true }, '견적서 사진 1장', '견적서를 분석하고 상품 가격을 비교하고 있어요', 150000, '사진을 읽지 못했습니다. 품목이 적게 보이게 나눠 찍어 다시 올려 주세요.', thumb);
      return;
    }
    request({ action: 'photo', image, consent: true }, '견적서 사진을 보냈어요', '사진에서 품목을 읽고 있어요', 150000, '사진을 읽지 못했습니다. 품목이 적게 보이게 나눠 찍어 다시 올려 주세요.', thumb);
  }

  if (PHOTO_ON) {
    const pick = () => { if (!busy) file.click(); };
    $('qc-pick').addEventListener('click', pick);
    drop.addEventListener('click', pick);
    drop.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
    file.addEventListener('change', () => usePhoto(file.files && file.files[0]));
    const at = $('qc-attach');
    if (at) at.addEventListener('click', e => openSheet('photo', e.currentTarget));
    // 끌어다 놓기: 창에 사진을 끌고 오면 안내가 있는 사진 올리기 시트를 열고, 놓으면 보냄
    const isFileDrag = e => Array.from((e.dataTransfer && e.dataTransfer.types) || []).includes('Files');
    panel.addEventListener('dragenter', e => {
      if (!isFileDrag(e)) return;
      e.preventDefault();
      if (COMPARE_ON && window.TM_GUEST) return;
      if (sheet.dataset.open !== 'photo' && !busy) openSheet('photo');
      drop.classList.add('is-over');
    });
    panel.addEventListener('dragover', e => { if (!isFileDrag(e)) return; e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; });
    panel.addEventListener('dragleave', e => { if (isFileDrag(e) && !panel.contains(e.relatedTarget)) drop.classList.remove('is-over'); });
    panel.addEventListener('drop', e => {
      if (!isFileDrag(e)) return;
      e.preventDefault();
      drop.classList.remove('is-over');
      if (sheet.dataset.open === 'photo') usePhoto(e.dataTransfer.files && e.dataTransfer.files[0]);
    });
  }

  // ── 비교견적(2026-12-09) ─────────────────────────────
  const CMP_LO = '#004EA1', CMP_HI = '#222222', CMP_HI_D = '#777777';   // 토목몰이 싸면 파랑, 비싸면 검정·회색(12-09 확정)
  const CMP_WHY = { same: '동일 규격의 타사 상품', near: '가장 가까운 규격', up: '하중 등급 높음', grade: '하중 등급이 낮은 상품', thin: '두께가 얇은 상품' };
  // 두께가 얇은 블록을 담을 때 고르는 사용 장소(12-10 마스터님) — 판정(ok·no·unknown)은 서버가 상품마다 보냄(app/compare_quote.php cmp_block_place)
  const SVG_UP = '<svg class="cq-ar" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20V5M6 11l6-6 6 6"/></svg>';
  const SVG_DN = '<svg class="cq-ar" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v15M6 13l6 6 6-6"/></svg>';
  const SVG_PLUS = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>';
  const SVG_X = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
  const SVG_NEXT = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
  const SVG_TIP = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9.5"/><path d="M12 11v6M12 7.5v.01"/></svg>';
  const unitX = u => String(u || '').trim().replace(/^(?:[mM]\^?2|㎡)$/, 'm²').replace(/^(?:[mM]\^?3|㎥)$/, 'm³');   // 예전 결과의 m2 도 m²(12-10, 서버 cmp_unit_text 와 같음)
  const qtyText = (q, u) => q == null ? '-' : (Math.round(q * 100) / 100).toLocaleString('ko-KR') + unitX(u);
  const priceOr = n => n == null ? '-' : won(n);
  const specX = t => String(t || '').replace(/(\d)\s*[*xX]\s*(?=\d)/g, '$1×');   // 300*1000 → 300×1000(화면만)
  const fgOf = d => d != null && d < 0 ? CMP_LO : CMP_HI;
  const dfgOf = d => d != null && d < 0 ? CMP_LO : CMP_HI_D;
  // 차이 줄: 'N원 ↓'(저렴)·'N원 ↑'(높음)·'같음', 화면 읽기 프로그램에는 '저렴'·'높음'
  function diffHtml(d) {
    if (d == null) return '';
    if (d === 0) return `<div class="cq-df" style="color:${CMP_HI_D}">같음</div>`;
    return `<div class="cq-df" style="color:${dfgOf(d)}"><span>${won(Math.abs(d))}</span><span class="qc-sr">${d < 0 ? ' 저렴' : ' 높음'}</span>${d < 0 ? SVG_DN : SVG_UP}</div>`;
  }
  // 판매 단위를 맞춘 줄(12-10): 견적서에 적힌 원래 단가를 작은 글자로('㎡당 33,000원')
  const perUnit = (u, n) => (u || '개') + '당 ' + won(n);
  function origHtml(r) {
    const o = r.quote_orig;
    return o && o.theirs != null ? `<div class="cq-df" style="color:${CMP_HI_D}">${esc(perUnit(o.unit, o.theirs))}</div>` : '';
  }
  function addBtn(label, onClick) {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'cq-add'; b.title = '견적 목록에 담기';
    b.setAttribute('aria-label', label + ' 견적 목록에 담기');
    b.innerHTML = SVG_PLUS;
    b.addEventListener('click', onClick);
    return b;
  }
  // 제품명: 한 줄 + 말줄임(PC 마우스 올리면 전체), 누르면 그 행 펼침
  function nameCell(name, spec, muted) {
    const wrap = document.createElement('div');
    wrap.innerHTML = `<div class="cq-nm${muted ? ' is-muted' : ''}"><span class="cq-nt" role="button" tabindex="0" aria-expanded="false" title="${esc(name)}">${esc(name)}</span></div><div class="cq-sp">${esc(specX(spec))}</div>`;
    const nt = wrap.querySelector('.cq-nt');
    const tog = () => { const on = nt.classList.toggle('is-open'); wrap.querySelector('.cq-sp').classList.toggle('is-open', on); nt.setAttribute('aria-expanded', on ? 'true' : 'false'); };
    nt.addEventListener('click', tog);
    nt.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); tog(); } });
    return wrap;
  }
  function altLink(n, onClick) {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'cq-alt';
    b.innerHTML = `<span>대안 상품 ${n}개</span>${SVG_NEXT}`;
    b.addEventListener('click', e => onClick(e.currentTarget));
    return b;
  }

  // 비교 결과 한 덩어리: AI 안내 글 → 표 → 금액 비교 상자 → 카카오톡 상담
  function cmpBlock(text, ev) {
    const box = document.createElement('div');
    box.className = 'cq';
    const head = aiRow(clean(text));
    log.removeChild(head);
    box.appendChild(head);
    const rows = ev.rows || [], miss = ev.miss || [];
    const tb = document.createElement('table');
    tb.className = 'cq-tb';
    tb.innerHTML = '<thead><tr><th scope="col">상품명 / 규격</th><th scope="col" class="cq-qt">수량</th><th scope="col" class="cq-pc">견적서 단가</th><th scope="col" class="cq-pc">구매 단가</th><th scope="col" class="cq-ac"><span class="qc-sr">담기</span></th></tr></thead>';
    const tbody = document.createElement('tbody');
    rows.forEach(r => {
      const tr = document.createElement('tr');
      const d = r.theirs == null || r.unit_diff ? null : r.ours - r.theirs;   // 판매 단위가 다르면 가격을 비교하지 않음(12-10)
      const c1 = document.createElement('td');
      c1.appendChild(nameCell(r.our_name || r.name, r.our_spec || r.spec, false));
      if ((r.alts || []).length) c1.appendChild(altLink(r.alts.length, op => altModal(r, true, op)));
      tr.appendChild(c1);
      tr.insertAdjacentHTML('beforeend', `<td class="cq-qt">${esc(qtyText(r.qty, r.unit))}</td><td class="cq-pc">${esc(priceOr(r.theirs))}${origHtml(r)}</td>`
        + `<td class="cq-pc"><div style="font-weight:${d != null && d < 0 ? 700 : 400};color:${fgOf(d)}">${esc(won(r.ours))}</div>${r.unit_diff ? `<div class="cq-df" style="color:${CMP_HI_D}">판매 단위 ${esc(r.our_unit || '확인 필요')}</div>` : diffHtml(d)}</td>`);
      const c5 = document.createElement('td');
      c5.className = 'cq-ac';
      c5.appendChild(addBtn((r.our_name || r.name) + ' ' + (r.our_spec || ''), () => cmpAdd(r.product_id, r.unit_diff ? null : r.qty)));   // 단위를 맞출 수 없는 줄은 수량 미정으로 담음
      tr.appendChild(c5);
      tbody.appendChild(tr);
    });
    miss.forEach(m => {
      const tr = document.createElement('tr');
      tr.className = 'is-miss';
      const c1 = document.createElement('td');
      c1.appendChild(nameCell(m.name, m.spec, true));
      if ((m.alts || []).length) c1.appendChild(altLink(m.alts.length, op => altModal(m, false, op)));
      tr.appendChild(c1);
      tr.insertAdjacentHTML('beforeend', `<td class="cq-qt">${esc(qtyText(m.qty, m.unit))}</td><td class="cq-pc">${esc(priceOr(m.theirs))}</td><td class="cq-pc cq-none">일치 상품 없음</td><td class="cq-ac"></td>`);
      tbody.appendChild(tr);
    });
    tb.appendChild(tbody);
    box.appendChild(tb);

    const t = ev.totals || {};
    if ((t.their || 0) > 0) {
      const gap = t.gap || 0;
      const label = ev.vat === 'in' ? '견적서 상품 금액(부가세 별도)' : miss.length ? '견적서 상품 금액 (일치 상품 기준)' : '견적서 상품 금액';
      const pct = Number(t.pct || 0).toFixed(1);
      const sec = document.createElement('section');
      sec.className = 'cq-sum';
      sec.setAttribute('aria-label', '금액 비교');
      sec.innerHTML = `<div class="cq-sum-row"><span>${esc(label)}</span><span class="cq-sum-v">${esc(won(t.their))}</span></div>`
        + `<div class="cq-sum-row is-our"><span>구매 상품 금액</span><span>${esc(won(t.our))}</span></div>`
        + `<div class="cq-sum-line"></div><div class="cq-sum-gap"><span>${gap < 0 ? '절감 금액' : gap > 0 ? '추가 금액' : '차액'}</span>`
        + `<div><div class="cq-gap-v" style="color:${gap === 0 ? CMP_HI : fgOf(gap)}">${esc(won(Math.abs(gap)))}</div>`
        + `<div class="cq-gap-s" style="color:${dfgOf(gap)}">${gap < 0 ? pct + '% 저렴' : gap > 0 ? pct + '% 높음' : '같음'}</div></div></div>`;
      box.appendChild(sec);
    }
    if (typeof renderConsultCta === 'function') renderConsultCta(box, { compact: true });   // 맨 아래 작은 안내 문구는 뺌(마스터님 12-10)
    if (CMP_REPORT_ON) box.appendChild(reportRow(ev));
    return box;
  }

  // ── 비교견적 오류 신고(마스터님 12-10 — 시안 1안): 결과 맨 아래 [오류 신고하기] → 아래 시트(품목 여러 개·다른 점·기타 글) → /api/chat/compare-report.php
  // 화면에서 숨김(마스터님 12-10 17시 — 기능 코드·접수 API·관리자 화면은 그대로 둠). 다시 보이게 하려면 true
  const CMP_REPORT_ON = false;
  const SVG_SIREN = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 18v-5a5 5 0 0 1 10 0v5"/><path d="M5 18h14v3H5z"/><path d="M12 2v2M4.5 5.5l1.4 1.4M19.5 5.5l-1.4 1.4M2 12h2M20 12h2"/><path d="M10 13a2 2 0 0 1 2-2"/></svg>';
  const RP_REASONS = [['read', '품목명·규격을 잘못 읽었어요'], ['num', '수량·단가를 잘못 읽었어요'], ['match', '다른 상품이 찾아졌어요'], ['etc', '기타']];
  const RP_MEMO_MAX = 200;
  function reportRow(ev) {
    const row = document.createElement('div');
    row.className = 'cq-rp-row';
    row.innerHTML = `<span>비교 결과가 견적서와 다른가요?</span><button type="button" class="cq-rp-link"><span>오류 신고하기</span>${SVG_SIREN}</button>`;
    row.querySelector('.cq-rp-link').addEventListener('click', e => reportSheet(ev, row, e.currentTarget));
    return row;
  }
  function reportSheet(ev, row, opener) {
    // 고를 품목: 표와 같은 순서·이름(같은 제품 줄은 찾은 상품 이름), 서버에는 어느 줄인지(kind·i)와 견적서 품명만 보냄
    const items = (ev.rows || []).map((r, i) => ({ kind: 'row', i, name: r.name, label: r.our_name || r.name, spec: r.our_spec || r.spec }))
      .concat((ev.miss || []).map((m, i) => ({ kind: 'miss', i, name: m.name, label: m.name, spec: m.spec })));
    const sel = new Set();
    let reason = '';
    const inner = document.createElement('div');
    inner.className = 'cq-rp';
    inner.appendChild(xBtn());
    inner.insertAdjacentHTML('beforeend', '<h2 class="cq-rp-title" id="cq-rp-title">오류 신고</h2>'
      + '<div class="cq-rp-q"><span class="cq-rp-qt" id="cq-rp-q1">어느 품목이 다른가요?</span><span class="cq-rp-qs">*복수 선택 가능</span></div>'
      + '<div class="cq-rp-list" role="group" aria-labelledby="cq-rp-q1"></div>'
      + '<div class="cq-rp-qt cq-rp-q2" id="cq-rp-q2">어떤 점이 다른가요?</div>'
      + '<div class="cq-rp-rs" role="radiogroup" aria-labelledby="cq-rp-q2"></div>'
      + `<textarea class="cq-rp-ta" maxlength="${RP_MEMO_MAX}" aria-label="기타 내용" placeholder="다른 점을 입력해 주세요. (${RP_MEMO_MAX}자 이내)" hidden></textarea>`
      + '<p class="cq-rp-err" role="alert" hidden></p>'
      + '<p class="cq-rp-note">고객님의 소중한 의견은 서비스 개선에 큰 힘이 됩니다.</p>'
      + '<div class="cq-btns"><button type="button" class="qc-btn qc-sec" data-a="no">취소</button><button type="button" class="qc-btn qc-pri" data-a="ok" disabled>신고하기</button></div>');
    const list = inner.querySelector('.cq-rp-list'), rs = inner.querySelector('.cq-rp-rs');
    const ta = inner.querySelector('.cq-rp-ta'), err = inner.querySelector('.cq-rp-err'), ok = inner.querySelector('[data-a="ok"]');
    const sync = () => { ok.disabled = !sel.size || !reason || (reason === 'etc' && !ta.value.trim()); };
    items.forEach((o, k) => {
      const b = document.createElement('button');
      b.type = 'button'; b.className = 'cq-rp-ck'; b.setAttribute('role', 'checkbox'); b.setAttribute('aria-checked', 'false');
      b.innerHTML = `<span class="cq-rp-box" aria-hidden="true"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>`
        + `<span class="cq-rp-it"><span class="cq-rp-nm">${esc(o.label)}</span><span class="cq-rp-sp">${esc(specX(o.spec))}</span></span>`;
      b.addEventListener('click', () => {
        const on = !sel.has(k);
        if (on) sel.add(k); else sel.delete(k);
        b.setAttribute('aria-checked', on ? 'true' : 'false');
        sync();
      });
      list.appendChild(b);
    });
    RP_REASONS.forEach(([code, label]) => {
      const b = document.createElement('button');
      b.type = 'button'; b.className = 'cq-rp-r'; b.setAttribute('role', 'radio'); b.setAttribute('aria-checked', 'false');
      b.innerHTML = `<span class="cq-rp-dot" aria-hidden="true"></span><span>${esc(label)}</span>`;
      b.addEventListener('click', () => {
        reason = code;
        rs.querySelectorAll('.cq-rp-r').forEach(x => x.setAttribute('aria-checked', x === b ? 'true' : 'false'));
        ta.hidden = code !== 'etc';
        if (code === 'etc') ta.focus();
        sync();
      });
      rs.appendChild(b);
    });
    ta.addEventListener('input', sync);
    inner.querySelector('[data-a="no"]').addEventListener('click', () => closeCmpModal());
    ok.addEventListener('click', async () => {
      ok.disabled = true;
      err.hidden = true;
      let d = null;
      try {
        const r = await fetch('/api/chat/compare-report.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ sid: state.sid, reason, memo: reason === 'etc' ? ta.value.trim().slice(0, RP_MEMO_MAX) : '',
            items: [...sel].sort((a, b) => a - b).map(k => ({ kind: items[k].kind, i: items[k].i, name: items[k].name })) }) });
        d = await r.json();
      } catch (e) { d = null; }
      if (!d || !d.ok) {
        err.textContent = (d && d.error) || '일시적인 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.';
        err.hidden = false;
        sync();
        return;
      }
      closeCmpModal();
      toast('오류 신고가 접수되었습니다.');   // 카드 대신 창 안 알림(기존 담기 알림과 같은 것, 마스터님 12-10)
      sync();
    });
    const dlg = openCmpModal(inner, opener, 'dialog');
    dlg.parentNode.classList.add('is-sheet');
    dlg.setAttribute('aria-labelledby', 'cq-rp-title');
  }

  // 부가세를 모를 때: 누르면 답이 대화에 들어가고 비교 표가 나온다
  function vatChips(row, ev) {
    const wrap = document.createElement('div');
    wrap.className = 'cq-chips';
    (ev.options || []).forEach(o => {
      const b = document.createElement('button');
      b.type = 'button'; b.className = 'qc-chip cq-chip'; b.textContent = o.label;
      b.addEventListener('click', () => {
        if (busy) return;
        request({ action: 'compare_vat', answer: o.answer }, o.label, '견적서를 분석하고 상품 가격을 비교하고 있어요', 70000, '');
      });
      wrap.appendChild(b);
    });
    row.querySelector('.qc-a-body').appendChild(wrap);
  }

  // [+]: 창 안 목록에 담기(견적서 수량) — 담았다는 알림은 띄우지 않고 견적 목록 숫자만 바뀜(11-30 결정)
  async function cmpAdd(pid, qty) {
    if (!pid) return;
    const d = await listChange({ action: 'cmp_add', product_id: pid, qty: qty == null ? 0 : qty }, '담지 못했어요. 다시 시도해 주세요.');
    if (d && d.login_required) guestModal();
  }

  // 창 안 가운데 창(대안·하중 확인·회원 전용) — 한 번에 하나
  let cmpModalEl = null, cmpModalOpener = null;
  function openCmpModal(inner, opener, role) {
    closeCmpModal(false);
    const wrap = document.createElement('div');
    wrap.className = 'cq-modal-wrap';
    const dlg = document.createElement('div');
    dlg.className = 'cq-modal';
    dlg.setAttribute('role', role || 'dialog');
    dlg.setAttribute('aria-modal', 'true');
    dlg.appendChild(inner);
    wrap.appendChild(dlg);
    wrap.addEventListener('click', e => { if (e.target === wrap) closeCmpModal(); });
    wrap.addEventListener('keydown', e => {
      if (e.key !== 'Tab') return;
      const els = Array.from(dlg.querySelectorAll('button, [tabindex="0"]')).filter(el => !el.disabled && el.offsetParent !== null);
      if (!els.length) return;
      const first = els[0], last = els[els.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    panel.appendChild(wrap);
    cmpModalEl = wrap;
    cmpModalOpener = opener || document.activeElement;
    const f = dlg.querySelector('[data-focus]') || dlg.querySelector('button');
    if (f) f.focus();
    return dlg;
  }
  let cmpBack = null;   // 대안 창 위에 하중 확인 창을 띄웠을 때 — 닫으면 대안 창으로 돌아감
  function closeCmpModal(restore) {
    if (!cmpModalEl) return;
    cmpModalEl.remove();
    cmpModalEl = null;
    if (cmpBack) {
      const b = cmpBack;
      cmpBack = null;
      b.el.hidden = false; cmpModalEl = b.el; cmpModalOpener = b.opener;
      const f = b.el.querySelector('.cq-x');
      if (f) f.focus();
      return;
    }
    if (restore !== false && cmpModalOpener && document.body.contains(cmpModalOpener)) cmpModalOpener.focus();
    cmpModalOpener = null;
  }
  function xBtn() {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'qc-ib cq-x'; b.setAttribute('aria-label', '닫기');
    b.innerHTML = SVG_X;
    b.addEventListener('click', () => closeCmpModal());
    return b;
  }

  // 비회원: 회원 전용 안내 창(닫기는 오른쪽 위 X) — 회원가입·로그인은 사이트 로그인 창(app/layout.php openAuthModal)
  function guestModal(opener) {
    const inner = document.createElement('div');
    inner.className = 'cq-guest';
    inner.innerHTML = '<p class="cq-guest-msg" id="cq-guest-msg">회원 전용 기능입니다.<br>회원가입이나 로그인을 해주세요.</p><div class="cq-btns"><button type="button" class="qc-btn qc-sec" data-a="signup">회원가입</button><button type="button" class="qc-btn qc-pri" data-a="login">로그인</button></div>';
    inner.prepend(xBtn());
    inner.querySelectorAll('[data-a]').forEach(b => b.addEventListener('click', () => {
      closeCmpModal(false);
      if (typeof window.openAuthModal === 'function') window.openAuthModal(b.dataset.a === 'signup' ? 'register' : 'login');
      else location.href = '/login.php';
    }));
    const dlg = openCmpModal(inner, opener, 'alertdialog');
    dlg.setAttribute('aria-labelledby', 'cq-guest-msg');
  }

  // 하중 등급이 낮은 대안: 같은 문구 + '견적 목록에 담으시겠습니까?' [취소]/[담기]
  function warnModal(tip, onOk) {
    const inner = document.createElement('div');
    inner.className = 'cq-warn';
    inner.innerHTML = `<p class="cq-warn-msg" id="cq-warn-msg">${esc(tip)}</p><p class="cq-warn-q">견적 목록에 담으시겠습니까?</p><div class="cq-btns"><button type="button" class="qc-btn qc-sec" data-a="no">취소</button><button type="button" class="qc-btn qc-pri" data-a="ok">담기</button></div>`;
    const back = cmpModalEl ? { el: cmpModalEl, opener: cmpModalOpener } : null;
    if (back) { cmpModalEl.hidden = true; cmpModalEl = null; }
    inner.querySelector('[data-a="no"]').addEventListener('click', () => closeCmpModal());
    inner.querySelector('[data-a="ok"]').addEventListener('click', () => { closeCmpModal(); onOk(); });
    const dlg = openCmpModal(inner, back ? null : document.activeElement, 'alertdialog');
    cmpBack = back;
    dlg.setAttribute('aria-labelledby', 'cq-warn-msg');
  }

  // 대안 상품 창: 견적서 상품(규격·수량 / 견적서 단가) → 구매 가능 상품 목록(왜 대안인지, 견적서 단가와 차이, [+])
  function altModal(r, matched, opener) {
    const q0 = r.quote_orig || r;   // 견적서에 적힌 단위·수량·단가(판매 단위를 맞춘 줄은 quote_orig)
    const inner = document.createElement('div');
    inner.className = 'cq-altbox';
    inner.appendChild(xBtn());
    inner.insertAdjacentHTML('beforeend', '<h2 class="cq-alt-title" id="cq-alt-title">대안 상품</h2>'
      + `<div class="cq-cur"><div class="cq-cur-label">견적서 상품</div><div class="cq-cur-name" title="${esc(r.name)}">${esc(r.name)}</div>`
      + `<div class="cq-cur-row"><div class="cq-cur-meta"><div>${esc(specX(r.spec))}</div><div>수량 ${esc(qtyText(q0.qty, q0.unit))}</div></div>`
      + `<div class="cq-cur-price"><div class="cq-cur-label">견적서 단가</div><div class="cq-cur-won">${esc(priceOr(q0.theirs))}</div></div></div></div>`
      + '<div class="cq-mg cq-mg-head"><span>구매 가능 상품</span><span>구매 단가</span><span></span></div>');
    const mineConv = matched && r.quote_orig ? { unit: r.unit, theirs: r.theirs, qty: r.qty } : null;   // 판매 단위를 맞춘 줄(안내 문장은 보이지 않음 — 12-11)
    const list = document.createElement('div');
    const altRow = (a) => {
      const row = document.createElement('div');
      row.className = 'cq-mg cq-mr';
      const base = a.conv ? a.conv.theirs : q0.theirs;   // 이 상품의 판매 단위에 맞춘 견적서 단가
      const qty = a.conv ? a.conv.qty : q0.qty;
      const d = base == null || a.cmp === false || (a.same_product && r.unit_diff) ? null : a.price - base;
      const why = a.kind === 'same' && a.same_product ? '동일 상품' : (CMP_WHY[a.kind] || '');
      const low = a.kind === 'grade' || a.kind === 'thin';
      const left = document.createElement('div');
      left.style.minWidth = '0';
      left.appendChild(nameCell(a.name, a.spec, false));
      // 얇은 블록 안내(두께 차이·용도 표기)는 줄 아래가 아니라 ⓘ 말풍선 안에(12-11 마스터님 — 줄 높이)
      const notes = ((a.thin && a.thin.notes) || []).join(' ');   // 두께 차이·용도 표기는 한 문단으로 이어서(12-11)
      const tipLines = (notes ? [notes] : []).concat(a.tip ? [a.tip] : []);
      left.insertAdjacentHTML('beforeend', `<div class="cq-why${low ? ' is-low' : ''}">${esc(why)}${tipLines.length ? `<button type="button" class="cq-tip" aria-label="안내: ${esc(tipLines.join(' '))}">${SVG_TIP}<span class="cq-bub" role="tooltip">${tipLines.map(t => `<span class="cq-bub-line">${esc(t)}</span>`).join('')}</span></button>` : ''}</div>`);
      row.appendChild(left);
      row.insertAdjacentHTML('beforeend', `<div class="cq-mp"><div style="font-size:13px;font-weight:700;color:${fgOf(d)}">${esc(won(a.price))}</div>${diffHtml(d)}</div>`);
      row.appendChild(addBtn(a.name + ' ' + (a.spec || ''), () => a.kind === 'thin' ? cmpAdd(a.product_id, qty)   // 얇은 블록은 바로 담기(12-11 마스터님)
        : a.tip ? warnModal(a.tip, () => cmpAdd(a.product_id, qty)) : cmpAdd(a.product_id, qty)));
      list.appendChild(row);
    };
    if (matched) altRow({ product_id: r.product_id, name: r.our_name, spec: r.our_spec, price: r.ours, kind: 'same', same_product: true, tip: '',
      conv: mineConv });
    (r.alts || []).forEach(altRow);
    inner.appendChild(list);
    const dlg = openCmpModal(inner, opener, 'dialog');
    dlg.classList.add('is-alt');
    dlg.setAttribute('aria-labelledby', 'cq-alt-title');
  }

  // ── 끌어서 옮기기(12-09 마스터님 — 우측 하단이 불편한 분을 위해) ──────────
  // 상담 버튼·창 머리 빈 곳을 끌면 그 자리로(이 기기 localStorage 에 기억, 화면 밖으로는 못 나감). 모바일(640px 이하) 창은 화면 전체라 버튼만.
  // 버튼을 옮기면 창은 버튼과 가까운 모서리에 맞춰 열림. 창 머리 [처음 위치](12-10 마스터님 — 시안 1안, 항상 보임)로 버튼·창 모두 오른쪽 아래로
  const POS_KEY = 'tomok.quickChat.pos';
  const isMobile = () => window.matchMedia('(max-width: 640px)').matches;
  let pos = {};
  try { pos = JSON.parse(localStorage.getItem(POS_KEY) || '{}') || {}; } catch (e) {}
  let fabDragged = false;
  function savePos() {
    try { localStorage.setItem(POS_KEY, JSON.stringify(pos)); } catch (e) {}
  }
  function place(el, p) {
    if (!p) { el.style.left = el.style.top = el.style.right = el.style.bottom = ''; return; }
    const x = Math.min(Math.max(0, p.x), Math.max(0, window.innerWidth - el.offsetWidth));
    const y = Math.min(Math.max(0, p.y), Math.max(0, window.innerHeight - el.offsetHeight));
    el.style.left = Math.round(x) + 'px'; el.style.top = Math.round(y) + 'px'; el.style.right = 'auto'; el.style.bottom = 'auto';
  }
  function panelFromFab(f) {
    const w = panel.offsetWidth, h = panel.offsetHeight;
    return { x: f.x + f.w / 2 < window.innerWidth / 2 ? f.x : f.x + f.w - w, y: f.y + f.h / 2 < window.innerHeight / 2 ? f.y : f.y + f.h - h };
  }
  // 창 크기(12-15 마스터님): 가장자리·모서리 8곳을 끌어 너비·높이를 바꾸고 이 기기에 기억. 모바일(640px 이하)은 제공 안 함(전체 화면)
  const SIZE_MIN_W = 360, SIZE_MIN_H = 480;   // 최소 크기. 최대 = 화면 크기(화면 밖으로는 못 늘림)
  function sizeMax() { return { w: window.innerWidth, h: window.innerHeight }; }
  function applySize() {
    if (isMobile() || !pos.size) { panel.style.width = panel.style.height = ''; return; }
    const m = sizeMax();
    panel.style.width = Math.round(Math.max(Math.min(SIZE_MIN_W, m.w), Math.min(pos.size.w, m.w))) + 'px';
    panel.style.height = Math.round(Math.max(Math.min(SIZE_MIN_H, m.h), Math.min(pos.size.h, m.h))) + 'px';
  }
  function layout() {
    if (panel.hidden) { place(fab, pos.fab || null); return; }
    applySize();
    place(panel, isMobile() ? null : (pos.panel || (pos.fab ? panelFromFab(pos.fab) : null)));
  }
  ['n', 'e', 's', 'w', 'ne', 'nw', 'se', 'sw'].forEach(dir => {
    const h = document.createElement('div');
    h.className = 'qc-rs qc-rs-' + dir;
    h.setAttribute('aria-hidden', 'true');
    let st = null;
    const move = e => {
      if (!st || e.pointerId !== st.id) return;
      e.preventDefault();
      const dx = e.clientX - st.sx, dy = e.clientY - st.sy;
      let { left, top, width, height } = st.r;
      if (dir.includes('e')) width = Math.min(Math.max(SIZE_MIN_W, width + dx), window.innerWidth - left);
      if (dir.includes('s')) height = Math.min(Math.max(SIZE_MIN_H, height + dy), window.innerHeight - top);
      if (dir.includes('w')) { const w = Math.min(Math.max(SIZE_MIN_W, width - dx), left + width); left = left + width - w; width = w; }
      if (dir.includes('n')) { const hh = Math.min(Math.max(SIZE_MIN_H, height - dy), top + height); top = top + height - hh; height = hh; }
      panel.style.width = Math.round(width) + 'px'; panel.style.height = Math.round(height) + 'px';
      panel.style.left = Math.round(left) + 'px'; panel.style.top = Math.round(top) + 'px'; panel.style.right = 'auto'; panel.style.bottom = 'auto';
    };
    const end = e => {
      if (!st || e.pointerId !== st.id) return;
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', end);
      window.removeEventListener('pointercancel', end);
      panel.classList.remove('is-resize');
      const r = panel.getBoundingClientRect();
      pos.size = { w: Math.round(r.width), h: Math.round(r.height) };
      pos.panel = { x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) };
      savePos();
      st = null;
    };
    h.addEventListener('pointerdown', e => {
      if (st || e.button !== 0 || isMobile()) return;
      e.preventDefault();
      const r = panel.getBoundingClientRect();
      st = { id: e.pointerId, sx: e.clientX, sy: e.clientY, r: { left: r.left, top: r.top, width: r.width, height: r.height } };
      panel.classList.add('is-resize');
      window.addEventListener('pointermove', move);
      window.addEventListener('pointerup', end);
      window.addEventListener('pointercancel', end);
    });
    panel.appendChild(h);
  });
  function draggable(handle, el, key) {
    let st = null;
    const move = e => {
      if (!st || e.pointerId !== st.id) return;
      const dx = e.clientX - st.sx, dy = e.clientY - st.sy;
      if (!st.moved) {
        if (Math.abs(dx) + Math.abs(dy) < 6) return;   // 조금 흔들린 누르기는 그냥 누르기
        st.moved = true;
        el.classList.add('is-drag');
      }
      e.preventDefault();
      place(el, { x: st.x + dx, y: st.y + dy });
    };
    const end = e => {
      if (!st || e.pointerId !== st.id) return;
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', end);
      window.removeEventListener('pointercancel', end);
      if (st.moved) {
        el.classList.remove('is-drag');
        const r = el.getBoundingClientRect();
        pos[key] = { x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) };
        if (key === 'fab') delete pos.panel;
        savePos();
        fabDragged = el === fab;
      }
      st = null;
    };
    handle.addEventListener('pointerdown', e => {
      fabDragged = false;
      if (st || e.button !== 0 || (el === panel && (isMobile() || e.target.closest('button')))) return;
      const r = el.getBoundingClientRect();
      st = { id: e.pointerId, sx: e.clientX, sy: e.clientY, x: r.left, y: r.top, moved: false };
      window.addEventListener('pointermove', move);
      window.addEventListener('pointerup', end);
      window.addEventListener('pointercancel', end);
    });
  }
  draggable(fab, fab, 'fab');
  draggable(panel.querySelector('.qc-head'), panel, 'panel');
  window.addEventListener('resize', layout);
  $('qc-home').addEventListener('click', () => { pos = {}; savePos(); layout(); toast('처음 위치와 크기로 되돌렸어요'); });   // 창 크기도 처음대로(12-15)

  // ── 이벤트 연결 ────────────────────────────────────
  fab.addEventListener('click', () => { if (fabDragged) { fabDragged = false; return; } setOpen(true); });
  $('qc-close').addEventListener('click', () => setOpen(false));
  $('qc-new').addEventListener('click', newChat);
  $('qc-help-btn').addEventListener('click', e => openSheet('help', e.currentTarget));
  $('qc-back').addEventListener('click', () => setTab('chat'));
  reqBtn.addEventListener('click', toEstimate);
  tabChat.addEventListener('click', () => setTab('chat'));
  tabList.addEventListener('click', () => setTab('list'));
  [tabChat, tabList].forEach(t => t.addEventListener('keydown', e => {
    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { e.preventDefault(); setTab(state.tab === 'list' ? 'chat' : 'list'); (state.tab === 'list' ? tabList : tabChat).focus(); }
  }));
  panel.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (cmpModalEl) closeCmpModal(); else if (!sheet.hidden) closeSheet(); else setOpen(false);
  });
  input.addEventListener('input', () => { grow(); syncSend(); });
  input.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(input.value); }
  });
  form.addEventListener('submit', e => { e.preventDefault(); ask(input.value); });

  syncBadge();
  layout();
  if (state.open) setOpen(true);
})();
