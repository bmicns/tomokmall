-- 2026-12-02 결제 연동(포트원 V2·KG이니시스): 주문에 회원 번호·견적 번호 칸 추가 — 사용자 결정 2026-12-02 '추가하기'
-- 가격 보호(P0-4): orders 는 가격 표(total_amount)지만 이 문장은 비가격 칸 추가 + 일반 인덱스(UNIQUE 아님)만 — 가격 칸·키·ENUM 변경 없음.
-- 운영 반영은 별도 승인 후(phpMyAdmin 직접 또는 원격 관리 승인). 기존 행(0건)은 두 칸 모두 NULL.
-- 이 칸이 없으면 결제 기능이 숨겨진다(app/payment.php payment_schema_ready) — DB 먼저, 코드 나중 순서 아니어도 깨지지 않음.

ALTER TABLE orders
    ADD COLUMN user_id     INT UNSIGNED NULL COMMENT '주문한 회원(users.id)' AFTER id,
    ADD COLUMN estimate_id INT UNSIGNED NULL COMMENT '결제한 견적(estimates.id)' AFTER user_id,
    ADD INDEX idx_orders_user (user_id),
    ADD INDEX idx_orders_estimate (estimate_id);

-- 확인
-- SHOW COLUMNS FROM orders LIKE '%_id';

-- 되돌리기(결제 기록이 생긴 뒤에는 연결 정보가 사라지므로 실행 전 확인)
-- ALTER TABLE orders DROP INDEX idx_orders_estimate, DROP INDEX idx_orders_user, DROP COLUMN estimate_id, DROP COLUMN user_id;
