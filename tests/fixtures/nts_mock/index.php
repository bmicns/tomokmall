<?php
declare(strict_types=1);
/**
 * 가짜 국세청 진위확인 API(tests/biz_join.test.php 전용, php -S 로 127.0.0.1 에서만).
 * 시안 프로토타입 시험 번호와 같은 결과: 220-81-11115 정상(대표자 홍길동·개업 20200101) / 104-81-22227 폐업 / 606-88-33331 휴업 /
 * 314-86-11114 불일치 / 123-45-67891 서버 오류(500)
 */
$in  = json_decode((string) file_get_contents('php://input'), true);
$biz = $in['businesses'][0] ?? [];
$no  = (string) ($biz['b_no'] ?? '');
if (($_GET['serviceKey'] ?? '') === '' || $no === '1234567891') {
    http_response_code(500);
    echo 'error';
    exit;
}
$row = ['b_no' => $no, 'valid' => '02', 'valid_msg' => '확인할 수 없습니다.', 'request_param' => $biz];
$st  = ['01' => '계속사업자', '02' => '휴업자', '03' => '폐업자'];
$map = ['2208111115' => '01', '1048122227' => '03', '6068833331' => '02'];
if (isset($map[$no]) && ($biz['p_nm'] ?? '') === '홍길동' && ($biz['start_dt'] ?? '') === '20200101') {
    $cd = $map[$no];
    $row = ['b_no' => $no, 'valid' => '01', 'request_param' => $biz,
        'status' => ['b_no' => $no, 'b_stt' => $st[$cd], 'b_stt_cd' => $cd, 'tax_type' => '부가가치세 일반과세자', 'tax_type_cd' => '01', 'end_dt' => $cd === '03' ? '20250630' : '']];
}
header('Content-Type: application/json');
echo json_encode(['status_code' => 'OK', 'request_cnt' => 1, 'valid_cnt' => $row['valid'] === '01' ? 1 : 0, 'data' => [$row]], JSON_UNESCAPED_UNICODE);
