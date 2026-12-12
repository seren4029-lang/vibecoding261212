<?php
// 예약 API: 숙소 정보 · 예약 생성 · 조회 · 취소 (2단계에서 구현)
declare(strict_types=1);
require __DIR__ . '/_common.php';
install_error_handlers();

$method = require_method('GET', 'POST');
db(); // 접속과 표 생성을 확인한다.

if ($method === 'GET') {
    $houses = [];
    foreach (HOUSES as $name => $h) {
        $houses[] = ['name' => $name, 'max_guests' => $h['max_guests'], 'image' => $h['image']];
    }
    json_response([
        'ok'        => true,
        'endpoint'  => 'reservations',
        'houses'    => $houses,
        'check_in'  => CHECK_IN_TIME,
        'check_out' => CHECK_OUT_TIME,
        'min_nights' => MIN_NIGHTS,
        'max_nights' => MAX_NIGHTS,
    ]);
}

// TODO(2단계): POST — action=create | lookup | cancel
json_error('아직 준비 중이에요.', 501);
