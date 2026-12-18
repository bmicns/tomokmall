-- 기업회원 가입 사업자 확인·사업장 주소(마스터님 12-18 — 시안 V6BizJoinAfter 확정·개발 지시)
-- 왜: 기업회원 가입 때 국세청 진위확인·상태조회로 확인한 사업자 정보와 사업장 주소(카카오 우편번호 검색)를 회원에 남긴다.
-- 칸: 사업자등록번호(숫자 10자리)·대표자명·개업일자·확인 시각·사업장 우편번호·주소·상세주소. 가격 칸 아님(P0-4 해당 없음).
--     사업장 주소는 기본 배송지(address_zip·address·address_detail — 견적·주문 때 받는 칸)와 따로 둔다(뜻이 다름).
-- 기존 회원: 모두 NULL 그대로(이미 가입한 기업회원은 확인을 받지 않음 — 마스터님 12-18). 기존 칸·행 변경 없음(추가형).
-- 탈퇴: app/privacy.php 가 이 칸들을 비운다.
-- 순서: 이 SQL → 가입 코드 배포(코드가 먼저 올라가면 기업회원 가입이 '서버 오류'로 막힘, 개인회원 가입은 그대로).
-- 되돌리기: database/20261218_users_biz_verify_rollback.sql
ALTER TABLE users
  ADD COLUMN biz_no             CHAR(10)     NULL DEFAULT NULL COMMENT '사업자등록번호(숫자 10자리, 기업회원 가입 때 국세청 확인)' AFTER company_name,
  ADD COLUMN biz_ceo_name       VARCHAR(40)  NULL DEFAULT NULL COMMENT '대표자명(국세청 확인)' AFTER biz_no,
  ADD COLUMN biz_open_date      DATE         NULL DEFAULT NULL COMMENT '개업일자(국세청 확인)' AFTER biz_ceo_name,
  ADD COLUMN biz_verified_at    DATETIME     NULL DEFAULT NULL COMMENT '국세청 확인 시각' AFTER biz_open_date,
  ADD COLUMN biz_zip            VARCHAR(10)  NULL DEFAULT NULL COMMENT '사업장 우편번호' AFTER biz_verified_at,
  ADD COLUMN biz_address        VARCHAR(255) NULL DEFAULT NULL COMMENT '사업장 주소(도로명)' AFTER biz_zip,
  ADD COLUMN biz_address_detail VARCHAR(255) NULL DEFAULT NULL COMMENT '사업장 상세주소' AFTER biz_address,
  ADD KEY idx_users_biz_no (biz_no);
-- @verify SELECT COUNT(*) AS total, SUM(biz_no IS NOT NULL) AS biz_verified FROM users
