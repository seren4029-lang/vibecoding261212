<?php
// 관리자 API
//   GET  (로그인 불필요) : 로그인 여부
//   GET  ?resource=guestbook|reservations|settings (로그인 필요)
//   POST action = login | logout | guestbook.delete | guestbook.regenerate | guestbook.update_reply
//                 | reservations.set_status | reservations.delete | settings.save
// 로그인하지 않으면 관리 기능은 모두 401을 돌려준다.
declare(strict_types=1);
require __DIR__ . '/_common.php';
install_error_handlers();

const ADMIN_COOKIE      = 'hh_admin';
const ADMIN_TOKEN_TTL   = 28800;  // 8시간
const LOGIN_MAX_FAILS   = 5;
const LOGIN_LOCK_SECONDS = 900;   // 15분

// ---------- 로그인 상태: 서명된 쿠키 (서버에 세션 파일을 두지 않는다) ----------
function admin_secret(): string
{
    return hash('sha256', 'hogwarts-hotel-admin|' . env('ADMIN_PASSWORD', ''), true);
}

function admin_token(): string
{
    $exp = (string)(time() + ADMIN_TOKEN_TTL);
    return $exp . '.' . hash_hmac('sha256', $exp, admin_secret());
}

function admin_logged_in(): bool
{
    if (env('ADMIN_PASSWORD') === null) {
        return false;
    }
    $parts = explode('.', (string)($_COOKIE[ADMIN_COOKIE] ?? ''), 2);
    if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] < time()) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $parts[0], admin_secret()), $parts[1]);
}

function set_admin_cookie(string $value, int $expires): void
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie(ADMIN_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function require_admin(): void
{
    if (!admin_logged_in()) {
        json_error('관리자 로그인이 필요해요.', 401);
    }
}

// 다른 사이트의 폼이 몰래 요청을 보내는 것을 막는다. (JSON 요청은 브라우저가 다른 출처에서 막는다.)
function require_json_request(): void
{
    $ct = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== 0) {
        json_error('요청 형식이 올바르지 않아요.', 415);
    }
}

// ---------- 로그인 실패 잠금 (settings 표에 IP 해시별로 기록) ----------
function login_attempt_key(): string
{
    return 'lf:' . substr(ip_hash(), 0, 40);
}

function login_attempt_state(): array
{
    $raw = get_setting(login_attempt_key());
    $s = $raw === null ? null : json_decode($raw, true);
    return is_array($s) ? $s + ['n' => 0, 'until' => 0] : ['n' => 0, 'until' => 0];
}

function handle_login(array $body): void
{
    $state = login_attempt_state();
    if ($state['until'] > time()) {
        $min = (int)ceil(($state['until'] - time()) / 60);
        json_error("로그인 시도가 너무 많아요. {$min}분 뒤에 다시 해 주세요.", 429);
    }
    $expected = env('ADMIN_PASSWORD');
    if ($expected === null) {
        json_error('관리자 비밀번호가 서버에 설정되어 있지 않아요.', 503);
    }
    $given = (string)($body['password'] ?? '');
    // 길이가 달라도 같은 방식으로 비교하도록 해시끼리 비교한다.
    if (hash_equals(hash('sha256', $expected), hash('sha256', $given))) {
        delete_setting(login_attempt_key());
        set_admin_cookie(admin_token(), time() + ADMIN_TOKEN_TTL);
        json_response(['ok' => true, 'logged_in' => true]);
    }
    $fails = $state['n'] + 1;
    if ($fails >= LOGIN_MAX_FAILS) {
        set_setting(login_attempt_key(), json_encode(['n' => 0, 'until' => time() + LOGIN_LOCK_SECONDS]));
        json_error('로그인 시도가 너무 많아요. ' . (int)(LOGIN_LOCK_SECONDS / 60) . '분 뒤에 다시 해 주세요.', 429);
    }
    set_setting(login_attempt_key(), json_encode(['n' => $fails, 'until' => 0]));
    json_error('비밀번호가 맞지 않아요.', 401);
}

// ---------- 목록 ----------
function admin_guestbook_rows(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT id, name, message, reply, reply_model, created_at, replied_at FROM guestbook ORDER BY id DESC LIMIT 200'
    )->fetchAll();
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'name' => $r['name'], 'message' => $r['message'],
        'reply' => $r['reply'], 'reply_model' => $r['reply_model'],
        'created_at' => iso_time($r['created_at']), 'replied_at' => iso_time($r['replied_at']),
    ], $rows);
}

function admin_reservation_rows(PDO $pdo, array $q): array
{
    $where = [];
    $args  = [];
    if (isset($q['status']) && in_array($q['status'], RESERVATION_STATUSES, true)) {
        $where[] = 'status = ?';
        $args[]  = $q['status'];
    }
    if (isset($q['room']) && isset(HOUSES[$q['room']])) {
        $where[] = 'room = ?';
        $args[]  = $q['room'];
    }
    if (($from = parse_date($q['from'] ?? null)) !== null) {
        $where[] = 'check_out >= ?';
        $args[]  = $from->format('Y-m-d');
    }
    if (($to = parse_date($q['to'] ?? null)) !== null) {
        $where[] = 'check_in <= ?';
        $args[]  = $to->format('Y-m-d');
    }
    $sql = 'SELECT * FROM reservations' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
         . ' ORDER BY check_in DESC, id DESC LIMIT 200';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'code' => $r['code'], 'room' => $r['room'],
        'check_in' => $r['check_in'], 'check_out' => $r['check_out'], 'guests' => (int)$r['guests'],
        'name' => $r['name'], 'phone' => $r['phone'], 'note' => $r['note'], 'status' => $r['status'],
        'created_at' => iso_time($r['created_at']), 'cancelled_at' => iso_time($r['cancelled_at']),
    ], $st->fetchAll());
}

function admin_settings(): array
{
    $model = get_setting('ai_model', AI_MODELS[0]);
    return [
        'ai_model'       => in_array($model, AI_MODELS, true) ? $model : AI_MODELS[0],
        'models'         => AI_MODELS,
        'dobby_prompt'   => dobby_prompt(),
        'default_prompt' => DEFAULT_DOBBY_PROMPT,
    ];
}

function body_id(array $body): int
{
    $id = $body['id'] ?? null;
    if (!is_int($id) || $id < 1) {
        json_error('대상을 찾을 수 없어요.', 400);
    }
    return $id;
}

// ================= 라우팅 =================
$method = require_method('GET', 'POST');
$pdo = db();

if ($method === 'GET') {
    $resource = (string)($_GET['resource'] ?? '');
    if ($resource === '') {
        json_response(['ok' => true, 'logged_in' => admin_logged_in()]);
    }
    require_admin();
    switch ($resource) {
        case 'guestbook':
            json_response(['ok' => true, 'items' => admin_guestbook_rows($pdo)]);
        case 'reservations':
            json_response(['ok' => true, 'items' => admin_reservation_rows($pdo, $_GET), 'rooms' => array_keys(HOUSES)]);
        case 'settings':
            json_response(['ok' => true] + admin_settings());
        default:
            json_error('알 수 없는 요청이에요.', 404);
    }
}

require_json_request();
$body   = read_json_body();
$action = (string)($body['action'] ?? '');

if ($action === 'login') {
    handle_login($body);
}
if ($action === 'logout') {
    set_admin_cookie('', time() - 3600);
    json_response(['ok' => true, 'logged_in' => false]);
}

require_admin();

switch ($action) {
    case 'guestbook.delete':
        $st = $pdo->prepare('DELETE FROM guestbook WHERE id = ?');
        $st->execute([body_id($body)]);
        json_response(['ok' => true]);

    case 'guestbook.regenerate':
        $id = body_id($body);
        $st = $pdo->prepare('SELECT name, message FROM guestbook WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row === false) {
            json_error('글을 찾을 수 없어요.', 404);
        }
        @set_time_limit(AI_TOTAL_SECONDS + 15);
        [$reply, $model] = generate_dobby_reply($row['name'], $row['message']);
        if ($reply === null) {
            json_error('도비가 답장을 만들지 못했어요. 잠시 뒤에 다시 시도해 주세요.', 502);
        }
        $st = $pdo->prepare('UPDATE guestbook SET reply = ?, reply_model = ?, replied_at = now() WHERE id = ?');
        $st->execute([$reply, $model, $id]);
        json_response(['ok' => true, 'reply' => $reply, 'reply_model' => $model]);

    case 'guestbook.update_reply':
        $id = body_id($body);
        $reply = clean_text($body['reply'] ?? '');
        if (text_len($reply) > 1000) {
            json_error('답글은 1000자까지 적을 수 있어요.', 400);
        }
        if ($reply === '') { // 비우면 답글을 지운다.
            $st = $pdo->prepare('UPDATE guestbook SET reply = NULL, reply_model = NULL, replied_at = NULL WHERE id = ?');
            $st->execute([$id]);
        } else {
            $st = $pdo->prepare("UPDATE guestbook SET reply = ?, reply_model = '직접 작성', replied_at = now() WHERE id = ?");
            $st->execute([$reply, $id]);
        }
        json_response(['ok' => true]);

    case 'reservations.set_status':
        $id = body_id($body);
        $status = (string)($body['status'] ?? '');
        if (!in_array($status, RESERVATION_STATUSES, true)) {
            json_error('상태 값이 올바르지 않아요.', 400);
        }
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM reservations WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $r = $st->fetch();
            if ($r === false) {
                $pdo->rollBack();
                json_error('예약을 찾을 수 없어요.', 404);
            }
            // 취소했던 예약을 되살릴 때는 그 사이에 방이 찼는지 다시 본다.
            if ($r['status'] === '취소' && $status !== '취소') {
                lock_room($pdo, $r['room']);
                if (count_overlapping($pdo, $r['room'], $r['check_in'], $r['check_out'], (int)$r['id']) >= HOUSES[$r['room']]['rooms']) {
                    $pdo->rollBack();
                    json_error('그 기간에는 이미 방이 다 찼어서 되살릴 수 없어요.', 409);
                }
            }
            $st = $pdo->prepare(
                'UPDATE reservations SET status = ?, cancelled_at = CASE WHEN ? = \'취소\' THEN COALESCE(cancelled_at, now()) ELSE NULL END WHERE id = ?'
            );
            $st->execute([$status, $status, $id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        json_response(['ok' => true]);

    case 'reservations.delete':
        $st = $pdo->prepare('DELETE FROM reservations WHERE id = ?');
        $st->execute([body_id($body)]);
        json_response(['ok' => true]);

    case 'settings.save':
        $model = (string)($body['ai_model'] ?? '');
        if (!in_array($model, AI_MODELS, true)) {
            json_error('고를 수 없는 모델이에요.', 400);
        }
        $prompt = clean_text($body['dobby_prompt'] ?? '');
        if (text_len($prompt) > 2000) {
            json_error('도비 프롬프트는 2000자까지 적을 수 있어요.', 400);
        }
        set_setting('ai_model', $model);
        if ($prompt === '' || $prompt === trim(DEFAULT_DOBBY_PROMPT)) {
            delete_setting('dobby_prompt'); // 비우면 기본 프롬프트로 돌아간다.
        } else {
            set_setting('dobby_prompt', $prompt);
        }
        json_response(['ok' => true] + admin_settings());

    default:
        json_error('알 수 없는 요청이에요.', 400);
}
