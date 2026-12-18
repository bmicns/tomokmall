# 기업회원 가입 사업자 확인·사업장 주소 (2026-12-18)

## 요청·결정 (마스터님 12-18)
- 기업회원 가입에 사업자등록 상태조회·진위확인 + 주소 검색 API. 시안 = v2 캔버스 'V6BizJoinBefore/After/AfterMobile/Notes', 'V6BizJoinStep2/Addr/Step2Mobile' — **"시안 이대로 확정"**.
- 가입 때 주소 받기: 기업회원 **사업장 주소**(우편번호·주소 필수, 상세주소 선택). 11-27 '가입 때 주소 안 받음'은 개인회원·기본 배송지에 그대로 유지(사업장 주소는 따로 저장).
- 국세청 조회가 안 될 때(장애·키 없음·응답 이상) **가입을 막음**.
- **이미 가입한 기업회원은 사업자 확인을 받지 않음**(소급 없음).
- 개인정보 처리방침 관련 항목 개정.

## 구현
| 부분 | 파일 |
|---|---|
| 국세청 호출·체크섬·응답 해석·요청 한도·세션 확인 값 | `app/biz_verify.php` |
| 1단계 확인 API (항상 200 + ok/result/message) | `public/api/auth/biz-verify.php` |
| 가입 API — 기업회원은 30분 안에 확인한 세션만, 사업자 값은 세션 값으로 저장, 상호명·사업장 주소 필수 | `public/api/auth/register.php` |
| 가입 창 2단계·카카오 우편번호(창 안에 embed, `t1.kakaocdn.net`) | `app/layout.php`, `public/assets/styles.css` |
| `/register.php` → 가입 창(`/?signup=corporate`) | `public/register.php` |
| 탈퇴 때 사업자 칸 비움 | `app/privacy.php` |
| DB 칸(추가형) | `database/20261218_users_biz_verify.sql`(+ `_rollback`) |
| 처리방침 제1조(기업회원 가입·사업자 확인 행)·제3조(국세청 조회 표)·시행일 | `public/privacy.php` |

- API: 공공데이터포털 '국세청_사업자등록정보 진위확인 및 상태조회 서비스' 진위확인(validate) 1회 = 일치 여부 + 상태(01 계속·02 휴업·03 폐업) + 과세유형. 키 `NTS_BIZ_API_KEY`(운영 `/app/.env`, Decoding 키), 서버에서만 호출.
- 결과: 계속사업자만 통과. valid 02 = 불일치, 상태 코드 없음·HTTP 오류·연결 실패 = 조회 오류(막음). 실패 사유는 `/app/logs/biz-verify.log` 에 사유만(키·번호·대표자명은 남기지 않음).
- 요청 한도: 세션 10분 10번, 같은 IP 1시간 30번(IP 는 해시로 `app/cache/biz_verify/`).
- 저장 칸: `biz_no`(숫자 10)·`biz_ceo_name`·`biz_open_date`·`biz_verified_at`·`biz_zip`·`biz_address`·`biz_address_detail` + 일반 인덱스. 가격 칸 아님. 과세유형은 화면에만 보이고 저장하지 않음.
- 카카오 우편번호: 2026-12 카카오 안내에 따라 스크립트 주소를 `t1.daumcdn.net` → `t1.kakaocdn.net` 으로(옛 주소는 2027년부터 안 됨). 마이페이지 주소 찾기도 같이 바꿈.

## 운영 반영 순서
1. phpMyAdmin 에서 `database/20261218_users_biz_verify.sql`(DB 변경 승인)
2. 코드 배포: `app/biz_verify.php`, `app/layout.php`, `app/privacy.php`, `public/api/auth/biz-verify.php`, `public/api/auth/register.php`, `public/register.php`, `public/privacy.php`, `public/assets/styles.css`
3. 처리방침 시행일(12-18)은 배포일과 맞춤 — 늦어지면 날짜를 고쳐 배포.

## 테스트
- `php tests/biz_verify.test.php` — 체크섬·입력·응답 해석·세션·요청 한도(DB 불필요)
- `php tests/biz_join.test.php` — 로컬 _test DB + 가짜 국세청(`tests/fixtures/nts_mock`, `NTS_BIZ_API_URL_TEST` 는 127.0.0.1 만 받음): 확인 → 가입 저장, 우회 거부, 폐업·휴업·불일치·오류·키 없음, 개인회원 그대로, 탈퇴 비움
