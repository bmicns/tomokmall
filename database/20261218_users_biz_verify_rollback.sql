-- 되돌리기: 20261218_users_biz_verify.sql — 사업자 확인·사업장 주소 칸을 지운다(그동안 가입한 기업회원의 사업자 정보·사업장 주소도 사라짐, 필요하면 먼저 phpMyAdmin 내보내기).
-- 순서: 가입 코드를 먼저 되돌린 뒤 실행(코드가 남아 있으면 기업회원 가입이 막힘).
ALTER TABLE users
  DROP KEY idx_users_biz_no,
  DROP COLUMN biz_address_detail,
  DROP COLUMN biz_address,
  DROP COLUMN biz_zip,
  DROP COLUMN biz_verified_at,
  DROP COLUMN biz_open_date,
  DROP COLUMN biz_ceo_name,
  DROP COLUMN biz_no;
