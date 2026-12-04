-- ─── 상용콘크리트 사이트 전 제품 등록 준비: 공통 분류(categories) 새 품명 10개 + 숨긴 분류 2개 보이게 (2026-12-03 마스터님 요청, S35) ───
-- 왜: 상용콘크리트 사이트(syccrt.com) 제품 중 맞는 고객 화면 분류가 없던 131줄에 분류를 정한다("고객 화면 분류를 맞게 바꾸고, 숨겨진 분류도 없게").
--     기존 품명에 맞는 것(화강 경계석 곡선 → 화강경계도로, 이엠블록 → 호안블록(식생용))은 등록 파일에만 적었고,
--     맞는 품명이 없는 10종은 새 품명을 만든다. SUS 그레이팅 2종은 품명이 이미 있지만 숨겨져 있어 보이게 바꾼다.
-- 내용: [2] categories 에 품명 10행(마진율 칸 discount_customer·discount_corporate 은 넣지 않는다 → 0 = 상위 분류 값 상속, 가격 계산 같음)
--       [3] SUS그레이팅(133)·SUS그레이팅(타공)(134) is_active 0 → 1 (지금 이 두 분류에 동아산업 활성 상품이 1개씩 있어 함께 보이게 된다)
-- ⚠ 가격 보호(P0-4): 마진율 칸이 있는 표라 원격 관리 API 는 막는다 → 마스터님이 phpMyAdmin 에서 실행. 기존 행의 가격·마진율·분류 연결은 바뀌지 않는다.
-- 순서: 이 SQL → 이미지 올리기(FileZilla) → 등록 CSV 일괄 등록. SQL 전에 CSV 를 올리면 이 분류의 110줄(새 품명 101·SUS 9)이 '분류코드 없음' 오류로 나온다.
-- 다시 실행해도 중복 없음(slug 기준).
-- 되돌리기: DELETE FROM categories WHERE slug BETWEEN 'std-029' AND 'std-038' AND NOT EXISTS (SELECT 1 FROM products p WHERE p.category_id = categories.id);
--           UPDATE categories SET is_active = 0 WHERE id IN (133, 134);

-- [1] 사전 확인(읽기 전용): 부모 6행(258·259·260·265·266·281), std-029~038 은 0, 133·134 는 is_active 0
SELECT id, name, slug FROM categories WHERE id IN (258, 259, 260, 265, 266, 281) ORDER BY id;
SELECT COUNT(*) AS std_029_038_before FROM categories WHERE slug BETWEEN 'std-029' AND 'std-038';
SELECT id, name, slug, is_active FROM categories WHERE id IN (133, 134);

-- [2] 새 품명 10개
INSERT INTO categories (parent_id, name, slug, sort_order, is_active)
SELECT x.parent_id, x.name, x.slug, x.sort_order, 1 FROM (
              SELECT 260 AS parent_id, '접속흄관(A형)' AS name, 'std-029' AS slug, 2365 AS sort_order   -- 철근콘크리트제품 › 기타, 접속흄관(B형) 옆
    UNION ALL SELECT 258, '원형사각수로관(DR형)', 'std-030', 2225                                   -- 사각수로관, 원형사각수로관(RDG형) 옆
    UNION ALL SELECT 266, '무소음그레이팅', 'std-031', 3182                                        -- 스틸제품 › 그레이팅
    UNION ALL SELECT 266, '플랫폼그레이팅', 'std-032', 3183
    UNION ALL SELECT 266, '스톤그레이팅', 'std-033', 3184
    UNION ALL SELECT 266, '계단형그레이팅', 'std-034', 3185
    UNION ALL SELECT 281, 'CD전선관', 'std-035', 3946                                             -- PE/PVC제품 › 기타, ELP전선관 옆
    UNION ALL SELECT 265, '콘크리트기초(무철물·용접용·전선관)', 'std-036', 2867                      -- 콘크리트제품 › 기타, 가로등기초·휀스기초 옆
    UNION ALL SELECT 259, '스크린오수맨홀', 'std-037', 2524                                        -- 철근콘크리트제품 › 맨홀/집수정
    UNION ALL SELECT 259, '콘크리트뚜껑(빗물받이·정화조)', 'std-038', 2525
) x
WHERE EXISTS (SELECT 1 FROM categories p WHERE p.id = x.parent_id)
  AND NOT EXISTS (SELECT 1 FROM categories c WHERE c.slug = x.slug);

-- [3] 숨긴 분류 2개 보이게(SUS그레이팅·SUS그레이팅(타공))
UPDATE categories SET is_active = 1 WHERE id IN (133, 134) AND slug IN ('ktomok-3310', 'ktomok-3320') AND is_active = 0;

-- [4] 확인(읽기 전용): 새 품명 10행(마진율 0 = 상속), 133·134 is_active 1
SELECT id, parent_id, name, slug, is_active, discount_customer, discount_corporate FROM categories WHERE slug BETWEEN 'std-029' AND 'std-038' ORDER BY slug;
SELECT id, name, slug, is_active FROM categories WHERE id IN (133, 134);
