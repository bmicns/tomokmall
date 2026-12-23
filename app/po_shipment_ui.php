<?php
declare(strict_types=1);
/**
 * 직원 견적 상세의 '발주서'·'송장' 구역 + 작성 창·전송 내역 창(시안 '직원 견적 상세 — 발주서·송장(After)', 12-14 확정)
 * public/staff/estimate-detail.php 에서 pos_render_sections() 를 부른다. 저장은 /api/staff/po-shipment.php
 * 값은 간격 가이드(2·4·8·12·16·24…)·버튼 32/40·모서리 4/8 — 마우스 올림은 배경만 약간 바뀜(frontend-ui 8장)
 */

require_once __DIR__ . '/po_shipment.php';
require_once __DIR__ . '/po_fax.php';

/** 구역 두 개(발주서·송장) + 창 + 스크립트. 표가 없으면 아무것도 그리지 않는다 */
function pos_render_sections(array $estimate): void
{
    if (!pos_schema_ready()) { return; }
    $h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
    $eid = (int) $estimate['id'];
    $open = pos_estimate_open($estimate);
    $groups = pos_estimate_groups($eid);
    $carriers = pos_carriers();
    $site = (string) ($estimate['site_address'] ?? '');

    // 화면·창에서 쓰는 묶음 데이터(JSON)
    $data = [];
    foreach ($groups as $g) {
        $v = $g['vendor'];
        $po = $g['po'];
        $sh = $g['ship'];
        $prices = [];
        foreach (($po['items'] ?? []) as $pi) { $prices[(int) $pi['estimate_item_id']] = (int) $pi['purchase_unit_price']; }
        $data[] = [
            'key' => $g['key'], 'vendorId' => $v ? (int) $v['id'] : 0, 'name' => $v ? (string) $v['name'] : '업체 정보 없음',
            'addr' => $v ? (string) ($v['address'] ?? '') : '', 'kg' => $g['kg'],
            'items' => array_map(fn($x) => ['id' => $x['estimate_item_id'], 'name' => $x['name'], 'spec' => $x['spec'], 'unit' => $x['unit'], 'qty' => $x['qty'], 'price' => $prices[$x['estimate_item_id']] ?? null], $g['items']),
            'po' => $po ? ['id' => (int) $po['id'], 'out' => pos_dt_input($po['out_requested_at']), 'in' => pos_dt_input($po['delivery_at']), 'memo' => (string) ($po['request_memo'] ?? '')] : null,
            'ship' => $sh ? ['id' => (int) $sh['id'], 'carrier' => (int) $sh['carrier_id'], 'to' => (string) ($sh['unload_address'] ?? ''), 'up' => pos_dt_input($sh['load_at']), 'dn' => pos_dt_input($sh['unload_at']),
                'veh' => $sh['vehicles'], 'fee' => (int) $sh['confirmed_freight'], 'memo' => (string) ($sh['request_memo'] ?? ''),
                'lm' => pos_handling_split($sh['load_method'] ?? null), 'um' => pos_handling_split($sh['unload_method'] ?? null)] : null,
            'guessVeh' => pos_guess_vehicles($g['kg']),
            'poDefaultIn' => pos_dt_input($estimate['requested_delivery_at'] ?? null),
        ];
    }
    $closedNote = $open ? '' : '견적이 완료된 뒤에 작성할 수 있습니다.';
    $dots = '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><circle cx="3" cy="8" r="1.5" fill="currentColor"/><circle cx="8" cy="8" r="1.5" fill="currentColor"/><circle cx="13" cy="8" r="1.5" fill="currentColor"/></svg>';
    // 진행 = 마지막 전송 결과. 결과를 기다리는 전송이 있으면 화면을 열 때 바로빌에 한 번 물어 갱신(12-16 — 전송 내역 창을 열어야만 바뀌던 문제)
    $stText = function (string $type, ?array $d): string {
        if ($d && ($d['status'] ?? '') === 'SENT') { pos_fax_refresh($type, (int) $d['id']); }
        return pos_progress_text($d, $d ? pos_last_send_result($type, (int) $d['id']) : null);
    };
    ?>
<style>
.pos .tb{width:100%;border-collapse:collapse;font-size:12px;table-layout:fixed}
.pos .tb th{background:#f8f9fb;height:40px;padding:0 8px;text-align:left;font-weight:600;color:#555;border-bottom:1px solid #E5E5E5;white-space:nowrap}
.pos .tb td{padding:8px;border-bottom:1px solid #E5E5E5;vertical-align:middle;line-height:1.4;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;text-align:left}
.pos .tb tr:last-child td{border-bottom:none}
.pos .tb th:first-child,.pos .tb td:first-child{padding-left:16px}
.pos .tb th:last-child,.pos .tb td:last-child{padding-right:16px}
.pos .tb td.act{text-align:right;padding-left:0;overflow:visible}
.pos .card.ov-v{overflow:visible}
.pos .card.ov-v .tb th:first-child{border-top-left-radius:8px}
.pos .card.ov-v .tb th:last-child{border-top-right-radius:8px}
.pos .b{font-weight:600}
.pos .mut{color:#888}
.pos .note{font-size:12px;color:#888;margin:0 0 8px}
.pos-btn{height:32px;padding:0 12px;border-radius:4px;font-size:12px;font-weight:600;font-family:inherit;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap}
.pos-btn.pri{background:#003580;color:#fff;border:none}
.pos-btn.pri:hover{background:#002460}
.pos-btn.sec{background:#fff;color:#444;border:1px solid #DDDDDD}
.pos-btn.sec:hover{background:#f5f5f5}
.pos-btn:disabled{background:#f5f5f5;color:#aaa;border:1px solid #DDDDDD;cursor:default}
.pos .acts{display:flex;justify-content:flex-end;align-items:center;gap:8px}
.pos .mph{display:inline-block;width:32px;height:32px}
.pos .more{position:relative}
.pos .mbtn{width:32px;height:32px;border:1px solid #DDDDDD;background:#fff;border-radius:4px;display:flex;align-items:center;justify-content:center;cursor:pointer;color:#444;padding:0}
.pos .mbtn:hover{background:#f5f5f5}
.pos .menu{position:fixed;min-width:120px;background:#fff;border:1px solid #DDDDDD;box-shadow:0 4px 12px rgba(0,0,0,.08);z-index:5;padding:4px 0}
.pos .menu[hidden]{display:none}
.pos .menu button,.pos .menu a{display:block;width:100%;height:40px;line-height:40px;padding:0 16px;border:none;background:none;font-family:inherit;font-size:13px;color:#1a2035;text-align:left;cursor:pointer;text-decoration:none;white-space:nowrap}
.pos .menu button:hover,.pos .menu a:hover{background:#f5f5f5}
/* 창 */
.pos-ov{position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;justify-content:center;align-items:flex-start;padding:96px 16px 16px;z-index:1000;overflow-y:auto}
.pos-ov[hidden]{display:none}
.pos-md{width:640px;max-width:100%;background:#fff;border-radius:8px;overflow:hidden}
.pos-md-h{display:flex;justify-content:space-between;align-items:center;padding:16px 24px;border-bottom:1px solid #E5E5E5}
.pos-md-t{font-size:16px;font-weight:700;line-height:1.3}
.pos-md-x{width:32px;height:32px;border:none;background:none;font-size:20px;color:#888;cursor:pointer;border-radius:50%;padding:0}
.pos-md-x:hover{background:#f5f5f5}
.pos-md-b{padding:24px}
.pos-md-b.lg{padding:8px 0}
.pos-md-b.lg .tb th:first-child,.pos-md-b.lg .tb td:first-child{padding-left:24px}
.pos-md-b.lg .tb th:last-child,.pos-md-b.lg .tb td:last-child{padding-right:24px}
.pos-md-f{display:flex;justify-content:flex-end;gap:8px;padding:16px 24px;border-top:1px solid #E5E5E5}
.pos-md-f .pos-btn{height:40px;min-width:96px;padding:0 16px;font-size:13px}
.pos-err{color:#C0392B;font-size:12px;margin-top:12px}
.pos-err:empty{display:none}
.pos .fg{display:grid;grid-template-columns:1fr 1fr;gap:16px 12px}
.pos .ff{display:flex;flex-direction:column;gap:8px;min-width:0}
.pos .ff label,.pos .ff .lbl{font-size:12px;color:#666;line-height:1}
.pos .ff input,.pos .ff select,.pos .ff textarea{height:40px;border:1px solid #DDDDDD;border-radius:4px;padding:0 12px;font-size:13px;font-family:inherit;outline:none;background:#fff;color:#1a2035;width:100%}
.pos .ff textarea{height:64px;padding:8px 12px;resize:none;line-height:1.5}
.pos .ff input:focus,.pos .ff select:focus,.pos .ff textarea:focus{border-color:#003580}
.pos .ff input[readonly]{background:#F5F5F5;color:#444;cursor:default}
.pos .ff input[readonly]:focus{border-color:#DDDDDD}
.pos .ff .ro{font-size:13px;font-weight:600;line-height:1.4}
.pos .ff select{appearance:none;-webkit-appearance:none;padding-right:36px;background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 16 16'%3E%3Cpath d='M4 6l4 4 4-4' fill='none' stroke='%23444' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") no-repeat right 12px center/16px 16px}
.pos .span2{grid-column:span 2}
.pos .vh,.pos .vrow{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.pos .vcnt{display:flex;gap:8px}
.pos .vdel{flex:none;width:40px;height:40px;border:1px solid #DDDDDD;background:#fff;border-radius:4px;color:#888;font-size:16px;font-family:inherit;cursor:pointer;padding:0}
.pos .vdel:hover{background:#f5f5f5}
.pos .vadd{align-self:flex-start;height:32px;padding:0 12px;border:1px solid #DDDDDD;background:#fff;border-radius:4px;font-size:12px;font-weight:600;color:#444;font-family:inherit;cursor:pointer}
.pos .vadd:hover{background:#f5f5f5}
.pos .fi{border:1px solid #DDDDDD;border-radius:8px;overflow:hidden;margin-top:24px}
.pos .fi .tb td{padding-top:4px;padding-bottom:4px}
.pos .fi .tb input{width:100%;max-width:120px;height:26px;border:1px solid #DDDDDD;border-radius:4px;padding:0 8px;font-size:12px;font-family:inherit;outline:none;text-align:right}
.pos .fi .tb input:focus{border-color:#003580}
.pos .fsum{display:flex;justify-content:flex-end;align-items:baseline;gap:24px;font-size:13px;line-height:1.3;color:#888;margin-top:12px}
.pos .fsum .tot b{font-size:16px;font-weight:700;color:#003580;margin-left:8px}
.pos .res{display:inline-flex;align-items:center;gap:4px}
.pos .res.ok{color:#27AE60}
.pos .res.ng{color:#C0392B}
.pos .res.wait{color:#888}
@media(max-width:800px){.pos .fg,.pos .vh,.pos .vrow{grid-template-columns:1fr}.pos .span2{grid-column:auto}.pos-md-b{padding:16px}}
</style>
<div class="pos">
    <div class="est-section">
        <div class="est-section-title">발주서</div>
        <?php if ($closedNote): ?><p class="note"><?= $h($closedNote) ?></p><?php endif; ?>
        <div class="card ov-v" style="overflow-x:auto">
            <table class="tb">
                <thead><tr><th style="width:112px">납품업체</th><th style="width:115px">품목</th><th style="width:62px">수량</th><th style="width:117px">발주 번호</th><th style="width:114px">출고 요청</th><th style="width:102px">발주 금액</th><th style="width:85px">진행</th><th style="width:129px"></th></tr></thead>
                <tbody>
                <?php foreach ($groups as $i => $g): $po = $g['po']; $it = $g['items']; ?>
                <tr>
                    <td class="b"><?= $h($g['vendor']['name'] ?? '업체 정보 없음') ?></td>
                    <td title="<?= $h(implode(', ', array_column($it, 'name'))) ?>"><?= $h($it[0]['name'] . (count($it) > 1 ? ' 외 ' . (count($it) - 1) . '건' : '')) ?></td>
                    <td><?= number_format($g['qty']) ?><?= $h(count($it) === 1 ? $it[0]['unit'] : '') ?></td>
                    <td><?= $po ? $h($po['po_no']) : '-' ?></td>
                    <td><?= $po && $po['out_requested_at'] ? $h(date('m/d H:i', strtotime($po['out_requested_at']))) : '-' ?></td>
                    <td><?= $po ? pos_won((int) $po['supply_amount'] + (int) $po['vat_amount']) : '-' ?></td>
                    <td<?= $po ? ' id="pos-st-PO-' . (int) $po['id'] . '"' : '' ?>><?= $stText('PO', $po) ?></td>
                    <td class="act"><div class="acts">
                    <?php if (!$g['vendor']): ?>
                        <span class="mut">업체 확인 필요</span>
                    <?php elseif (!$po): ?>
                        <button type="button" class="pos-btn pri" onclick="posOpenPo(<?= $i ?>)" <?= $open ? '' : 'disabled' ?>>작성하기</button><span class="mph"></span>
                    <?php else: ?>
                        <?php if ($po['status'] === 'SENT'): ?>
                        <button type="button" class="pos-btn sec" onclick="posLogs('PO', <?= (int) $po['id'] ?>, <?= $i ?>)">전송 내역</button>
                        <?php else: ?>
                        <button type="button" class="pos-btn pri" onclick="posSend('PO', <?= (int) $po['id'] ?>)">전송하기</button>
                        <?php endif; ?>
                        <div class="more"><button type="button" class="mbtn" aria-label="더보기" aria-haspopup="menu" onclick="posMenu(this)"><?= $dots ?></button>
                            <div class="menu" role="menu" hidden><button type="button" role="menuitem" onclick="posOpenPo(<?= $i ?>)" <?= $open ? '' : 'disabled' ?>>수정</button><a role="menuitem" href="/staff/po-doc.php?type=PO&amp;id=<?= (int) $po['id'] ?>" target="_blank" rel="noopener">상세보기</a></div></div>
                    <?php endif; ?>
                    </div></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="est-section">
        <div class="est-section-title">송장</div>
        <?php if ($open && !$carriers): ?><p class="note">등록된 운송업체가 없습니다. <a href="/staff/vendors.php?view=carriers">업체 관리</a>에서 먼저 등록해 주세요.</p><?php endif; ?>
        <div class="card ov-v" style="overflow-x:auto">
            <table class="tb">
                <thead><tr><th style="width:114px">납품업체</th><th style="width:98px">상차지</th><th style="width:98px">하차지</th><th style="width:124px">차량</th><th style="width:85px">운송업체</th><th style="width:104px">확정 운송비</th><th style="width:87px">진행</th><th style="width:126px"></th></tr></thead>
                <tbody>
                <?php foreach ($groups as $i => $g): $sh = $g['ship']; $v = $g['vendor']; ?>
                <tr>
                    <td class="b"><?= $h($v['name'] ?? '업체 정보 없음') ?></td>
                    <td><?= $h($v ? pos_short_place((string) ($v['address'] ?? '')) : '-') ?></td>
                    <td><?= $h(pos_short_place($sh ? (string) ($sh['unload_address'] ?? '') : $site)) ?></td>
                    <td><?= $h($sh ? pos_vehicles_text($sh['vehicles']) : pos_vehicles_text(pos_guess_vehicles($g['kg'])) . ' (예상)') ?></td>
                    <td><?= $sh ? $h($sh['carrier_name']) : '-' ?></td>
                    <td><?= $sh ? pos_won((int) $sh['confirmed_freight']) : '-' ?></td>
                    <td<?= $sh ? ' id="pos-st-SHIP-' . (int) $sh['id'] . '"' : '' ?>><?= $stText('SHIP', $sh) ?></td>
                    <td class="act"><div class="acts">
                    <?php if (!$v): ?>
                        <span class="mut">업체 확인 필요</span>
                    <?php elseif (!$sh): ?>
                        <button type="button" class="pos-btn pri" onclick="posOpenShip(<?= $i ?>)" <?= $open && $carriers ? '' : 'disabled' ?>>작성하기</button><span class="mph"></span>
                    <?php else: ?>
                        <?php if ($sh['status'] === 'SENT'): ?>
                        <button type="button" class="pos-btn sec" onclick="posLogs('SHIP', <?= (int) $sh['id'] ?>, <?= $i ?>)">전송 내역</button>
                        <?php else: ?>
                        <button type="button" class="pos-btn pri" onclick="posSend('SHIP', <?= (int) $sh['id'] ?>)">전송하기</button>
                        <?php endif; ?>
                        <div class="more"><button type="button" class="mbtn" aria-label="더보기" aria-haspopup="menu" onclick="posMenu(this)"><?= $dots ?></button>
                            <div class="menu" role="menu" hidden><button type="button" role="menuitem" onclick="posOpenShip(<?= $i ?>)" <?= $open ? '' : 'disabled' ?>>수정</button><a role="menuitem" href="/staff/po-doc.php?type=SHIP&amp;id=<?= (int) $sh['id'] ?>" target="_blank" rel="noopener">상세보기</a></div></div>
                    <?php endif; ?>
                    </div></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 발주서 작성 창 -->
    <div class="pos-ov" id="pos-po" hidden onclick="if(event.target===this)posClose()">
        <div class="pos-md" role="dialog" aria-modal="true" aria-labelledby="pos-po-t">
            <div class="pos-md-h"><div class="pos-md-t" id="pos-po-t"></div><button type="button" class="pos-md-x" aria-label="닫기" onclick="posClose()">×</button></div>
            <div class="pos-md-b">
                <div class="fg">
                    <div class="ff"><label for="po-out">출고 요청 일시</label><input id="po-out" type="datetime-local"></div>
                    <div class="ff"><label for="po-in">납품 예정 일시</label><input id="po-in" type="datetime-local"></div>
                    <div class="ff span2"><span class="lbl">납품 장소</span><div class="ro"><?= $h($site !== '' ? $site : '-') ?></div></div>
                </div>
                <div class="fi">
                    <table class="tb">
                        <thead><tr><th style="width:135px">품목명</th><th style="width:124px">규격</th><th style="width:69px">수량</th><th style="width:143px">매입 단가</th><th style="width:119px">공급가액</th></tr></thead>
                        <tbody id="po-lines"></tbody>
                    </table>
                </div>
                <div class="fsum"><span class="tot">합계(VAT 포함)<b id="po-sum">0원</b></span></div>
                <div class="ff" style="margin-top:24px"><label for="po-memo">요청사항</label><textarea id="po-memo" maxlength="2000"></textarea></div>
                <div class="pos-err" id="po-err" role="alert"></div>
            </div>
            <div class="pos-md-f"><button type="button" class="pos-btn sec" onclick="posClose()">취소</button><button type="button" class="pos-btn pri" id="po-save" onclick="posSavePo()">저장</button></div>
        </div>
    </div>

    <!-- 송장 작성 창 -->
    <div class="pos-ov" id="pos-sh" hidden onclick="if(event.target===this)posClose()">
        <div class="pos-md" role="dialog" aria-modal="true" aria-labelledby="pos-sh-t">
            <div class="pos-md-h"><div class="pos-md-t" id="pos-sh-t"></div><button type="button" class="pos-md-x" aria-label="닫기" onclick="posClose()">×</button></div>
            <div class="pos-md-b">
                <div class="fg">
                    <div class="ff"><label for="sh-car">운송업체</label><select id="sh-car"><option value="">선택</option><?php foreach ($carriers as $c): ?><option value="<?= (int) $c['id'] ?>"><?= $h($c['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="ff"><label for="sh-ven">납품업체</label><input id="sh-ven" type="text" readonly></div>
                    <div class="ff span2"><label for="sh-from">상차지</label><input id="sh-from" type="text" readonly></div>
                    <div class="ff span2"><label for="sh-to">하차지</label><input id="sh-to" type="text" maxlength="255"></div>
                    <div class="ff"><label for="sh-up">상차 일시</label><input id="sh-up" type="datetime-local"></div>
                    <div class="ff"><label for="sh-dn">하차 일시</label><input id="sh-dn" type="datetime-local"></div>
                    <div class="ff"><label for="sh-lm">상차 방법</label><select id="sh-lm" data-eq="sh-le"><option value="">미정</option><?php foreach (POS_HANDLING_METHODS as $m): ?><option><?= $h($m) ?></option><?php endforeach; ?></select></div>
                    <div class="ff"><label for="sh-le">장비 준비</label><select id="sh-le"><?php foreach (POS_HANDLING_EQUIP as $e): ?><option><?= $h($e) ?></option><?php endforeach; ?></select></div>
                    <div class="ff"><label for="sh-um">하차 방법</label><select id="sh-um" data-eq="sh-ue"><option value="">미정</option><?php foreach (POS_HANDLING_METHODS as $m): ?><option><?= $h($m) ?></option><?php endforeach; ?></select></div>
                    <div class="ff"><label for="sh-ue">장비 준비</label><select id="sh-ue"><?php foreach (POS_HANDLING_EQUIP as $e): ?><option><?= $h($e) ?></option><?php endforeach; ?></select></div>
                    <div class="ff span2"><div class="vh"><span class="lbl">차량</span><span class="lbl">대수</span></div>
                        <div id="sh-vehs" style="display:flex;flex-direction:column;gap:8px"></div>
                        <button type="button" class="vadd" onclick="posAddVeh()">+ 차량 추가</button></div>
                    <div class="ff"><label for="sh-kg">총중량</label><input id="sh-kg" type="text" readonly></div>
                    <div class="ff"><label for="sh-fee">확정 운송비 (부가세 별도)</label><input id="sh-fee" type="text" inputmode="numeric"></div>
                    <div class="ff span2"><label for="sh-memo">특이사항</label><textarea id="sh-memo" maxlength="2000"></textarea></div>
                </div>
                <div class="pos-err" id="sh-err" role="alert"></div>
            </div>
            <div class="pos-md-f"><button type="button" class="pos-btn sec" onclick="posClose()">취소</button><button type="button" class="pos-btn pri" id="sh-save" onclick="posSaveShip()">저장</button></div>
        </div>
    </div>

    <!-- 전송 내역 창 -->
    <div class="pos-ov" id="pos-log" hidden onclick="if(event.target===this)posClose()">
        <div class="pos-md" role="dialog" aria-modal="true" aria-labelledby="pos-log-t">
            <div class="pos-md-h"><div class="pos-md-t" id="pos-log-t"></div><button type="button" class="pos-md-x" aria-label="닫기" onclick="posClose()">×</button></div>
            <div class="pos-md-b lg">
                <table class="tb">
                    <thead><tr><th style="width:240px">전송 일시</th><th style="width:160px">전송 방식</th><th>전송 결과</th></tr></thead>
                    <tbody id="pos-log-rows"></tbody>
                </table>
            </div>
            <div class="pos-md-f"><button type="button" class="pos-btn sec" onclick="posClose()">닫기</button></div>
        </div>
    </div>
</div>
<script>
(function () {
    const EID = <?= $eid ?>;
    const G = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const TYPES = <?= json_encode(pos_vehicle_types(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const SITE = <?= json_encode($site, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const won = (n) => (Math.round(n) || 0).toLocaleString() + '원';
    // 금액 칸: 입력하는 동안 천 단위 쉼표 자동(커서 앞 숫자 개수로 자리 유지) — 발주서 매입 단가·확정 운송비(마스터님 12-16)
    function moneyFmt(el) {
        const v = el.value, pos = el.selectionStart == null ? v.length : el.selectionStart;
        const before = v.slice(0, pos).replace(/\D/g, '').length;
        const d = v.replace(/\D/g, '').replace(/^0+(?=\d)/, '');
        const out = d ? Number(d).toLocaleString() : '';
        if (out === v) { return; }
        el.value = out;
        let i = 0, k = 0;
        while (i < out.length && k < before) { if (/\d/.test(out[i])) { k++; } i++; }
        try { el.setSelectionRange(i, i); } catch (e) {}
    }
    const num = (s) => parseInt(String(s).replace(/[^0-9]/g, ''), 10) || 0;
    let cur = null, lastFocus = null;
    const $ = (id) => document.getElementById(id);

    async function post(body) {
        const r = await fetch('/api/staff/po-shipment.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ estimate_id: EID }, body)) });
        return r.json().catch(() => null);
    }
    function show(id) {
        lastFocus = document.activeElement;
        document.querySelectorAll('.pos-ov').forEach((o) => { o.hidden = o.id !== id; });
        const f = $(id).querySelector('select, input:not([readonly]), textarea, button');
        if (f) f.focus();
    }
    window.posClose = function () {
        document.querySelectorAll('.pos-ov').forEach((o) => { o.hidden = true; });
        if (lastFocus) lastFocus.focus();
    };
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { posClose(); closeMenus(); } });
    function closeMenus(except) { document.querySelectorAll('.pos .menu').forEach((m) => { if (m !== except) m.hidden = true; }); }
    // 더보기 메뉴: 표 상자(가로 스크롤) 안에 갇혀 스크롤이 생기지 않게 화면 기준으로 버튼 아래(공간이 없으면 위)에 띄움(마스터님 12-16)
    window.posMenu = function (btn) {
        const m = btn.nextElementSibling;
        closeMenus(m);
        m.hidden = !m.hidden;
        if (m.hidden) { return; }
        const r = btn.getBoundingClientRect();
        m.style.right = (document.documentElement.clientWidth - r.right) + 'px';
        const below = r.bottom + 4;
        m.style.top = (below + m.offsetHeight > window.innerHeight - 8 ? Math.max(8, r.top - 4 - m.offsetHeight) : below) + 'px';
    };
    document.addEventListener('click', (e) => { if (!e.target.closest('.pos .more')) closeMenus(); });
    window.addEventListener('scroll', () => closeMenus(), { passive: true, capture: true });
    window.addEventListener('resize', () => closeMenus());

    // ── 발주서 ──
    function poSum() {
        let s = 0;
        cur.items.forEach((it) => {
            const p = num($('po-p-' + it.id).value);
            const line = p * it.qty;
            s += line;
            $('po-a-' + it.id).textContent = won(line);
        });
        $('po-sum').textContent = won(s + Math.round(s * 0.1));
    }
    window.posOpenPo = function (i) {
        closeMenus();
        cur = G[i];
        const p = cur.po || {};
        $('pos-po-t').textContent = cur.name + ' 발주서';
        $('po-out').value = p.out || '';
        $('po-in').value = p.in || cur.poDefaultIn || '';
        $('po-memo').value = p.memo || '';
        $('po-err').textContent = '';
        $('po-lines').innerHTML = cur.items.map((it) =>
            '<tr><td class="b" title="' + esc(it.name) + '">' + esc(it.name) + '</td><td class="mut" title="' + esc(it.spec) + '">' + esc(it.spec) + '</td><td>'
            + it.qty.toLocaleString() + esc(it.unit) + '</td><td><input type="text" inputmode="numeric" id="po-p-' + it.id + '" aria-label="' + esc(it.name) + ' 매입 단가" value="'
            + (it.price != null ? it.price.toLocaleString() : '') + '"></td><td class="b" id="po-a-' + it.id + '">0원</td></tr>').join('');
        cur.items.forEach((it) => $('po-p-' + it.id).addEventListener('input', (e) => { moneyFmt(e.target); poSum(); }));
        poSum();
        show('pos-po');
    };
    window.posSavePo = async function () {
        const prices = {};
        let empty = false;
        cur.items.forEach((it) => { const v = $('po-p-' + it.id).value.trim(); if (v === '') empty = true; prices[it.id] = num(v); });
        if (empty) { $('po-err').textContent = '매입 단가를 입력해 주세요.'; return; }
        $('po-save').disabled = true;
        const d = await post({ action: 'save_po', vendor_id: cur.vendorId, out_at: $('po-out').value, delivery_at: $('po-in').value, memo: $('po-memo').value, prices });
        $('po-save').disabled = false;
        if (d && d.ok) { location.reload(); return; }
        $('po-err').textContent = (d && d.error) || '저장하지 못했습니다. 잠시 후 다시 시도해 주세요.';
    };

    // ── 송장 ──
    let vehs = [];
    function drawVehs() {
        $('sh-vehs').innerHTML = vehs.map((x, i) =>
            '<div class="vrow"><select aria-label="차량" data-i="' + i + '" class="vt">' + TYPES.map((t) => '<option' + (t === x.type ? ' selected' : '') + '>' + esc(t) + '</option>').join('')
            + '</select><div class="vcnt"><input type="text" inputmode="numeric" aria-label="대수" data-i="' + i + '" class="vc" value="' + x.count + '">'
            + (vehs.length > 1 ? '<button type="button" class="vdel" aria-label="차량 삭제" data-i="' + i + '">×</button>' : '') + '</div></div>').join('');
        $('sh-vehs').querySelectorAll('.vt').forEach((s) => s.addEventListener('change', () => { vehs[+s.dataset.i].type = s.value; }));
        $('sh-vehs').querySelectorAll('.vc').forEach((s) => s.addEventListener('input', () => { s.value = s.value.replace(/[^0-9]/g, ''); vehs[+s.dataset.i].count = parseInt(s.value, 10) || 1; }));
        $('sh-vehs').querySelectorAll('.vdel').forEach((b) => b.addEventListener('click', () => { vehs.splice(+b.dataset.i, 1); drawVehs(); }));
    }
    window.posAddVeh = function () { vehs.push({ type: TYPES[0], count: 1 }); drawVehs(); };
    window.posOpenShip = function (i) {
        closeMenus();
        cur = G[i];
        const s = cur.ship || {};
        $('pos-sh-t').textContent = cur.name + ' 상차 송장';
        $('sh-car').value = s.carrier ? String(s.carrier) : '';
        $('sh-ven').value = cur.name;
        $('sh-from').value = cur.addr || '-';
        $('sh-to').value = s.to || SITE;
        $('sh-up').value = s.up || (cur.po && cur.po.out) || '';
        $('sh-dn').value = s.dn || (cur.po && cur.po.in) || '';
        $('sh-kg').value = cur.kg.toLocaleString() + 'kg';
        $('sh-fee').value = s.fee ? s.fee.toLocaleString() : '';
        $('sh-memo').value = s.memo || '';
        setHandling('sh-lm', s.lm); setHandling('sh-um', s.um);
        $('sh-err').textContent = '';
        vehs = JSON.parse(JSON.stringify(s.veh && s.veh.length ? s.veh : cur.guessVeh));
        drawVehs();
        show('pos-sh');
    };
    // 상차·하차 방법(12-15): 방법을 고르면 옆 '장비 준비' 목록이 바로 열림(운반비 지역 고르기와 같은 흐름). '미정' = 빈 값(배송의뢰서에 줄 없음)
    function handlingMethod(id) { return $(id).value; }
    function setHandling(id, v) {
        const sel = $(id), m = (v && v[0]) || '';
        sel.value = [...sel.options].some((o) => o.value === m) ? m : '';
        $(sel.dataset.eq).value = (v && v[1]) || '미정';
    }
    ['sh-lm', 'sh-um'].forEach((id) => $(id).addEventListener('change', () => {
        const sel = $(id), eq = $(sel.dataset.eq);
        if (sel.value === '') { return; }
        eq.focus();
        try { eq.showPicker(); } catch (e) { /* 목록을 열 수 없는 브라우저는 칸에 포커스만 */ }
    }));
    window.posSaveShip = async function () {
        if (!$('sh-car').value) { $('sh-err').textContent = '운송업체를 선택해 주세요.'; return; }
        if ($('sh-fee').value.trim() === '') { $('sh-err').textContent = '확정 운송비를 입력해 주세요.'; return; }
        $('sh-save').disabled = true;
        const d = await post({ action: 'save_ship', vendor_id: cur.vendorId, carrier_id: +$('sh-car').value, unload_address: $('sh-to').value,
            load_at: $('sh-up').value, unload_at: $('sh-dn').value, vehicles: vehs, fee: num($('sh-fee').value), memo: $('sh-memo').value,
            load_method: handlingMethod('sh-lm'), load_equip: $('sh-le').value, unload_method: handlingMethod('sh-um'), unload_equip: $('sh-ue').value });
        $('sh-save').disabled = false;
        if (d && d.ok) { location.reload(); return; }
        $('sh-err').textContent = (d && d.error) || '저장하지 못했습니다. 잠시 후 다시 시도해 주세요.';
    };
    $('sh-fee').addEventListener('input', (e) => moneyFmt(e.target));

    // ── 전송 ──
    const OK = '<svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="6.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M5.2 8.2l1.9 1.9 3.7-3.8" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    const NG = '<svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="6.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M5.8 5.8l4.4 4.4M10.2 5.8l-4.4 4.4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>';
    window.posLogs = async function (doc, id, i) {
        closeMenus();
        $('pos-log-t').textContent = G[i].name + ' ' + (doc === 'PO' ? '발주서' : '송장') + ' 전송 내역';
        $('pos-log-rows').innerHTML = '<tr><td colspan="3" class="mut">불러오는 중입니다.</td></tr>';
        show('pos-log');
        const d = await post({ action: 'logs', doc, id });
        if (!d || !d.ok) { $('pos-log-rows').innerHTML = '<tr><td colspan="3" class="mut">' + esc((d && d.error) || '불러오지 못했습니다.') + '</td></tr>'; return; }
        $('pos-log-rows').innerHTML = d.logs.length ? d.logs.map((l) => '<tr><td>' + esc(l.at) + '</td><td>' + esc(l.how) + '</td><td>'
            + (l.result === 'SUCCESS' ? '<span class="res ok">' + OK + '성공</span>' : l.result === 'FAIL' ? '<span class="res ng">' + NG + '실패' + (l.msg ? ' (' + esc(l.msg) + ')' : '') + '</span>' : '<span class="res wait">전송 중</span>')
            + '</td></tr>').join('') : '<tr><td colspan="3" class="mut">전송 내역이 없습니다.</td></tr>';
        // 표 '진행' 칸도 같은 결과로 맞춤
        const st = $('pos-st-' + doc + '-' + id);
        if (st && d.logs.length) { const r = d.logs[0].result; st.textContent = r === 'SUCCESS' ? '전송 완료' : r === 'FAIL' ? '전송 실패' : '전송 중'; }
    };
    window.posSend = async function (doc, id) {
        if (!confirm((doc === 'PO' ? '발주서' : '송장') + '를 팩스로 전송하시겠습니까?')) return;
        const d = await post({ action: 'send', doc, id });
        if (d && d.ok) { location.reload(); return; }
        alert((d && d.error) || '전송하지 못했습니다. 잠시 후 다시 시도해 주세요.');
    };
})();
</script>
    <?php
}
