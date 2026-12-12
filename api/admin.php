<?php
// 관리자 API: 로그인 · 방명록/예약/설정 관리 (2단계에서 구현)
declare(strict_types=1);
require __DIR__ . '/_common.php';
install_error_handlers();

$method = require_method('GET', 'POST');
db(); // 접속과 표 생성을 확인한다.

// 뼈대 단계에서는 인증 전 상태만 돌려준다. 관리 기능은 모두 로그인 뒤에만 열린다.
if ($method === 'GET') {
    json_response(['ok' => true, 'endpoint' => 'admin', 'logged_in' => false]);
}

// TODO(2단계): POST — action=login | logout | guestbook.* | reservations.* | settings.*
//              로그인하지 않은 요청은 401
json_error('아직 준비 중이에요.', 501);
