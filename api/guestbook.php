<?php
// 방명록 API: 목록 · 작성 · 도비 답글 생성 (2단계에서 구현)
declare(strict_types=1);
require __DIR__ . '/_common.php';
install_error_handlers();

$method = require_method('GET', 'POST');
db(); // 접속과 표 생성을 확인한다.

if ($method === 'GET') {
    json_response(['ok' => true, 'endpoint' => 'guestbook', 'items' => []]);
}

// TODO(2단계): POST — 입력 검증, 저장, OpenRouter 호출, 답글 저장
json_error('아직 준비 중이에요.', 501);
