<?php
declare(strict_types=1);
/**
 * 회원가입 주소(/register.php) — 가입 창으로 보낸다.
 * 기업회원 가입은 사업자 확인(국세청)·사업장 주소를 거쳐야 해서(마스터님 12-18) 가입 화면을 사이트 공통 가입 창 하나로 둔다
 * (예전 이 페이지는 '기업회원 가입' 제목인데 개인회원으로 가입되던 별도 양식). ?signup=corporate → 가입 창 기업회원 탭.
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/auth.php';

redirect(is_logged_in() ? '/' : '/?signup=corporate');
