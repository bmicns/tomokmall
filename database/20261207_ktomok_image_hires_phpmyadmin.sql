-- 케이토목 상품 사진을 큰 사진으로 바꿈 (마스터님 2026-12-07 '이미지 해상도 개선')
-- 지금: 케이토목 상품 1,319개·중분류 시공사례 78개가 ktomok.com 의 40×40 썸네일(thumb-…_40x40.jpg)을 직접 불러 와서 흐림.
-- 바꾼 뒤: ktomok.com 원본(대부분 800~1000px)을 받아 줄인 파일을 우리 서버에 둔 주소로.
--   상세·대표  /uploads/products/ktomok/<item>_<분류>_<번호>_<파일명>.jpg        (긴 변 800px)
--   썸네일     /uploads/products/ktomok/<item>_<분류>_<번호>_<파일명>_thumb.jpg  (긴 변 400px)
-- 바꾸는 칸: products.image_url·image_thumb_url, category_gallery.image_url (가격 칸·분류 칸 아님)
-- 순서: ① 사진 폴더(uploads/products/ktomok)를 FileZilla 로 /html/uploads/products/ 아래에 먼저 올림 → ② 이 SQL 을 phpMyAdmin 에서 실행
-- 되돌리기: 맨 아래 '되돌리기' 부분만 실행(백업 표에서 원래 주소로).

-- 0) 확인 (실행 전·후 비교) — 실행 전 기대값: products 1319, category_gallery 78
SELECT COUNT(*) AS products_40x40 FROM products
 WHERE image_url REGEXP '^https://ktomok\\.com/data/item/[0-9]+/[0-9]+/[0-9]+/thumb-.+_40x40\\.(jpg|png)$';
SELECT COUNT(*) AS gallery_40x40 FROM category_gallery
 WHERE image_url REGEXP '^https://ktomok\\.com/data/item/[0-9]+/[0-9]+/[0-9]+/thumb-.+_40x40\\.(jpg|png)$';

-- 1) 백업 (주소 칸만)
CREATE TABLE IF NOT EXISTS bak_20261207_ktomok_img_products AS
SELECT id, image_url, image_thumb_url FROM products
 WHERE image_url REGEXP '^https://ktomok\\.com/data/item/[0-9]+/[0-9]+/[0-9]+/thumb-.+_40x40\\.(jpg|png)$';
CREATE TABLE IF NOT EXISTS bak_20261207_ktomok_img_gallery AS
SELECT id, image_url FROM category_gallery
 WHERE image_url REGEXP '^https://ktomok\\.com/data/item/[0-9]+/[0-9]+/[0-9]+/thumb-.+_40x40\\.(jpg|png)$';

-- 2) 바꾸기
UPDATE products
   SET image_url = REGEXP_REPLACE(image_url, '^https://ktomok\\.com/data/item/([0-9]+)/([0-9]+)/([0-9]+)/thumb-(.+)_40x40\\.(jpg|png)$', '/uploads/products/ktomok/$1_$2_$3_$4.jpg'),
       image_thumb_url = REGEXP_REPLACE(image_thumb_url, '^https://ktomok\\.com/data/item/([0-9]+)/([0-9]+)/([0-9]+)/thumb-(.+)_40x40\\.(jpg|png)$', '/uploads/products/ktomok/$1_$2_$3_$4_thumb.jpg')
 WHERE id IN (SELECT id FROM bak_20261207_ktomok_img_products);
UPDATE category_gallery
   SET image_url = REGEXP_REPLACE(image_url, '^https://ktomok\\.com/data/item/([0-9]+)/([0-9]+)/([0-9]+)/thumb-(.+)_40x40\\.(jpg|png)$', '/uploads/products/ktomok/$1_$2_$3_$4.jpg')
 WHERE id IN (SELECT id FROM bak_20261207_ktomok_img_gallery);

-- 3) 확인 — 기대값: 0, 0, 1319
SELECT COUNT(*) FROM products WHERE image_url LIKE 'https://ktomok.com/%';
SELECT COUNT(*) FROM category_gallery WHERE image_url LIKE 'https://ktomok.com/%';
SELECT COUNT(*) FROM products WHERE image_url LIKE '/uploads/products/ktomok/%';

-- ── 되돌리기 (문제가 있을 때만) ──
-- UPDATE products p JOIN bak_20261207_ktomok_img_products b ON b.id = p.id
--    SET p.image_url = b.image_url, p.image_thumb_url = b.image_thumb_url;
-- UPDATE category_gallery g JOIN bak_20261207_ktomok_img_gallery b ON b.id = g.id
--    SET g.image_url = b.image_url;
