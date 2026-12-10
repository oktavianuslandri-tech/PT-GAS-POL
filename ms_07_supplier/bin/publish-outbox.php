<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';

use Supplier\Config;
use Supplier\Database;

Config::load(__DIR__ . '/../.env');
$url = getenv('EVENT_PUBLISH_URL');
if ($url === false || filter_var($url, FILTER_VALIDATE_URL) === false
    || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
    fwrite(STDERR, "EVENT_PUBLISH_URL must be a valid HTTP(S) URL\n");
    exit(1);
}
if (!extension_loaded('curl')) {
    fwrite(STDERR, "The PHP cURL extension is required\n");
    exit(1);
}

$db = Database::connection();
$batchLimit = max(1, min(100, (int) (getenv('OUTBOX_BATCH_SIZE') ?: 20)));
$leaseSeconds = max(60, min(3600, $batchLimit * 20));
$db->beginTransaction();
try {
    $events = $db->query(
        "SELECT id, event_type, payload, created_at
         FROM outbox_events
         WHERE status = 'PENDING' AND available_at <= CURRENT_TIMESTAMP
           AND (locked_until IS NULL OR locked_until < CURRENT_TIMESTAMP)
         ORDER BY created_at, id
         LIMIT {$batchLimit}
         FOR UPDATE SKIP LOCKED"
    )->fetchAll();

    if ($events !== []) {
        $ids = array_column($events, 'id');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $claim = $db->prepare(
            "UPDATE outbox_events
             SET locked_until = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL {$leaseSeconds} SECOND),
                 attempts = attempts + 1
             WHERE id IN ({$placeholders}) AND status = 'PENDING'"
        );
        $claim->execute($ids);
        if ($claim->rowCount() !== count($ids)) {
            throw new RuntimeException('Unable to claim the complete outbox batch');
        }
    }
    $db->commit();
} catch (Throwable $exception) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $exception;
}

if ($events === []) {
    fwrite(STDOUT, "Published 0 event(s)\n");
    exit(0);
}

$headers = ['Content-Type: application/json', 'Accept: application/json'];
$token = getenv('EVENT_PUBLISH_TOKEN');
if ($token !== false && $token !== '') {
    $headers[] = 'Authorization: Bearer ' . $token;
}

$successIds = [];
$failures = [];
foreach ($events as $event) {
    $payload = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR);
    $envelope = [
        'event_id' => $event['id'],
        'event_type' => $event['event_type'],
        'occurred_at' => $event['created_at'],
        'payload' => $payload,
    ];
    $curl = curl_init($url);
    if ($curl === false) {
        $failures[] = ['id' => $event['id'], 'message' => 'Unable to initialize cURL'];
        continue;
    }

    $configured = curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(
            $envelope,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = $configured ? curl_exec($curl) : false;
    $curlError = $configured ? curl_error($curl) : 'Unable to configure cURL request';
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response !== false && $status >= 200 && $status < 300) {
        $successIds[] = $event['id'];
    } else {
        $message = $response === false ? $curlError : "Publisher returned HTTP {$status}";
        $failures[] = ['id' => $event['id'], 'message' => substr($message, 0, 1000)];
        fwrite(STDERR, "Failed to publish {$event['id']}: {$message}\n");
    }
    curl_close($curl);
}

$db->beginTransaction();
try {
    if ($successIds !== []) {
        $placeholders = implode(', ', array_fill(0, count($successIds), '?'));
        $done = $db->prepare(
            "UPDATE outbox_events
             SET status = 'SENT', sent_at = CURRENT_TIMESTAMP, locked_until = ?, last_error = ?
             WHERE id IN ({$placeholders}) AND status = 'PENDING'"
        );
        $done->execute(array_merge([null, null], $successIds));
    }

    if ($failures !== []) {
        $retry = $db->prepare(
            "UPDATE outbox_events AS outbox
             JOIN JSON_TABLE(
                 ?, '$[*]' COLUMNS (
                     event_id VARCHAR(36) PATH '$.id',
                     error_message VARCHAR(1000) PATH '$.message'
                 )
             ) AS failures ON failures.event_id = outbox.id
             SET outbox.locked_until = ?,
                 outbox.last_error = failures.error_message,
                 outbox.available_at = DATE_ADD(
                     CURRENT_TIMESTAMP,
                     INTERVAL LEAST(300, POW(2, LEAST(outbox.attempts, 8))) SECOND
                 )
             WHERE outbox.status = 'PENDING'"
        );
        $retry->execute([
            json_encode($failures, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            null,
        ]);
    }
    $db->commit();
} catch (Throwable $exception) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $exception;
}

fwrite(STDOUT, 'Published ' . count($successIds) . ' event(s)' . PHP_EOL);
