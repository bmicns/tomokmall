// mypage.js — 마이페이지 전체 인터랙션
// MP_ORDERS, MP_INIT 는 mypage.php 인라인 <script>로 주입됨

// 왼쪽 세로 메뉴(마이페이지 2안, 2026-11-30): 버튼 data-tab 으로 화면 전환, 주소 ?tab= 도 바꿔 새로고침해도 그 화면
function switchTab(tab) {
    var panel = document.getElementById('tab-'+tab);
    if (!panel) return;
    document.querySelectorAll('.mp-tab-content').forEach(function(el){ el.style.display='none'; });
    panel.style.display='';
    document.querySelectorAll('.mp-tab').forEach(function(b){
        var on = b.getAttribute('data-tab') === tab;
        b.classList.toggle('active', on);
        if (on) b.setAttribute('aria-current','page'); else b.removeAttribute('aria-current');
    });
    try { var u = new URL(location.href); u.searchParams.set('tab', tab); history.replaceState(null, '', u); } catch (e) {}
    showActiveMenu();
    if (tab==='favorites') loadFavorites();
    if (tab==='sites') loadSites();
}

// 좁은 화면(메뉴가 가로 줄)에서 고른 메뉴가 화면 밖이면 보이게 — 가로로만 민다
function showActiveMenu() {
    var a = document.querySelector('.mp-side-btn.active');
    var list = a && a.parentElement;
    if (!list || list.scrollWidth <= list.clientWidth) return;
    var l = a.offsetLeft - list.offsetLeft, r = l + a.offsetWidth;
    if (l < list.scrollLeft) list.scrollLeft = l;
    else if (r > list.scrollLeft + list.clientWidth) list.scrollLeft = r - list.clientWidth;
}
showActiveMenu();

// ── 프로필 ────────────────────────────────────────────────
(async function() {
    try {
        const r = await fetch('/api/mypage/profile.php');
        const d = await r.json();
        if (d.ok && d.profile) {
            document.getElementById('p-phone').value        = d.profile.phone || '';
            document.getElementById('p-zip').value          = d.profile.address_zip || '';
            document.getElementById('p-addr').value         = d.profile.address || '';
            document.getElementById('p-addr-detail').value  = d.profile.address_detail || '';
        }
    } catch {}
})();

async function saveProfile() {
    const name       = document.getElementById('p-name').value.trim();
    const co         = document.getElementById('p-company').value.trim();
    const phone      = document.getElementById('p-phone').value.trim();
    const zip        = document.getElementById('p-zip').value.trim();
    const addr       = document.getElementById('p-addr').value.trim();
    const addrDetail = document.getElementById('p-addr-detail').value.trim();
    const msg  = document.getElementById('info-msg');
    const btn  = document.getElementById('info-btn');
    if (!name) { showMsg(msg,'err','이름을 입력해주세요.'); return; }
    btn.disabled=true; btn.textContent='저장 중...'; msg.style.display='none';
    try {
        const r = await fetch('/api/mypage/profile.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({name,company_name:co,phone,address_zip:zip,address:addr,address_detail:addrDetail})});
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (d && d.ok) showMsg(msg,'ok','저장되었습니다.');
        else showMsg(msg,'err',(d && d.error)||'저장에 실패했습니다.');
    } catch { showMsg(msg,'err','네트워크 오류가 발생했습니다.'); }
    btn.disabled=false; btn.textContent='저장하기';
}

async function changePw() {
    const cur = document.getElementById('p-cur-pw').value;
    const np  = document.getElementById('p-new-pw').value;
    const np2 = document.getElementById('p-new-pw2').value;
    const msg = document.getElementById('pw-msg');
    const btn = document.getElementById('pw-btn');
    if (!cur||!np) { showMsg(msg,'err','현재/새 비밀번호를 모두 입력해주세요.'); return; }
    if (np.length<8) { showMsg(msg,'err','새 비밀번호는 8자 이상이어야 합니다.'); return; }
    if (np!==np2) { showMsg(msg,'err','새 비밀번호가 일치하지 않습니다.'); return; }
    btn.disabled=true; btn.textContent='변경 중...'; msg.style.display='none';
    const name       = document.getElementById('p-name').value.trim();
    const co         = document.getElementById('p-company').value.trim();
    const phone      = document.getElementById('p-phone').value.trim();
    const zip        = document.getElementById('p-zip').value.trim();
    const addr       = document.getElementById('p-addr').value.trim();
    const addrDetail = document.getElementById('p-addr-detail').value.trim();
    try {
        const r = await fetch('/api/mypage/profile.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({name,company_name:co,phone,address_zip:zip,address:addr,address_detail:addrDetail,current_password:cur,new_password:np})});
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (d && d.ok) { showMsg(msg,'ok','비밀번호가 변경되었습니다.'); ['p-cur-pw','p-new-pw','p-new-pw2'].forEach(function(id){document.getElementById(id).value='';}); }
        else showMsg(msg,'err',(d && d.error)||'변경에 실패했습니다.');
    } catch { showMsg(msg,'err','네트워크 오류가 발생했습니다.'); }
    btn.disabled=false; btn.textContent='비밀번호 변경';
}

// ── 회원 탈퇴(A안 — /api/mypage/withdraw.php, 화면 = 마이페이지 2안) ─────────────────
// 비밀번호와 동의 체크가 다 되면 [탈퇴하기]가 빨간색(그 전에는 회색 — 눌러도 안내만)
function withdrawReady() {
    var pw = document.getElementById('wd-pw'), ag = document.getElementById('wd-agree');
    return !!(pw && ag && pw.value !== '' && ag.checked);
}
function syncWithdrawBtn() {
    var btn = document.getElementById('wd-btn');
    if (!btn) return;
    var ok = withdrawReady();
    btn.classList.toggle('is-off', !ok);
    btn.setAttribute('aria-disabled', ok ? 'false' : 'true');
}
// 탈퇴 사유 '기타'(PRIVACY_WITHDRAW_REASON_ETC = 7)를 고를 때만 남기실 말씀 칸(11-30)
function syncWithdrawMemo() {
    var box = document.getElementById('wd-memo-box'), memo = document.getElementById('wd-memo');
    if (!box || !memo) return;
    var rEl = document.querySelector('input[name="wd-reason"]:checked');
    box.hidden = !(rEl && rEl.value === '7');
    var len = document.getElementById('wd-memo-len'); if (len) len.textContent = String(memo.value.length);
}
async function withdrawAccount() {
    const pw  = document.getElementById('wd-pw').value;
    const agree = document.getElementById('wd-agree').checked;
    const rEl = document.querySelector('input[name="wd-reason"]:checked');
    const reason = rEl ? parseInt(rEl.value, 10) : null;
    const memo = reason === 7 ? document.getElementById('wd-memo').value.trim() : '';
    const msg = document.getElementById('wd-msg');
    const btn = document.getElementById('wd-btn');
    if (btn.disabled) return;
    if (!pw) { showMsg(msg,'err','비밀번호를 입력해 주세요.'); document.getElementById('wd-pw').focus(); return; }
    if (!agree) { showMsg(msg,'err','안내 사항을 확인하고 탈퇴 동의에 체크해 주세요.'); return; }
    btn.disabled=true; btn.textContent='처리 중...'; msg.style.display='none';
    try {
        const r = await fetch('/api/mypage/withdraw.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({password:pw,agree:true,reason:reason,memo:memo})});
        const d = await r.json().catch(() => null);
        if (d && d.ok) {
            // 세션이 끝났으므로 메뉴는 숨기고 완료 화면만
            document.getElementById('wd-form').hidden = true;
            var side = document.querySelector('.mp-side'); if (side) side.hidden = true;
            var done = document.getElementById('wd-done'); done.hidden = false;
            var home = done.querySelector('a'); if (home) home.focus();
            return;
        }
        showMsg(msg,'err',(d && d.error)||'탈퇴하지 못했습니다.');
    } catch { showMsg(msg,'err','네트워크 오류가 발생했습니다.'); }
    btn.disabled=false; btn.textContent='탈퇴하기';
}

// ── 자주찾는 품목 ─────────────────────────────────────────
var favsLoaded = false;
async function loadFavorites() {
    if (favsLoaded) return;
    favsLoaded = true;
    const wrap = document.getElementById('fav-list-wrap');
    if (!wrap) return;
    try {
        const r = await fetch('/api/estimate/favorites.php');
        const d = await r.json();
        if (!d.ok || !d.favorites.length) { setFavTotal(0); wrap.innerHTML='<div class="mp-empty">등록된 자주찾는 품목이 없습니다.</div>'; return; }
        setFavTotal(d.favorites.length);
        wrap.innerHTML = '<div class="fav-list">' + d.favorites.map(function(f){
            var url = '/product.php?id='+f.product_id;
            var vendors = f.vendors || [];
            var vendor = vendors.length ? esc(vendors[0]) + (vendors.length > 1 ? ' <span class="fav-more">외 '+(vendors.length-1)+'</span>' : '') : '-';
            var thumb = f.image_url
                ? '<img src="'+escAttr(f.image_url)+'" alt="" loading="lazy">'
                : '<span class="fav-noimg">'+esc(String(f.name||'').slice(0,2))+'</span>';
            return '<div class="fav-card" id="fav-'+f.id+'">'
                +'<button type="button" class="fav-del" onclick="delFav('+f.product_id+','+f.id+')" title="삭제" aria-label="'+escAttr(f.name)+' 관심상품 삭제">'
                +'<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><line x1="6" y1="6" x2="18" y2="18"/><line x1="18" y1="6" x2="6" y2="18"/></svg></button>'
                +'<div class="fav-thumb">'+thumb+'</div>'
                +'<div class="fav-name">'+esc(f.name)+'</div>'
                +'<div class="fav-cell fav-vendor"><span class="fav-val">'+vendor+'</span><span class="fav-lbl">업체</span></div>'
                +'<div class="fav-cell fav-size"><span class="fav-val">'+(f.size?esc(f.size):'-')+'</span><span class="fav-lbl">규격</span></div>'
                +'<div class="fav-cell fav-price"><span class="fav-val">'+(f.price_b2b>0?f.price_b2b.toLocaleString()+'원':'문의')+'</span><span class="fav-lbl">판매가</span></div>'
                +'<a class="fav-view" href="'+url+'">상품보기</a>'
                +'</div>';
        }).join('') + '</div>';
    } catch { wrap.innerHTML='<div class="mp-empty">불러오기에 실패했습니다.</div>'; }
}

function setFavTotal(n) {
    var el = document.getElementById('fav-total');
    if (el) el.textContent = n;
}

async function delFav(pid, fid) {
    try {
        const r = await fetch('/api/estimate/favorites.php',{method:'DELETE',headers:{'Content-Type':'application/json'},body:JSON.stringify({product_id:pid})});
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (!d || !d.ok) { alert((d && d.error) || '삭제에 실패했습니다.'); return; }
        const el = document.getElementById('fav-'+fid);
        if (el) el.remove();
        const left = document.querySelectorAll('#fav-list-wrap .fav-card').length;
        setFavTotal(left);
        if (!left) document.getElementById('fav-list-wrap').innerHTML='<div class="mp-empty">등록된 자주찾는 품목이 없습니다.</div>';
    } catch {}
}

// ── 현장관리 ──────────────────────────────────────────────
var sitesLoaded = false;
var currentSiteId = null;

async function loadSites() {
    if (sitesLoaded) return;
    sitesLoaded = true;
    const wrap = document.getElementById('site-list-wrap');
    try {
        const r = await fetch('/api/sites/index.php');
        const d = await r.json();
        if (!d.ok) { wrap.innerHTML = '<div class="mp-empty">불러오기에 실패했습니다.</div>'; return; }
        renderSiteList(d.sites);
    } catch { wrap.innerHTML = '<div class="mp-empty">네트워크 오류가 발생했습니다.</div>'; }
}

function renderSiteList(sites) {
    const wrap = document.getElementById('site-list-wrap');
    if (!sites.length) { wrap.innerHTML = '<div class="mp-empty">등록된 현장이 없습니다.</div>'; return; }
    wrap.innerHTML = '<div class="site-list">' + sites.map(function(s) {
        return '<div class="site-card">'
            + '<div class="site-card-info">'
            + '<div class="site-card-name">' + esc(s.name) + '</div>'
            + (s.address ? '<div class="site-card-addr">' + esc(s.address) + '</div>' : '')
            + '<div class="site-card-stat">견적 ' + s.order_count + '건'
            + (s.total_amount > 0 ? ' · ' + Number(s.total_amount).toLocaleString() + '원' : '') + '</div>'
            + '</div>'
            + '<div class="site-card-actions">'
            + '<button class="site-card-btn" onclick="openSiteDetail(' + s.id + ',\'' + esc(s.name) + '\')">상세</button>'
            + '<button class="site-card-btn" onclick="openSiteForm(' + s.id + ',\'' + esc(s.name) + '\',\'' + esc(s.address||'') + '\',\'' + esc(s.memo||'') + '\')">수정</button>'
            + '<button class="site-card-btn danger" onclick="deleteSite(' + s.id + ')">삭제</button>'
            + '</div>'
            + '</div>';
    }).join('') + '</div>';
}

function openSiteForm(id, name, address, memo) {
    document.getElementById('sf-id').value      = id || '';
    document.getElementById('sf-name').value    = name || '';
    document.getElementById('sf-address').value = address || '';
    document.getElementById('sf-memo').value    = memo || '';
    document.getElementById('sf-msg').style.display = 'none';
    document.getElementById('site-form-title').textContent = id ? '현장 수정' : '현장 추가';
    document.getElementById('sf-btn').textContent = id ? '수정' : '저장';
    document.getElementById('site-form-wrap').style.display = '';
}

function closeSiteForm() {
    document.getElementById('site-form-wrap').style.display = 'none';
}

async function saveSite() {
    const id      = document.getElementById('sf-id').value;
    const name    = document.getElementById('sf-name').value.trim();
    const address = document.getElementById('sf-address').value.trim();
    const memo    = document.getElementById('sf-memo').value.trim();
    const msg     = document.getElementById('sf-msg');
    const btn     = document.getElementById('sf-btn');
    if (!name) { showMsg(msg, 'err', '현장명을 입력해주세요.'); return; }
    btn.disabled = true;
    try {
        const method  = id ? 'PUT' : 'POST';
        const payload = id ? {id: parseInt(id), name, address, memo} : {name, address, memo};
        const r = await fetch('/api/sites/index.php', {
            method, headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload)
        });
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (d && d.ok) { closeSiteForm(); sitesLoaded = false; loadSites(); }
        else showMsg(msg, 'err', (d && d.error) || '저장에 실패했습니다.');
    } catch { showMsg(msg, 'err', '네트워크 오류가 발생했습니다.'); }
    btn.disabled = false;
}

async function deleteSite(id) {
    if (!confirm('현장을 삭제하면 연결된 견적 연결이 모두 해제됩니다. 삭제할까요?')) return;
    try {
        const r = await fetch('/api/sites/index.php', {
            method: 'DELETE', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({id})
        });
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (d && d.ok) { sitesLoaded = false; loadSites(); }
        else alert((d && d.error) || '삭제에 실패했습니다.');
    } catch { alert('네트워크 오류가 발생했습니다.'); }
}

async function openSiteDetail(siteId, siteName) {
    currentSiteId = siteId;
    document.getElementById('site-list-wrap').style.display = 'none';
    document.querySelector('.site-toolbar').style.display = 'none';
    document.getElementById('site-detail-name').textContent = siteName;
    document.getElementById('site-detail-wrap').style.display = '';

    const ordWrap = document.getElementById('site-detail-orders');
    ordWrap.innerHTML = '<div class="mp-empty">불러오는 중...</div>';
    try {
        const r = await fetch('/api/sites/orders.php?site_id=' + siteId);
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (!d || !d.ok) { ordWrap.innerHTML = '<div class="mp-empty">' + esc((d && d.error) || '불러오기에 실패했습니다.') + '</div>'; return; }
        if (!d.orders.length) {
            ordWrap.innerHTML = '<div class="mp-empty">연결된 견적이 없습니다.</div>';
        } else {
            const sLabels = {REQUESTED:'접수됨',WORKING:'작성중',SENT:'발송됨',APPROVED:'완료',CANCELED:'취소',DELIVERED:'납품완료'};
            ordWrap.innerHTML = '<div class="ord-list">' + d.orders.map(function(o) {
                const total = parseInt(o.total_amount);
                return '<div class="ord-card">'
                    + '<div class="ord-id">#' + String(o.id).padStart(5,'0') + '</div>'
                    + '<div class="ord-info"><div class="ord-date">' + esc(o.created_at.substr(0,10)) + ' 접수</div>'
                    + '<div class="ord-meta">품목 ' + o.item_cnt + '종</div></div>'
                    + '<div class="ord-amount">' + (total > 0 ? total.toLocaleString() + '원' : '담당자 문의') + '</div>'
                    + '<span>' + esc(sLabels[o.status] || o.status) + '</span>'
                    + '<button class="site-card-btn danger" onclick="unlinkOrder(' + siteId + ',' + o.id + ')">연결해제</button>'
                    + '</div>';
            }).join('') + '</div>';
        }
        renderLinkableOrders(siteId);
    } catch { ordWrap.innerHTML = '<div class="mp-empty">네트워크 오류가 발생했습니다.</div>'; }
}

function renderLinkableOrders(siteId) {
    const wrap = document.getElementById('site-link-list');
    wrap.innerHTML = '';
    (MP_ORDERS || []).forEach(function(o) {
        const div = document.createElement('div');
        div.className = 'site-link-item';
        div.dataset.estId = o.id;
        div.innerHTML = '<div class="site-link-info">#' + String(o.id).padStart(5,'0')
            + ' · ' + esc(o.created_at.substr(0,10)) + ' · 품목 ' + o.item_cnt + '종</div>'
            + '<button class="site-link-btn" onclick="linkOrder(' + siteId + ',' + o.id + ',this)">연결</button>';
        wrap.appendChild(div);
    });
    if (!wrap.children.length) wrap.innerHTML = '<div class="mp-empty">연결할 이전 주문이 없습니다.</div>';
}

function closeSiteDetail() {
    currentSiteId = null;
    document.getElementById('site-detail-wrap').style.display = 'none';
    document.getElementById('site-list-wrap').style.display = '';
    document.querySelector('.site-toolbar').style.display = '';
}

async function linkOrder(siteId, estimateId, btn) {
    btn.disabled = true; btn.textContent = '처리 중...';
    try {
        const r = await fetch('/api/sites/orders.php', {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({site_id: siteId, estimate_id: estimateId})
        });
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (d && d.ok) {
            btn.className = 'site-link-btn linked'; btn.textContent = '연결됨';
            openSiteDetail(siteId, document.getElementById('site-detail-name').textContent);
        } else { alert((d && d.error) || '연결에 실패했습니다.'); btn.disabled = false; btn.textContent = '연결'; }
    } catch { alert('네트워크 오류가 발생했습니다.'); btn.disabled = false; btn.textContent = '연결'; }
}

async function unlinkOrder(siteId, estimateId) {
    if (!confirm('연결을 해제할까요?')) return;
    try {
        const r = await fetch('/api/sites/orders.php', {
            method: 'DELETE', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({site_id: siteId, estimate_id: estimateId})
        });
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (d && d.ok) openSiteDetail(siteId, document.getElementById('site-detail-name').textContent);
        else alert((d && d.error) || '해제에 실패했습니다.');
    } catch { alert('네트워크 오류가 발생했습니다.'); }
}

// ── 재주문 ────────────────────────────────────────────────
async function reorder(estimateId) {
    const btn = event.target;
    const orig = btn.textContent;
    btn.disabled = true; btn.textContent = '처리 중...';
    try {
        const r = await fetch('/api/estimate/reorder.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({estimate_id: estimateId})
        });
        // 오류도 200 + ok:false 로 온다(닷홈 4xx 본문 교체 회피). 본문이 JSON 이 아니면 일반 문구
        const d = await r.json().catch(() => null);
        if (d && d.ok) { location.href = '/estimate-quick.php'; }
        else { alert((d && d.error) || '재주문에 실패했습니다.'); btn.disabled = false; btn.textContent = orig; }
    } catch { alert('네트워크 오류가 발생했습니다.'); btn.disabled = false; btn.textContent = orig; }
}

// ── 공통 유틸 ─────────────────────────────────────────────
function showMsg(el,type,msg){ el.className='info-msg '+type; el.textContent=msg; el.style.display='block'; }
function esc(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function escAttr(s){ return esc(s).replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }

// ── 초기 탭 로드 ──────────────────────────────────────────
if (MP_INIT.activeTab === 'favorites') loadFavorites();
if (MP_INIT.activeTab === 'sites') loadSites();
