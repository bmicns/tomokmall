-- 판매 업체 3곳 지역(출발지)·주소 입력 (마스터님 요청 2026-12-09 — 운반비 출발지)
-- 근거: docs/03-analysis/freight/README.md '업체 출발지'. 가격 칸 아님. 되돌리기 = 아래 주석의 이전 값으로 UPDATE
-- 이전 값(12-09 조회): id5 상용콘크리트 region NULL·address 없음, id6 케이토목 region NULL·address 없음, id7 동아산업 region '제주도'·address 있음(조회 때 가려져 값 모름 — 되돌리기는 tomok db revert --operation)
UPDATE vendors SET region = '경기 평택', address = '경기도 평택시 청북읍 청오로 439-79' WHERE id = 5 AND name = '상용콘크리트';
UPDATE vendors SET region = '경기 수원', address = '경기도 수원시 권선구 매송고색로 526' WHERE id = 6 AND name = '케이토목';
UPDATE vendors SET region = '경기 화성', address = '경기 화성시 만세구 장안면 무봉길 213' WHERE id = 7 AND name = '동아산업';
-- @verify SELECT id, name, region, address FROM vendors WHERE id IN (5, 6, 7)
