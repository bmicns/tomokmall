-- ─── 상품별 시공사례 이미지 경로(마스터님 결정 2026-12-04, S38) ─────────────────────────────────
-- 왜: 상품 상세 화면 '시공사례' 탭에 그 상품(같은 품목)의 시공 사진을 보이게 한다. 일괄 등록 엑셀에 '시공사례 이미지 url 경로' 칸을 새로 둔다.
-- 내용(모두 추가 — 기존 칸·행·값 변화 없음, 가격 칸 아님):
--   products.image_case_url       시공사례 이미지 경로(고객 화면) — 여러 장이면 '|' 로 이어 적음(6장까지)
--   syc_products.image_case_file  시공사례 이미지 경로(상용콘크리트·업체 원본) — 사이트 반영 때 위 칸으로 그대로 복사
-- 실행: 마스터님이 phpMyAdmin 에서(이 파일 전체). 코드 순서: 이 파일(DB) → 코드 배포.
--   (칸이 없어도 화면·일괄 등록은 그대로 동작하고 시공사례 칸만 저장되지 않음)
-- 되돌리기:
--   ALTER TABLE products DROP COLUMN image_case_url;
--   ALTER TABLE syc_products DROP COLUMN image_case_file;

ALTER TABLE products
    ADD COLUMN image_case_url VARCHAR(1600) NULL COMMENT '시공사례 이미지 경로(상세 화면 시공사례 탭) — 웹루트 기준 경로(/…) 또는 외부 주소, 여러 장은 | 로 이음' AFTER image_spec_url;

ALTER TABLE syc_products
    ADD COLUMN image_case_file VARCHAR(1600) NULL COMMENT '시공사례 이미지 경로 — 웹루트 기준 경로(/…) 또는 외부 주소, 여러 장은 | 로 이음' AFTER image_spec_file;

-- 확인: 두 줄이 나오면 됨
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('image_case_url', 'image_case_file');
