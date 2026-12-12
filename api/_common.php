<?php
// 공통 코드: 환경변수, JSON 응답, DB 접속, 표 자동 생성, 숙소 설정.
// 이 파일은 함수·상수만 정의하며 직접 호출되어도 아무것도 출력하지 않는다.

declare(strict_types=1);

date_default_timezone_set('Asia/Seoul');

// ---------- 숙소(기숙사) 설정 ----------
// 객실 수·최대 인원은 임시 기본값이다 (NOTES.md 참고). 확정되면 여기만 고친다.
const HOUSES = [
    '그리핀도르' => ['rooms' => 3, 'max_guests' => 4, 'image' => 'images/gryffindor.jpg'],
    '레번클로'   => ['rooms' => 3, 'max_guests' => 4, 'image' => 'images/ravenclaw.jpg'],
    '슬리데린'   => ['rooms' => 3, 'max_guests' => 4, 'image' => 'images/slytherin.jpg'],
    '후플푸프'   => ['rooms' => 3, 'max_guests' => 4, 'image' => 'images/hufflepuff.jpg'],
];
const CHECK_IN_TIME  = '15:00';
const CHECK_OUT_TIME = '11:00';
const MIN_NIGHTS     = 1;
const MAX_NIGHTS     = 7;

const RESERVATION_STATUSES = ['접수', '확정', '취소'];

// ---------- 환경변수 ----------
function env(string $name, ?string $default = null): ?string
{
    $v = getenv($name);
    if ($v === false || $v === '') {
        $v = $_ENV[$name] ?? $_SERVER[$name] ?? null;
    }
    return ($v === null || $v === '') ? $default : (string)$v;
}

// ---------- JSON 응답 ----------
function send_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

function json_response(array $data, int $status = 200)
{
    http_response_code($status);
    send_headers();
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(string $message, int $status = 400)
{
    json_response(['ok' => false, 'error' => $message], $status);
}

// 처리하지 못한 오류는 내용을 숨기고 서버 로그에만 남긴다.
function install_error_handlers(): void
{
    set_exception_handler(function (Throwable $e): void {
        error_log('[hogwarts-hotel] ' . get_class($e) . ': ' . $e->getMessage());
        if (!headers_sent()) {
            json_error('서버에 문제가 생겼어요. 잠시 후 다시 시도해 주세요.', 500);
        }
    });
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_error('요청 형식이 올바르지 않아요.', 400);
    }
    return $data;
}

// 허용하지 않는 메서드를 걸러낸다. 통과하면 현재 메서드를 돌려준다.
function require_method(string ...$allowed): string
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        json_error('지원하지 않는 요청이에요.', 405);
    }
    return $method;
}

// ---------- DB ----------
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (!extension_loaded('pdo_pgsql')) {
        throw new RuntimeException('pdo_pgsql 확장이 설치되어 있지 않다.');
    }
    $host = env('DB_HOST');
    $name = env('DB_NAME');
    $user = env('DB_USER');
    if ($host === null || $name === null || $user === null) {
        throw new RuntimeException('DB 환경변수(DB_HOST/DB_NAME/DB_USER)가 설정되지 않았다.');
    }
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, env('DB_PORT', '5432'), $name);
    $pdo = new PDO($dsn, $user, env('DB_PASSWORD', ''), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET TIME ZONE 'Asia/Seoul'");
    ensure_schema($pdo);
    return $pdo;
}

// 표가 없으면 만든다. 이미 있으면 아무 일도 하지 않는다.
function ensure_schema(PDO $pdo): void
{
    $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS guestbook (
    id          SERIAL PRIMARY KEY,
    name        VARCHAR(20)  NOT NULL,
    message     TEXT         NOT NULL,
    reply       TEXT,
    reply_model VARCHAR(100),
    ip_hash     VARCHAR(64),
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT now(),
    replied_at  TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS guestbook_created_idx ON guestbook (created_at DESC);

CREATE TABLE IF NOT EXISTS reservations (
    id           SERIAL PRIMARY KEY,
    code         VARCHAR(12) NOT NULL UNIQUE,
    room         VARCHAR(20) NOT NULL,
    check_in     DATE        NOT NULL,
    check_out    DATE        NOT NULL,
    guests       SMALLINT    NOT NULL CHECK (guests > 0),
    name         VARCHAR(30) NOT NULL,
    phone        VARCHAR(20) NOT NULL,
    note         TEXT,
    status       VARCHAR(10) NOT NULL DEFAULT '접수' CHECK (status IN ('접수', '확정', '취소')),
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    cancelled_at TIMESTAMPTZ,
    CHECK (check_out > check_in)
);
CREATE INDEX IF NOT EXISTS reservations_room_dates_idx ON reservations (room, check_in, check_out);

CREATE TABLE IF NOT EXISTS settings (
    key        VARCHAR(50) PRIMARY KEY,
    value      TEXT        NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
SQL;
    $pdo->exec($sql);
}
