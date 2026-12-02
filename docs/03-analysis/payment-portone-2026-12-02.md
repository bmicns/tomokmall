# 결제 연동 — 포트원 V2 · KG이니시스 (2026-12-02)

설계안: Claude Doc '토목몰 결제 연동 설계안 (포트원 V2 · KG이니시스)' — https://claude.ai/artifact/VqY1kBJf4Wczi1C477K41G

## 1. 사용자 결정 (2026-12-02)
| # | 결정 |
|---|---|
| 1 | 결제 금액 = 품목 단가(직원 조정 단가가 있으면 그 값, 없으면 견적 주인의 회원 등급 단가 — 개인회원가 / 기업회원가) × 수량 + 운임 − 할인, 여기에 부가세 10% |
| 2 | 직원이 발송한 견적(SENT)에서 고객이 [결제하기] → 결제가 끝나면 견적 완료(APPROVED) |
| 3 | `orders` 에 `user_id`·`estimate_id` 칸 추가(비가격 칸 + 일반 인덱스, `database/20261202_orders_link_columns.sql`) |
| 4 | 가상계좌 입금 기한 3일(72시간) |
| 5·6 | 에스크로·세금계산서/현금영수증 — 나중에 결정 |

## 2. 구조
- `app/payment.php` — 설정(getenv), 금액 계산(`payment_calc_amount`·`payment_member_unit_price` — `price_bundle` 을 부르기만), 포트원 API(사전 등록·조회·취소), 웹훅 서명, 상태 반영(`payment_sync` — 결제창 결과·모바일 돌아옴·웹훅 공통, 트랜잭션 + 줄 잠금).
- `public/api/payment/prepare.php`·`complete.php`·`webhook.php`, `public/payment-result.php`(모바일 돌아옴), `public/my-estimate.php`(회원 견적 상세 + [결제하기]), `public/api/staff/payment-cancel.php`(관리자 전액 취소).
- 직원 견적 상세에 '고객 결제' 칸(결제 금액·상태·수단·결제 번호, 관리자 [결제 취소]).
- 기능 스위치 `FEATURE_PAYMENT`(`app/features.php`): `'staff'`(테스트 단계 — 관리자·직원만) → 실결제 후 `'all'`. 키·DB 칸이 없으면 스위치와 관계없이 안 보임.

## 3. 저장 (가격 보호 P0-4)
- 기존 표만 사용: `orders`(PENDING→PAID / CANCELED), `order_items`(단가 = 결제 단가), `payments`(`pg_provider`='INICIS', `pg_order_id` = 포트원 결제 번호, `pg_payment_key` = 포트원 거래 번호, `status` 기존 ENUM — 가상계좌 입금 대기는 READY + `raw_response.status`).
- ENUM·UNIQUE·가격 칸 변경 없음. 같은 견적 중복 결제는 코드로 막음(견적 줄 잠금).
- `raw_response` 에는 결제 수단·카드사·승인번호·가상계좌 은행/계좌/기한만(고객 정보·카드번호 없음). 기록 `app/logs/payment.log` = 결제 번호·상태만.

## 4. 설정 (`/app/.env`, 클라우드 세션 환경 변수 — 채팅·커밋 금지)
`PORTONE_STORE_ID`, `PORTONE_CHANNEL_KEY`, `PORTONE_API_SECRET`, `PORTONE_WEBHOOK_SECRET`, `PAYMENT_MODE`(test|live).
- 포트원 콘솔 웹훅 주소: `https://tomokmall.dothome.co.kr/api/payment/webhook.php` (버전 2024-04-25).
- 실결제 전환: 실연동 채널 키·실연동 웹훅 시크릿·`PAYMENT_MODE=live` 로 교체 → 관리자 소액 결제·취소 확인 → 스위치 `'all'`. `PAYMENT_MODE` 와 포트원 채널 종류가 다르면 자동 취소된다.

## 5. 테스트
- `php tests/payment.test.php` — 순수 함수(금액·상태·웹훅 서명·불일치·저장 값).
- `php tests/payment_flow.test.php` — 로컬 테스트 DB + 가짜 포트원(`tests/fixtures/fake_portone.php`): 준비·완료·중복·불일치 자동 취소·가상계좌 웹훅·다시 시도·관리자 취소·지난 번호 늦은 결제 자동 취소. `[TEST]` 데이터를 만들고 끝나면 지움.
- 실제 포트원 테스트 채널 결제는 키를 받은 뒤 확인(미확인): 결제창 표시, 수단별 결제·취소, 가상계좌 입금 흉내 방법, 닷홈에서 api.portone.io 연결·웹훅 수신.

## 6. 실결제 전 남은 일
- 개인정보 처리방침(결제 정보 항목·처리 위탁 ㈜케이지이니시스·포트원·국외 이전 확인·시행일 공지)·이용약관 제11·15조 — 설계안 마지막 절.
- 에스크로(구매안전서비스)·세금계산서/현금영수증 결정.
