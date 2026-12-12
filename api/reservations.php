<?php
// 예약 API (회원가입·로그인 없음. 예약번호 + 연락처가 열쇠)
//   GET  : 숙소 목록과 예약 규칙
//   POST : action = create | lookup | cancel
declare(strict_types=1);
require __DIR__ . '/_common.php';
install_error_handlers();

const NOT_FOUND_MESSAGE = '예약을 찾지 못했어요. 예약번호와 연락처를 다시 확인해 주세요.';

// 예약번호 + 연락처가 모두 맞는 예약만 돌려준다. 어느 쪽이 틀렸는지는 알려주지 않는다.
function find_reservation(PDO $pdo, array $body): ?array
{
    $code  = normalize_reservation_code($body['code'] ?? '');
    $phone = normalize_phone($body['phone'] ?? '');
    if (strlen($code) !== RESERVATION_CODE_LENGTH || $phone === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM reservations WHERE code = ? AND phone = ?');
    $st->execute([$code, $phone]);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

$method = require_method('GET', 'POST');
$pdo = db();

if ($method === 'GET') {
    $houses = [];
    foreach (HOUSES as $name => $h) {
        $houses[] = [
            'name' => $name, 'max_guests' => $h['max_guests'], 'image' => $h['image'], 'image_small' => $h['image_small'],
            'accent' => $h['accent'], 'motto' => $h['motto'], 'desc' => $h['desc'],
        ];
    }
    json_response([
        'ok'         => true,
        'houses'     => $houses,
        'check_in'   => CHECK_IN_TIME,
        'check_out'  => CHECK_OUT_TIME,
        'min_nights' => MIN_NIGHTS,
        'max_nights' => MAX_NIGHTS,
        'today'      => today_kst()->format('Y-m-d'),
    ]);
}

// ----- POST -----
$body   = read_json_body();
$action = (string)($body['action'] ?? '');

if ($action === 'create') {
    $room = (string)($body['room'] ?? '');
    if (!isset(HOUSES[$room])) {
        json_error('숙소를 골라 주세요.', 400);
    }
    $house = HOUSES[$room];

    $in  = parse_date($body['check_in'] ?? null);
    $out = parse_date($body['check_out'] ?? null);
    if ($in === null || $out === null) {
        json_error('체크인·체크아웃 날짜를 골라 주세요.', 400);
    }
    if ($in < today_kst()) {
        json_error('지난 날짜는 예약할 수 없어요.', 400);
    }
    $nights = (int)$in->diff($out)->format('%r%a');
    if ($nights < MIN_NIGHTS) {
        json_error('체크아웃은 체크인보다 늦어야 해요.', 400);
    }
    if ($nights > MAX_NIGHTS) {
        json_error('한 번에 최대 ' . MAX_NIGHTS . '박까지 예약할 수 있어요.', 400);
    }

    $guests = $body['guests'] ?? null;
    if (!is_int($guests) && !(is_string($guests) && ctype_digit($guests))) {
        json_error('인원을 숫자로 적어 주세요.', 400);
    }
    $guests = (int)$guests;
    if ($guests < 1 || $guests > $house['max_guests']) {
        json_error("한 객실에는 1~{$house['max_guests']}명까지 묵을 수 있어요.", 400);
    }

    $name = trim(str_replace("\n", ' ', clean_text($body['name'] ?? '')));
    if ($name === '' || text_len($name) > 30) {
        json_error('예약자 이름은 1~30자로 적어 주세요.', 400);
    }
    $phone = normalize_phone($body['phone'] ?? '');
    if (strlen($phone) < 9 || strlen($phone) > 12) {
        json_error('연락처를 숫자 9~12자리로 적어 주세요.', 400);
    }
    $note = clean_text($body['note'] ?? '');
    if (text_len($note) > 300) {
        json_error('요청사항은 300자까지 적을 수 있어요.', 400);
    }

    // 같은 IP에서 1시간에 RESERVATION_RATE_LIMIT건까지. (가짜 예약으로 방을 막는 것 방지)
    $hash = ip_hash();
    $st = $pdo->prepare("SELECT count(*) FROM reservations WHERE ip_hash = ? AND created_at > now() - interval '1 hour'");
    $st->execute([$hash]);
    if ((int)$st->fetchColumn() >= RESERVATION_RATE_LIMIT) {
        json_error('짧은 시간에 예약을 너무 많이 접수했어요. 잠시 뒤에 다시 해 주세요.', 429);
    }

    $inStr  = $in->format('Y-m-d');
    $outStr = $out->format('Y-m-d');
    $today  = today_kst()->format('Y-m-d');

    $pdo->beginTransaction();
    try {
        lock_room($pdo, $room); // 같은 숙소의 동시 예약을 한 줄로 세운다.

        if (count_overlapping($pdo, $room, $inStr, $outStr) >= $house['rooms']) {
            $pdo->rollBack();
            json_error('그 날짜에는 남은 방이 없어요. 다른 날짜나 다른 기숙사를 골라 주세요.', 409);
        }

        $st = $pdo->prepare(
            "SELECT count(*) FROM reservations WHERE phone = ? AND status <> '취소' AND check_out >= ?"
        );
        $st->execute([$phone, $today]);
        if ((int)$st->fetchColumn() >= MAX_ACTIVE_PER_PHONE) {
            $pdo->rollBack();
            json_error('같은 연락처로는 예약을 ' . MAX_ACTIVE_PER_PHONE . '건까지 접수할 수 있어요.', 429);
        }

        $exists = $pdo->prepare('SELECT 1 FROM reservations WHERE code = ?');
        do {
            $code = new_reservation_code();
            $exists->execute([$code]);
        } while ($exists->fetchColumn() !== false);

        $st = $pdo->prepare(
            'INSERT INTO reservations (code, room, check_in, check_out, guests, name, phone, note, ip_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING *'
        );
        $st->execute([$code, $room, $inStr, $outStr, $guests, $name, $phone, $note === '' ? null : $note, $hash]);
        $row = $st->fetch();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    json_response(['ok' => true, 'reservation' => reservation_public($row)], 201);
}

if ($action === 'lookup') {
    $row = find_reservation($pdo, $body);
    if ($row === null) {
        json_error(NOT_FOUND_MESSAGE, 404);
    }
    json_response(['ok' => true, 'reservation' => reservation_public($row)]);
}

if ($action === 'cancel') {
    $row = find_reservation($pdo, $body);
    if ($row === null) {
        json_error(NOT_FOUND_MESSAGE, 404);
    }
    if ($row['status'] === '취소') {
        json_error('이미 취소된 예약이에요.', 409);
    }
    if ($row['check_in'] < today_kst()->format('Y-m-d')) {
        json_error('체크인일이 지난 예약은 취소할 수 없어요.', 409);
    }
    $st = $pdo->prepare("UPDATE reservations SET status = '취소', cancelled_at = now() WHERE id = ? RETURNING *");
    $st->execute([$row['id']]);
    json_response(['ok' => true, 'reservation' => reservation_public($st->fetch())]);
}

json_error('알 수 없는 요청이에요.', 400);
