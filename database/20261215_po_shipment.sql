-- 2026-12-15 발주서·송장(마스터님 12-11 B안 결정: 새 표 5개, 확정 시점 복사본 저장)
--   1) carriers              운송업체(업체 관리 '운송업체' 탭)
--   2) purchase_orders       발주서(견적 1건 × 납품업체 1곳 = 발주서 1장)
--   3) purchase_order_items  발주 품목(작성 시점 품명·규격·수량 복사 + 매입 단가)
--   4) shipments             송장(운송 1건, 차량 여러 대는 vehicles JSON)
--   5) doc_send_logs         발주서·송장 전송 기록(팩스 — 팝빌 접수번호·결과)
--
-- 가격 보호(P0-4): 기존 표·기존 가격 칸은 바꾸지 않는다. 새 가격 칸(매입 단가·발주 금액·확정 운송비)은
-- 새 표에만 둔다(P0-4-2, 마스터님 12-11 결정 카드). 가격 칸이 있는 기존 표(estimates)에는 외래키를 걸지 않는다
-- (P0-4-2 '가격 표의 외래키 추가' 금지 — estimate_id 는 일반 인덱스만). 업체 표(vendors)는 가격 칸이 없어 외래키를 둔다.
--
-- 실행: 운영 DB 는 마스터님 승인 후(phpMyAdmin 또는 원격 관리 화면 승인). 코드는 표가 없으면 발주서·송장 칸을 숨긴다.
-- 되돌리기(데이터 함께 지워짐 — 쓰기 전만):
--   DROP TABLE doc_send_logs; DROP TABLE shipments; DROP TABLE purchase_order_items; DROP TABLE purchase_orders; DROP TABLE carriers;

CREATE TABLE IF NOT EXISTS carriers (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(120) NOT NULL COMMENT '상호',
    contact     VARCHAR(80)  NULL     COMMENT '담당자',
    phone       VARCHAR(40)  NULL,
    fax         VARCHAR(40)  NULL,
    memo        VARCHAR(255) NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_carriers_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='운송업체';

CREATE TABLE IF NOT EXISTS purchase_orders (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    po_no             VARCHAR(20)  NOT NULL COMMENT '발주번호 YYYYMMDD-n',
    estimate_id       INT UNSIGNED NOT NULL,
    vendor_id         INT UNSIGNED NOT NULL,
    vendor_name       VARCHAR(120) NOT NULL COMMENT '작성 시점 업체명',
    vendor_contact    VARCHAR(80)  NULL,
    vendor_phone      VARCHAR(40)  NULL,
    vendor_fax        VARCHAR(40)  NULL,
    out_requested_at  DATETIME     NULL COMMENT '출고 요청 일시',
    delivery_at       DATETIME     NULL COMMENT '납품 예정 일시',
    delivery_place    VARCHAR(255) NULL COMMENT '납품 장소(현장 주소 복사)',
    request_memo      TEXT         NULL COMMENT '요청사항',
    supply_amount     BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '공급가액(매입 단가 × 수량 합)',
    vat_amount        BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '부가세',
    status            ENUM('WRITTEN','SENT','CANCELED') NOT NULL DEFAULT 'WRITTEN' COMMENT '작성 완료·전송 완료·취소',
    created_by        INT UNSIGNED NULL COMMENT '작성 직원 user_id',
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_po_no (po_no),
    INDEX idx_po_estimate (estimate_id),
    INDEX idx_po_vendor (vendor_id),
    CONSTRAINT fk_po_vendor   FOREIGN KEY (vendor_id)   REFERENCES vendors(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='발주서';

CREATE TABLE IF NOT EXISTS purchase_order_items (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    purchase_order_id    INT UNSIGNED NOT NULL,
    estimate_item_id     INT UNSIGNED NULL,
    product_id           INT UNSIGNED NULL,
    product_name         VARCHAR(255) NOT NULL COMMENT '작성 시점 품명',
    spec                 VARCHAR(255) NULL,
    unit                 VARCHAR(20)  NULL,
    quantity             INT UNSIGNED NOT NULL DEFAULT 0,
    purchase_unit_price  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '매입 단가(직원 입력)',
    line_amount          BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '금액',
    sort_order           SMALLINT     NOT NULL DEFAULT 0,
    INDEX idx_poi_po (purchase_order_id),
    CONSTRAINT fk_poi_po FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='발주 품목';

CREATE TABLE IF NOT EXISTS shipments (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ship_no            VARCHAR(20)  NOT NULL COMMENT '송장번호 YYYYMMDD-n',
    estimate_id        INT UNSIGNED NOT NULL,
    purchase_order_id  INT UNSIGNED NULL COMMENT '같은 납품업체 발주서',
    vendor_id          INT UNSIGNED NULL COMMENT '납품업체(상차지)',
    carrier_id         INT UNSIGNED NOT NULL,
    carrier_name       VARCHAR(120) NOT NULL COMMENT '작성 시점 운송업체명',
    carrier_contact    VARCHAR(80)  NULL,
    carrier_phone      VARCHAR(40)  NULL,
    carrier_fax        VARCHAR(40)  NULL,
    load_name          VARCHAR(120) NULL COMMENT '상차지 이름',
    load_address       VARCHAR(255) NULL,
    load_at            DATETIME     NULL COMMENT '상차 일시',
    load_contact       VARCHAR(80)  NULL,
    load_phone         VARCHAR(40)  NULL,
    unload_name        VARCHAR(120) NULL COMMENT '하차지 이름',
    unload_address     VARCHAR(255) NULL,
    unload_at          DATETIME     NULL COMMENT '하차 일시',
    unload_contact     VARCHAR(80)  NULL,
    unload_phone       VARCHAR(40)  NULL,
    vehicles           JSON         NULL COMMENT '차량 [{type,count,driver,plate,phone}]',
    total_weight_kg    INT UNSIGNED NOT NULL DEFAULT 0,
    confirmed_freight  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '확정 운송비(부가세 별도) — 운송업체에 주는 금액, estimates.shipping_fee 와 별개',
    load_method        VARCHAR(120) NULL,
    unload_method      VARCHAR(120) NULL,
    request_memo       TEXT         NULL COMMENT '특이사항·요청사항',
    status             ENUM('WRITTEN','SENT','CANCELED') NOT NULL DEFAULT 'WRITTEN',
    created_by         INT UNSIGNED NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ship_no (ship_no),
    INDEX idx_ship_estimate (estimate_id),
    INDEX idx_ship_po (purchase_order_id),
    CONSTRAINT fk_ship_po       FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id),
    CONSTRAINT fk_ship_carrier  FOREIGN KEY (carrier_id)        REFERENCES carriers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='송장';

CREATE TABLE IF NOT EXISTS doc_send_logs (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    doc_type        ENUM('PO','SHIP') NOT NULL COMMENT '발주서·송장',
    doc_id          INT UNSIGNED NOT NULL,
    method          ENUM('FAX') NOT NULL DEFAULT 'FAX',
    to_number       VARCHAR(40)  NOT NULL,
    receipt_num     VARCHAR(40)  NULL COMMENT '팝빌 접수번호',
    result          ENUM('REQUESTED','SUCCESS','FAIL') NOT NULL DEFAULT 'REQUESTED',
    result_code     VARCHAR(20)  NULL,
    result_message  VARCHAR(255) NULL,
    sent_by         INT UNSIGNED NULL,
    requested_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at    DATETIME     NULL,
    INDEX idx_dsl_doc (doc_type, doc_id),
    INDEX idx_dsl_result (result)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='발주서·송장 전송 기록';
