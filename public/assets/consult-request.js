/**
 * 상담원 연결 유도 — 카카오톡 채널 1:1 상담 (AI 상담 /chat.php · 우측 하단 AI 빠른 상담 공통)
 * 시안: '상담원 연결 유도 (추천 시점)'·'AI 상담 미등록 답변(After)'·'AI 빠른 상담 미등록 답변(After)' 아트보드
 * 로드: chat_renderer.php·layout.php(render_quick_chat) — 로그인한 계정에만 이 파일을 넣는다(비회원만 안 보임, app/auth.php consult_cta_visible — 2026-11-30)
 * 호출: chat-ai.js — 상품 추천표 아래, 답에 '카카오톡 채널 1:1 상담' 안내가 있으면 그 답 아래 / quick-chat.js — 그 안내가 있는 답 아래(작게)
 * 버튼: 상담 시간(평일 09:00~18:00, 한국 시간)이면 카카오톡 채널 1:1 채팅을 새 창으로, 아니면 화면 가운데 안내 창
 */
const KAKAO_CHANNEL_CHAT_URL = 'https://pf.kakao.com/_uxexmvX/chat';   // 채널 홈 https://pf.kakao.com/_uxexmvX (사용자 제공 2026-11-30)
const CONSULT_HOURS_TEXT = '상담 가능 시간 평일 09:00 ~ 18:00';
const CONSULT_KAKAO_SVG = '<svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12 3.5c-5 0-9 3.1-9 7 0 2.5 1.7 4.7 4.2 5.9l-.9 3.4c-.1.3.3.6.6.4l4-2.6c.4 0 .7.1 1.1.1 5 0 9-3.1 9-7s-4-7.2-9-7.2z"></path></svg>';

/** 답 글에 카카오톡 채널 1:1 상담 안내가 들어 있는지('하단의 카카오톡 채널 1:1 상담을 통해 문의해 주시면 안내 도와드립니다' 등) */
function consultCtaNeeded(text) {
  return /카카오톡\s*채널\s*1:1\s*상담/.test(String(text || ''));
}

/**
 * 공휴일(관공서 공휴일·대체공휴일·선거일) — 이날은 상담 시간 외로 본다(사용자 요청 2026-11-30).
 * 2026: 「관공서의 공휴일에 관한 규정」(2026 개정 — 노동절·제헌절 포함) 기준, 2027: 우주항공청 월력요항 기준.
 * 해마다 연말에 다음 해 날짜를 더하고, 임시공휴일이 정해지면 그날도 더한다.
 */
const CONSULT_HOLIDAYS = new Set([
  // 2026
  '2026-01-01', '2026-02-16', '2026-02-17', '2026-02-18', '2026-03-01', '2026-03-02',
  '2026-05-01', '2026-05-05', '2026-05-24', '2026-05-25', '2026-06-03', '2026-06-06',
  '2026-07-17', '2026-08-15', '2026-08-17', '2026-09-24', '2026-09-25', '2026-09-26',
  '2026-10-03', '2026-10-05', '2026-10-09', '2026-12-25',
  // 2027
  '2027-01-01', '2027-02-06', '2027-02-07', '2027-02-08', '2027-02-09', '2027-03-01',
  '2027-05-01', '2027-05-03', '2027-05-05', '2027-05-13', '2027-06-06', '2027-07-17',
  '2027-07-19', '2027-08-15', '2027-08-16', '2027-09-14', '2027-09-15', '2027-09-16',
  '2027-10-03', '2027-10-04', '2027-10-09', '2027-10-11', '2027-12-25', '2027-12-27',
]);

/** 한국 시간 평일(공휴일 제외) 09:00~18:00 인지 */
function consultInHours(now) {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Seoul', year: 'numeric', month: '2-digit', day: '2-digit', weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
    .formatToParts(now || new Date());
  const get = t => (parts.find(p => p.type === t) || {}).value || '';
  const day = get('weekday');
  const ymd = get('year') + '-' + get('month') + '-' + get('day');
  const min = parseInt(get('hour'), 10) * 60 + parseInt(get('minute'), 10);
  return !['Sat', 'Sun'].includes(day) && !CONSULT_HOLIDAYS.has(ymd) && min >= 9 * 60 && min < 18 * 60;
}

function consultOpenKakao() {
  window.open(KAKAO_CHANNEL_CHAT_URL, '_blank', 'noopener');
}

let consultOffEl = null;
let consultOffOpener = null;
function consultOffClose() {
  if (!consultOffEl || consultOffEl.hidden) return;
  consultOffEl.hidden = true;
  if (consultOffOpener && consultOffOpener.focus) consultOffOpener.focus();
}
/** 상담 시간 외 안내 — 화면 가운데 모달 */
function consultOffOpen(opener) {
  if (!consultOffEl) {
    consultOffEl = document.createElement('div');
    consultOffEl.className = 'consult-off-wrap';
    consultOffEl.hidden = true;
    consultOffEl.innerHTML = `
      <div class="consult-off" role="dialog" aria-modal="true" aria-labelledby="consult-off-title">
        <button type="button" class="consult-off-x" aria-label="닫기">×</button>
        <h2 class="consult-off-title" id="consult-off-title">지금은 상담 시간이 아니에요</h2>
        <p class="consult-off-desc">카카오톡으로 메시지를 남겨 주시면<br>다음 영업일에 상담원이 순서대로 답변드립니다.</p>
        <p class="consult-off-hours">${CONSULT_HOURS_TEXT}</p>
        <div class="consult-off-btns">
          <button type="button" class="consult-off-close">닫기</button>
          <button type="button" class="consult-off-go">${CONSULT_KAKAO_SVG}<span>메시지 남기러 가기</span></button>
        </div>
      </div>`;
    consultOffEl.addEventListener('click', e => { if (e.target === consultOffEl) consultOffClose(); });
    consultOffEl.querySelector('.consult-off-x').addEventListener('click', consultOffClose);
    consultOffEl.querySelector('.consult-off-close').addEventListener('click', consultOffClose);
    consultOffEl.querySelector('.consult-off-go').addEventListener('click', () => { consultOpenKakao(); consultOffClose(); });
    document.addEventListener('keydown', e => {
      if (consultOffEl.hidden) return;
      if (e.key === 'Escape') { e.stopPropagation(); consultOffClose(); return; }
      if (e.key === 'Tab') {   // 안내 창 안에서만 포커스 이동
        const f = [...consultOffEl.querySelectorAll('button')];
        const i = f.indexOf(document.activeElement);
        if (e.shiftKey && i <= 0) { e.preventDefault(); f[f.length - 1].focus(); }
        else if (!e.shiftKey && i === f.length - 1) { e.preventDefault(); f[0].focus(); }
      }
    }, true);
    document.body.appendChild(consultOffEl);
  }
  consultOffOpener = opener || document.activeElement;
  consultOffEl.hidden = false;
  consultOffEl.querySelector('.consult-off-go').focus();
}

/** 카카오톡 채널 1:1 상담 안내 블록. opts.compact = 빠른 상담 창용(작게) */
function renderConsultCta(container, opts) {
  if (!container) return null;
  const sec = document.createElement('section');
  sec.className = 'consult-cta' + (opts && opts.compact ? ' is-compact' : '');
  sec.setAttribute('aria-label', '상담원 연결');
  // 빠른 상담 창(compact)은 창이 작아 버튼·상담 가능 시간만(마스터님 12-10) — 제목·설명·테두리 없음
  sec.innerHTML = opts && opts.compact ? `
    <button type="button" class="consult-cta-btn">${CONSULT_KAKAO_SVG}<span>카카오톡 채널 1:1 상담하기</span></button>
    <p class="consult-cta-hours">${CONSULT_HOURS_TEXT}</p>` : `
    <div class="consult-cta-head">
      <svg width="${opts && opts.compact ? 16 : 18}" height="${opts && opts.compact ? 16 : 18}" viewBox="0 0 24 24" fill="none" stroke="#004EA1" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 13a8 8 0 0 1 16 0"></path><rect x="3" y="13" width="4" height="6" rx="1.5"></rect><rect x="17" y="13" width="4" height="6" rx="1.5"></rect><path d="M19 19c0 1.5-2 2.5-5 2.5"></path></svg>
      <span class="consult-cta-title">어떤 제품이 맞는지 확신이 서지 않으세요?</span>
    </div>
    <p class="consult-cta-desc">카카오톡 채널을 통해 문의를 남겨 주시면 담당자가 1:1로 상담을 도와드립니다.</p>
    <button type="button" class="consult-cta-btn">${CONSULT_KAKAO_SVG}<span>카카오톡 채널 1:1 상담하기</span></button>
    <p class="consult-cta-hours">${CONSULT_HOURS_TEXT}</p>`;
  sec.querySelector('.consult-cta-btn').addEventListener('click', e => {
    if (consultInHours()) consultOpenKakao(); else consultOffOpen(e.currentTarget);
  });
  container.appendChild(sec);
  return sec;
}
