<?php
// 방명록 API
//   GET  : 최신 글 50개 (도비 답글 포함)
//   POST : 글 등록 → 저장 → 도비 답글 생성·저장. AI가 실패해도 글은 남는다.
declare(strict_types=1);
require __DIR__ . '/_common.php';
install_error_handlers();

function guestbook_item(array $r): array
{
    return [
        'id'         => (int)$r['id'],
        'name'       => $r['name'],
        'message'    => $r['message'],
        'reply'      => $r['reply'],
        'created_at' => iso_time($r['created_at']),
        'replied_at' => iso_time($r['replied_at']),
    ];
}

$method = require_method('GET', 'POST');
$pdo = db();

if ($method === 'GET') {
    $rows = $pdo->query(
        'SELECT id, name, message, reply, created_at, replied_at FROM guestbook ORDER BY id DESC LIMIT 50'
    )->fetchAll();
    json_response(['ok' => true, 'items' => array_map('guestbook_item', $rows)]);
}

// ----- POST -----
$body = read_json_body();

// 숨김 칸(허니팟)이 채워져 있으면 봇이다. 성공한 것처럼 답하고 저장하지 않는다.
if (clean_text($body['website'] ?? '') !== '') {
    json_response(['ok' => true, 'item' => null, 'reply_failed' => false], 201);
}

$name    = trim(str_replace("\n", ' ', clean_text($body['name'] ?? '')));
$message = clean_text($body['message'] ?? '');

if ($name === '' || text_len($name) > GUESTBOOK_NAME_MAX) {
    json_error('이름은 1~' . GUESTBOOK_NAME_MAX . '자로 적어 주세요.', 400);
}
if ($message === '' || text_len($message) > GUESTBOOK_MESSAGE_MAX) {
    json_error('내용은 1~' . GUESTBOOK_MESSAGE_MAX . '자로 적어 주세요.', 400);
}

// 같은 IP에서 1분에 GUESTBOOK_RATE_LIMIT개까지. (AI 호출 비용·한도 보호)
$hash = ip_hash();
$st = $pdo->prepare("SELECT count(*) FROM guestbook WHERE ip_hash = ? AND created_at > now() - interval '1 minute'");
$st->execute([$hash]);
if ((int)$st->fetchColumn() >= GUESTBOOK_RATE_LIMIT) {
    json_error('글을 너무 빨리 남기고 있어요. 잠시 뒤에 다시 써 주세요.', 429);
}

$st = $pdo->prepare('INSERT INTO guestbook (name, message, ip_hash) VALUES (?, ?, ?) RETURNING id');
$st->execute([$name, $message, $hash]);
$id = (int)$st->fetchColumn();

// 모델을 차례로 시도하느라 시간이 걸릴 수 있다.
@set_time_limit(AI_TOTAL_SECONDS + 15);
[$reply, $model] = generate_dobby_reply($name, $message);

if ($reply !== null) {
    $st = $pdo->prepare('UPDATE guestbook SET reply = ?, reply_model = ?, replied_at = now() WHERE id = ?');
    $st->execute([$reply, $model, $id]);
}

$st = $pdo->prepare('SELECT id, name, message, reply, created_at, replied_at FROM guestbook WHERE id = ?');
$st->execute([$id]);
json_response(['ok' => true, 'item' => guestbook_item($st->fetch()), 'reply_failed' => $reply === null], 201);
