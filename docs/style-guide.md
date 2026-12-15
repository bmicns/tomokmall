# 스타일 가이드

> 고객·직원·관리자 화면 공통 적용
> UI 레퍼런스: Leonardo.ai (https://app.leonardo.ai/)

---

## 1. 레이아웃 구조

Leonardo.ai와 동일한 **좌측 아이콘 사이드바 + 메인 콘텐츠** 구조.

```
┌──────┬────────────────────────────────────┐
│      │  상단 헤더 (선택)                    │
│ 사이  ├────────────────────────────────────┤
│ 드   │                                    │
│ 바   │  메인 콘텐츠 영역                    │
│ 60px │                                    │
│      │                                    │
└──────┴────────────────────────────────────┘
```

- 사이드바 너비: **60px** (아이콘 + 라벨 수직 배치)
- 메인 콘텐츠: 나머지 전체 (`calc(100vw - 60px)`)
- 콘텐츠 최대 너비: 1280px (중앙 정렬)

---

## 2. 색상 (다크 테마)

파스텔 금지. 명도 대비가 분명한 다크 계열.

### 기본 팔레트

| 토큰 | HEX | 용도 |
|------|-----|------|
| `--color-bg` | `#0D0D0D` | 페이지 배경 |
| `--color-surface` | `#1A1A1A` | 카드·패널·사이드바 |
| `--color-surface-2` | `#242424` | 입력 필드·중첩 카드 |
| `--color-border` | `#2E2E2E` | 구분선·테두리 |
| `--color-text-primary` | `#F0F0F0` | 본문·주요 텍스트 |
| `--color-text-secondary` | `#8A8A8A` | 부설명·라벨 |
| `--color-text-disabled` | `#4A4A4A` | 비활성 |

### 액션 색상

| 토큰 | HEX | 용도 |
|------|-----|------|
| `--color-primary` | `#4A7FD4` | 긍정 버튼·링크·강조 |
| `--color-primary-hover` | `#3A6BBF` | 긍정 버튼 hover |
| `--color-negative` | `#3D3D3D` | 부정 버튼 |
| `--color-negative-hover` | `#2A2A2A` | 부정 버튼 hover |
| `--color-dim` | `#2E2E2E` | 딤 버튼 (라이트 그레이 역할) |
| `--color-dim-hover` | `#3A3A3A` | 딤 버튼 hover |
| `--color-danger` | `#C0392B` | 삭제·경고 상태 표시 전용 |
| `--color-success` | `#27AE60` | 완료·성공 상태 |
| `--color-warning` | `#E6A817` | 주의·대기 상태 |

---

## 3. 폰트

| 항목 | 값 |
|------|-----|
| 패밀리 | Paperozi |
| 허용 굵기 | Normal (400) · Medium (500) · Semi-bold (600) |
| 기본 | 13px / Normal 400 |
| 작은 설명 | 11px / Normal 400 |
| 큰 타이틀 | 24px / Light 300 (타이틀 한정) |
| 섹션 제목 | 16px / Semi-bold 600 |
| 부제·라벨 | 12px / Medium 500 |

> Bold(700) 이상 사용 금지.

---

## 4. 버튼

모서리 `border-radius: 0` — 완전 각진 형태.

### 긍정 버튼 (Primary)

```css
background: #4A7FD4;
color: #FFFFFF;
border: none;
border-radius: 0;
padding: 8px 16px;
font-size: 13px;
font-weight: 500;
font-family: 'Paperozi', sans-serif;
```

### 부정 버튼 (Negative / 다크 그레이)

```css
background: #3D3D3D;
color: #F0F0F0;
border: none;
border-radius: 0;
padding: 8px 16px;
font-size: 13px;
font-weight: 500;
```

### 딤 버튼 (Dim / 라이트 그레이 역할)

```css
background: #2E2E2E;
color: #8A8A8A;
border: 1px solid #3A3A3A;
border-radius: 0;
padding: 8px 16px;
font-size: 13px;
font-weight: 400;
```

### 비활성 (Disabled)

```css
background: #1A1A1A;
color: #4A4A4A;
border: 1px solid #2E2E2E;
border-radius: 0;
cursor: not-allowed;
```

### 버튼 크기

| 크기 | padding | font-size | 사용처 |
|------|---------|-----------|--------|
| SM | 5px 12px | 11px | 테이블 내 인라인 액션 |
| MD | 8px 16px | 13px | 기본 (대부분) |
| LG | 12px 24px | 14px | 주요 CTA (결제·제출) |

---

## 5. 사이드바 네비게이션

Leonardo.ai 참조. 아이콘 + 라벨 수직 스택.

```css
/* 사이드바 래퍼 */
.sidebar {
  width: 60px;
  height: 100vh;
  background: #1A1A1A;
  border-right: 1px solid #2E2E2E;
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 12px 0;
  position: fixed;
  left: 0; top: 0;
}

/* 네비 아이템 */
.nav-item {
  width: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 10px 0;
  color: #8A8A8A;
  font-size: 11px;
  font-weight: 400;
  cursor: pointer;
  transition: color 0.15s;
}
.nav-item:hover,
.nav-item.active {
  color: #F0F0F0;
}
.nav-item svg {
  width: 20px; height: 20px;
  stroke: currentColor;
  fill: none;
  stroke-width: 1.5;
}
```

---

## 6. 아이콘

- **스타일**: 싱글라인 Outline 전용 (`stroke`, `fill: none`)
- **추천 라이브러리**: Heroicons Outline / Phosphor Regular
- **크기**: 16px (인라인) / 20px (사이드바·버튼) / 24px (섹션 헤더)
- **색상**: `currentColor` 상속
- Fill·Solid 아이콘 사용 금지

---

## 7. 카드

```css
.card {
  background: #1A1A1A;
  border: 1px solid #2E2E2E;
  border-radius: 0;
  padding: 16px;
}
.card:hover {
  border-color: #4A4A4A;
}
```

---

## 8. 입력 필드

```css
input, select, textarea {
  background: #242424;
  border: 1px solid #2E2E2E;
  border-radius: 0;
  padding: 8px 12px;
  font-size: 13px;
  font-family: 'Paperozi', sans-serif;
  color: #F0F0F0;
  outline: none;
}
input:focus, select:focus, textarea:focus {
  border-color: #4A7FD4;
}
input::placeholder {
  color: #4A4A4A;
}
```

---

## 9. 테이블 / 목록

- 헤더: 11px / Semi-bold 600 / `#8A8A8A`
- 셀: 13px / Normal 400 / `#F0F0F0`
- 행 구분: `border-bottom: 1px solid #2E2E2E`
- 교차 배경(stripe): `#1A1A1A` / `#1E1E1E`
- hover: `#242424`

---

## 10. 상태 뱃지

| 상태 | 텍스트 색 | 배경 |
|------|----------|------|
| 완료 | `#27AE60` | `#0F2318` |
| 진행중 | `#4A7FD4` | `#0F1A2E` |
| 대기 | `#E6A817` | `#2A1F06` |
| 취소·오류 | `#C0392B` | `#2A0F0C` |

---

## 11. 간격 (Spacing)

4px 단위 기반. 기준 시안 = '토목몰 홈 디자인' 아티팩트 '스타일 가이드' 페이지 **'간격 스타일'** 아트보드(마스터님 2026-12-08). 아래 값 밖의 간격(3·5·6·7·9·10·14px 등)·행간은 쓰지 않는다.

| 토큰 | 값 | 쓰는 곳 |
|------|-----|------|
| (없음) | 2px | 글자에 붙은 아이콘(ⓘ·화살표) |
| `--space-1` | 4px | 한 묶음 안의 줄 사이(제품명 → 규격 → 설명, 가격 → 가격 차이) |
| `--space-2` | 8px | 나란한 버튼 사이, 제목 → 표, 표 칸 위아래, 아이콘 → 글자 |
| `--space-3` | 12px | 목록 행 위아래, 작은 상자 안쪽 |
| `--space-4` | 16px | 창·카드 안쪽, 가격 → 담기 버튼, 관련 묶음 사이, 대화 말풍선 사이 |
| `--space-6` | 24px | 한 화면 안의 구역 사이 |
| `--space-8` | 32px | 페이지 좌우 여백 |
| (없음) | 40·48px | 큰 구역·빈 상태 위아래 |

**행간**: 1.3 제목·가격·한 줄 라벨 / 1.4 제품명·규격·표 글자 / 1.5 작은 안내 글 / 1.6 본문·AI 답변

**요소 크기**: 표 머리 높이 32(작은 표)·40px, 표 칸 안쪽 위아래 8px·좌우 8 또는 12px, 입력창·버튼 높이 40px(주요 버튼 44px), 표 안 아이콘 버튼 26px. 구분선 색: 행 사이 `#E5E5E5`, 상자 테두리 `#DDDDDD`, 페이지 표 맨 위 선만 `#222222`.

---

## 12. CSS 변수 선언 (공통 base.css)

```css
@import url('/* Paperozi 폰트 URL */');

:root {
  /* Color - Dark Theme */
  --color-bg: #0D0D0D;
  --color-surface: #1A1A1A;
  --color-surface-2: #242424;
  --color-border: #2E2E2E;
  --color-text-primary: #F0F0F0;
  --color-text-secondary: #8A8A8A;
  --color-text-disabled: #4A4A4A;

  /* Action */
  --color-primary: #4A7FD4;
  --color-primary-hover: #3A6BBF;
  --color-negative: #3D3D3D;
  --color-negative-hover: #2A2A2A;
  --color-dim: #2E2E2E;
  --color-dim-hover: #3A3A3A;
  --color-danger: #C0392B;
  --color-success: #27AE60;
  --color-warning: #E6A817;

  /* Typography */
  --font-family: 'Paperozi', -apple-system, sans-serif;
  --font-size-xs: 11px;
  --font-size-sm: 12px;
  --font-size-base: 13px;
  --font-size-md: 14px;
  --font-size-title: 24px;

  /* Spacing */
  --space-1: 4px;
  --space-2: 8px;
  --space-3: 12px;
  --space-4: 16px;
  --space-6: 24px;
  --space-8: 32px;

  /* Border */
  --radius: 0;
  --border: 1px solid var(--color-border);
}

* { box-sizing: border-box; margin: 0; padding: 0; }

body {
  font-family: var(--font-family);
  font-size: var(--font-size-base);
  font-weight: 400;
  color: var(--color-text-primary);
  background: var(--color-bg);
  line-height: 1.5;
}
```

---

## 13. 인쇄·팩스 문서 (발주서·배송의뢰서·견적서)

마스터님 결정 2026-12-11(시안 '인쇄·팩스 문서 스타일', 스타일 가이드 페이지 `PrintGuide`)·12-14~15 시안 확정. **A4 로 인쇄·PDF 저장·팩스 발송하는 문서에만** 쓴다(화면은 1~12장). 팩스는 흑백으로 받기 때문에 회색 바탕·연한 선·색 글자가 사라지거나 번진다.

| 항목 | 값 |
|---|---|
| 종이 | A4 세로, 한 장에 맞춤. 화면 폭 794px, 서버 PDF 여백 48px(`app/pdf.php`) |
| 글꼴 | Paperlogy 400·600·700(800 안 씀). PDF 는 `app/fonts/*.ttf` 를 넣어 만든다 |
| 글자 크기 | 최소 12px. 제목·합계는 화면 가이드 크기 |
| 글자 색 | 본문 #000, 보조 글자 #333 까지(더 연한 회색·색 글자 안 씀) |
| 굵은 선 | 2px #000 — 제목 아래, 합계 위, 최종 금액 |
| 보통 선 | 1px #000 — 표 맨 위, 표 머리 아래, 정보 상자 위·아래 |
| 표 줄 | 1px #666666 |
| 상자 | **가로선만**(세로선 없음 — 12-14) |
| 쓰지 않음 | 연회색 선, 점선, 배경 채움(표 머리 회색 바탕 포함), 색 글자, 그림자, 둥근 모서리 |
| 간격 | 화면 간격 가이드(11장) 값 그대로: 2·4·8·12·16·24·32·40·48 |
| 끝 부분 | 서명란 없음 — 문구 → 날짜 → 회사명(직인 자리)만(12-14) |

- 같은 HTML 을 브라우저 인쇄·서버 PDF(dompdf)·팩스가 함께 쓴다(`app/po_doc.php`·`app/estimate_doc.php`). dompdf 는 `box-sizing`·고정 표 폭·줄 간격을 브라우저와 다르게 그리므로, PDF 에만 필요한 보정은 `pdf_head()` 에 둔다(문서 CSS 를 고치지 않음).
- 화면 표(전역 `th` 회색 바탕 등)를 문서에 그대로 옮기지 않는다. 옮기면 위 표 값으로 덮어쓴다.
