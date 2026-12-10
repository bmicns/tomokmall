-- 되돌리기: 20261210_compare_reports.sql — 비교견적 오류 신고 표를 지운다(모은 신고도 함께 사라짐, 필요하면 먼저 phpMyAdmin 내보내기).
-- 코드는 표가 없으면 신고를 받지 않으므로(화면에 '지금은 신고할 수 없습니다'), 코드를 먼저 되돌리지 않아도 비교견적은 동작한다.
DROP TABLE IF EXISTS compare_reports;
