<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';

use Supplier\Config;
use Supplier\Database;

try {
    Config::load();

    $url = Config::get('EVENT_PUBLISH_URL');
    $token = Config::get('EVENT_PUBLISH_TOKEN');
    $batchSize = (int) Config::get('OUTBOX_BATCH_SIZE', 20);

    if (
        !is_string($url) ||
        filter_var($url, FILTER_VALIDATE_URL) === false ||
        !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
    ) {
        throw new RuntimeException('EVENT_PUBLISH_URL tidak valid.');
    }

    if (!is_string($token) || trim($token) === '') {
        throw new RuntimeException('EVENT_PUBLISH_TOKEN belum diatur.');
    }

    if (!extension_loaded('curl')) {
        throw new RuntimeException('Ekstensi cURL belum tersedia.');
    }

    $batchSize = max(1, min($batchSize, 100));

    $db = Database::connect();

    // Hanya kirim event yang didukung Warehouse.
    $stmt = $db->prepare(
        "SELECT id, event_type, payload, created_at
         FROM outbox_events
         WHERE published_at IS NULL
           AND event_type IN (
               'po.confirmed',
               'po.shipped',
               'po.delivered'
           )
         ORDER BY created_at ASC, id ASC
         LIMIT :batch_size"
    );

    $stmt->bindValue(':batch_size', $batchSize, PDO::PARAM_INT);
    $stmt->execute();

    $events = $stmt->fetchAll();

    if (!$events) {
        echo "Tidak ada event yang perlu dikirim.\n";
        exit(0);
    }

    $success = 0;
    $failed = 0;

    foreach ($events as $event) {
        try {
            $payload = json_decode(
                $event['payload'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($payload)) {
                throw new RuntimeException('Payload event tidak valid.');
            }

            $envelope = [
                'event_id' => $event['id'],
                'event_type' => $event['event_type'],
                'occurred_at' => $event['created_at'],
                'payload' => $payload,
            ];

            $body = json_encode(
                $envelope,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            );

            $ch = curl_init($url);

            if ($ch === false) {
                throw new RuntimeException('Gagal membuat koneksi cURL.');
            }

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $token,
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);

            curl_close($ch);

            if ($response === false) {
                throw new RuntimeException(
                    'Pengiriman gagal: ' . $curlError
                );
            }

            if (!in_array($httpCode, [200, 202], true)) {
                throw new RuntimeException(
                    "Gateway menolak event dengan HTTP {$httpCode}. Respons: "
                    . (string) $response
                );
            }

            $update = $db->prepare(
                'UPDATE outbox_events
                 SET published_at = CURRENT_TIMESTAMP
                 WHERE id = :id
                   AND published_at IS NULL'
            );

            $update->execute(['id' => $event['id']]);

            if ($update->rowCount() === 1) {
                $success++;
                echo "[BERHASIL] {$event['event_type']} - {$event['id']}\n";
            }
        } catch (Throwable $e) {
            $failed++;
            fwrite(
                STDERR,
                "[GAGAL] {$event['event_type']} - {$event['id']}: "
                . $e->getMessage() . "\n"
            );
        }
    }

    echo "\nRingkasan pengiriman:\n";
    echo "Berhasil: {$success}\n";
    echo "Gagal: {$failed}\n";

    exit($failed > 0 ? 1 : 0);

} catch (Throwable $e) {
    fwrite(STDERR, "Worker error: " . $e->getMessage() . "\n");
    exit(1);
}
