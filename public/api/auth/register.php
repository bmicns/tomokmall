<?php
declare(strict_types=1);
/**
 * POST /api/auth/register.php
 * 기업회원 신규 가입
 *
 * 인증: 불필요
 * 검증: name/email/password 필수, company_name 선택,
 *       agree_terms·agree_privacy·age_14 = true 필수(이용약관·개인정보 처리방침 동의, 만 14세 이상 — 회원가입 2안, 사용자 결정 2026-11-30)
 *       전화번호·기본 배송지는 가입 때 받지 않는다(보내도 저장하지 않음 — 처리방침 제1조, 사용자 결정 2026-11-27).
 *       회원은 견적 요청·마이페이지에서 기본 연락처·배송지를 적는다.
 *       기업회원(마스터님 12-18): 1단계 사업자 확인(/api/auth/biz-verify.php — 국세청)을 통과한 세션만 가입,
 *       사업자등록번호·대표자명·개업일자는 세션의 확인 값으로 저장(브라우저 값 안 믿음), 상호명·사업장 주소(우편번호·주소 필수, 상세 선택) 필수.
 *       이미 가입한 기업회원은 확인을 받지 않는다(이 파일은 새 가입만).
 * 보안: password_hash(BCRYPT), email 중복 체크
 * 오류 응답: 입력 검증 실패·이메일 중복도 HTTP 200 + {"ok":false,"error":…}
 *           (닷홈 Apache 가 4xx 본문을 HTML 오류 페이지로 바꿔 JSON 문구가 사라짐 — quote.php 와 같은 방식)
 *           405(메서드)·503(DB 연결 실패)은 상태 코드 유지
 */

require __DIR__ . '/../../../app/bootstrap.php';
require __DIR__ . '/../../../app/biz_verify.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '허용되지 않는 메서드입니다.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true) ?? [];

$role           = trim((string) ($body['role']           ?? 'customer'));
$name           = trim((string) ($body['name']           ?? ''));
$email          = trim((string) ($body['email']          ?? ''));
$password       = (string) ($body['password']       ?? '');
$company_name   = trim((string) ($body['company_name']   ?? ''));
$biz_no         = biz_digits((string) ($body['biz_no'] ?? ''));
$biz_zip        = trim((string) ($body['biz_zip'] ?? ''));
$biz_address    = trim((string) ($body['biz_address'] ?? ''));
$biz_detail     = trim((string) ($body['biz_address_detail'] ?? ''));
$agreed         = ($body['agree_terms'] ?? false) === true
               && ($body['agree_privacy'] ?? false) === true
               && ($body['age_14'] ?? false) === true;

// ── 입력 검증 ──────────────────────────────────────────────
if (!$agreed) {
    echo json_encode(['ok' => false, 'error' => '필수 항목에 모두 동의해 주세요.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!in_array($role, ['customer', 'corporate'], true)) {
    echo json_encode(['ok' => false, 'error' => '회원 유형이 올바르지 않습니다.']);
    exit;
}
if ($name === '' || mb_strlen($name) > 80) {
    echo json_encode(['ok' => false, 'error' => '담당자명을 올바르게 입력해주세요. (1~80자)']);
    exit;
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 160) {
    echo json_encode(['ok' => false, 'error' => '이메일 형식이 올바르지 않습니다.']);
    exit;
}
if (mb_strlen($password) < 8 || mb_strlen($password) > 100) {
    echo json_encode(['ok' => false, 'error' => '비밀번호는 8자 이상 100자 이하로 입력해주세요.']);
    exit;
}
if ($company_name !== '' && mb_strlen($company_name) > 120) {
    echo json_encode(['ok' => false, 'error' => '회사명은 120자 이하로 입력해주세요.']);
    exit;
}

// ── 기업회원: 사업자 확인·상호명·사업장 주소 ─────────────────
$biz = null;
if ($role === 'corporate') {
    $biz = biz_verify_session($biz_no);
    if ($biz === null) {
        echo json_encode(['ok' => false, 'error' => '사업자 확인을 다시 진행해 주세요.', 'step' => 1], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($company_name === '') {
        echo json_encode(['ok' => false, 'error' => '상호명을 입력해 주세요.', 'step' => 1], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!preg_match('/^\d{5}$/', $biz_zip) || $biz_address === '' || mb_strlen($biz_address) > 255) {
        echo json_encode(['ok' => false, 'error' => '사업장 주소를 검색해 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (mb_strlen($biz_detail) > 255) {
        echo json_encode(['ok' => false, 'error' => '상세주소는 255자 이하로 입력해 주세요.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$pdo = db();
if (!$pdo) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => '서버 오류가 발생했습니다.']);
    exit;
}

// ── 이메일 중복 체크 ────────────────────────────────────────
$chk = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
$chk->execute(['email' => $email]);
if ($chk->fetch()) {
    echo json_encode(['ok' => false, 'error' => '이미 사용 중인 이메일입니다.']);
    exit;
}

// ── 회원 등록 ───────────────────────────────────────────────
$hash = password_hash($password, PASSWORD_BCRYPT);

if ($biz !== null) {
    $ins = $pdo->prepare(
        'INSERT INTO users (role, name, email, password_hash, company_name,
                            biz_no, biz_ceo_name, biz_open_date, biz_verified_at, biz_zip, biz_address, biz_address_detail,
                            is_active, created_at)
         VALUES (:role, :name, :email, :password_hash, :company_name,
                 :biz_no, :biz_ceo, :biz_open, FROM_UNIXTIME(:biz_at), :biz_zip, :biz_addr, :biz_detail,
                 1, NOW())'
    );
    $ins->execute([
        'role'          => $role,
        'name'          => $name,
        'email'         => $email,
        'password_hash' => $hash,
        'company_name'  => $company_name,
        'biz_no'        => $biz['b_no'],
        'biz_ceo'       => $biz['ceo'],
        'biz_open'      => biz_open_date_sql((string) $biz['open']),
        'biz_at'        => (int) $biz['at'],
        'biz_zip'       => $biz_zip,
        'biz_addr'      => $biz_address,
        'biz_detail'    => $biz_detail !== '' ? $biz_detail : null,
    ]);
    biz_verify_forget();
} else {
    $ins = $pdo->prepare(
        'INSERT INTO users (role, name, email, password_hash, company_name, is_active, created_at)
         VALUES (:role, :name, :email, :password_hash, :company_name, 1, NOW())'
    );
    $ins->execute([
        'role'          => $role,
        'name'          => $name,
        'email'         => $email,
        'password_hash' => $hash,
        'company_name'  => $company_name !== '' ? $company_name : null,
    ]);
}

echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
