-- 비교견적 오류 신고(마스터님 12-10 — 시안 1안 '오류 신고하기' 개발 지시)
-- 왜: 회원이 비교견적 결과 아래 [오류 신고하기]로 고른 품목(여러 개)·다른 점(4가지 중 하나, '기타'면 200자 글)을 모아
--     잘못 읽기·찾기를 고치는 데 쓴다(주 1회 비교견적 분석 예약 작업이 읽음). 관리자 화면은 만들지 않는다(지시 밖).
-- 담는 것: 고른 품목의 품명·규격·수량·단위·찾은 상품 번호(서버가 상담 로그에서 다시 꺼냄 — 화면이 보낸 값은 고를 때만 씀).
--     가격 칸은 두지 않는다(P0-4 — 단가는 상담 로그 chat_log_id 로 볼 수 있음). '기타' 글의 전화·이메일 모양은 저장 전에 지운다.
-- 보관: AI 상담 기록과 같게 1년(app/chat_guest.php 정리), 회원 탈퇴 때 user_id 만 비움(app/privacy.php — chat_logs 와 같게).
-- 영향: 새 표 1개(가격 칸 없음, 기존 표 변경 없음). 코드는 이 표가 없으면 신고를 받지 않고 '지금은 신고할 수 없습니다'만 보인다.
-- 순서: 이 SQL → 오류 신고 코드 배포.
-- 되돌리기: database/20261210_compare_reports_rollback.sql
CREATE TABLE IF NOT EXISTS compare_reports (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NULL DEFAULT NULL COMMENT '신고한 회원(탈퇴하면 NULL)',
  session_key VARCHAR(64) NOT NULL COMMENT '빠른 상담 상담 키(qc…)',
  chat_log_id BIGINT UNSIGNED NULL DEFAULT NULL COMMENT '비교 결과가 남은 chat_logs.id',
  reason      VARCHAR(10) NOT NULL COMMENT 'read 품목명·규격 / num 수량·단가 / match 다른 제품 / etc 기타',
  memo        VARCHAR(200) NULL DEFAULT NULL COMMENT '기타 글(200자, 전화·이메일 모양 지움)',
  items_json  TEXT NOT NULL COMMENT '고른 품목 [{kind,name,spec,qty,unit,product_id,our_name}] — 가격 없음',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_compare_reports_created (created_at),
  KEY idx_compare_reports_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @verify SELECT COUNT(*) AS total FROM compare_reports
