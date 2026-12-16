// 전화번호 칸 하이픈 자동 입력(마스터님 2026-12-16): 숫자만 입력해도 010-1234-5678, 02-123-4567, 031-123-4567, 1588-1234 처럼 바꿈.
// 대상 = 전화번호 칸(type="tel" 또는 data-phone) — 고객·직원·관리자 화면 공통, 문서 전체에서 한 번만 연결
(function () {
    if (window.__tmPhoneFormat) { return; }
    window.__tmPhoneFormat = true;
    function fmt(raw) {
        var d = String(raw || '').replace(/\D/g, '');
        if (/^82(1|2|[3-6]\d|70)/.test(d) && /^\+?\s*82/.test(String(raw).trim())) { d = '0' + d.slice(2); }   // +82 10… → 010…
        if (!d) { return ''; }
        if (/^1[5-9]/.test(d)) {                       // 대표번호 1588-1234
            d = d.slice(0, 8);
            return d.length > 4 ? d.slice(0, 4) + '-' + d.slice(4) : d;
        }
        if (/^02/.test(d)) {                           // 서울 02-123-4567 / 02-1234-5678
            d = d.slice(0, 10);
            if (d.length <= 2) { return d; }
            if (d.length <= 5) { return d.slice(0, 2) + '-' + d.slice(2); }
            if (d.length <= 9) { return d.slice(0, 2) + '-' + d.slice(2, 5) + '-' + d.slice(5); }
            return d.slice(0, 2) + '-' + d.slice(2, 6) + '-' + d.slice(6);
        }
        if (/^050/.test(d) && d.length > 11) {   // 안심번호 0505-1234-5678
            d = d.slice(0, 12);
            return d.slice(0, 4) + '-' + d.slice(4, 8) + '-' + d.slice(8);
        }
        d = d.slice(0, 11);                            // 010·031·070 등
        if (d.length <= 3) { return d; }
        if (d.length <= 6) { return d.slice(0, 3) + '-' + d.slice(3); }
        if (d.length <= 10) { return d.slice(0, 3) + '-' + d.slice(3, 6) + '-' + d.slice(6); }
        return d.slice(0, 3) + '-' + d.slice(3, 7) + '-' + d.slice(7);
    }
    window.tmFormatPhone = fmt;
    function isPhone(el) {
        return el && el.tagName === 'INPUT' && (el.type === 'tel' || el.hasAttribute('data-phone'));
    }
    document.addEventListener('input', function (e) {
        var el = e.target;
        if (!isPhone(el) || e.isComposing) { return; }
        var v = el.value, out = fmt(v);
        if (out === v) { return; }
        // 커서 앞 숫자 개수를 기억해 같은 자리로 되돌림(중간 수정·지우기도 자연스럽게)
        var pos = el.selectionStart == null ? v.length : el.selectionStart;
        var before = v.slice(0, pos).replace(/\D/g, '').length;
        el.value = out;
        var i = 0, n = 0;
        while (i < out.length && n < before) { if (/\d/.test(out[i])) { n++; } i++; }
        try { el.setSelectionRange(i, i); } catch (err) {}
    });
    document.addEventListener('focusout', function (e) {
        if (isPhone(e.target) && e.target.value) { e.target.value = fmt(e.target.value); }
    });
})();
