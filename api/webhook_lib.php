<?php
/**
 * Outgoing webhooks: signing, target validation (SSRF protection), delivery and event queue.
 */

require_once __DIR__ . '/integration_core.php';

const WEBHOOK_EVENTS = ['invoice.created', 'invoice.paid', 'booking.created', 'booking.updated', 'booking.deleted', 'booking.batch_created'];
const WEBHOOK_MAX_FAILURES = 25;
const WEBHOOK_BATCH_EVENT_THRESHOLD = 25;

function webhook_dev_targets_allowed(): bool {
    return defined('WEBHOOK_ALLOW_PRIVATE_TARGETS') && WEBHOOK_ALLOW_PRIVATE_TARGETS === true;
}

function webhook_generate_secret(): string {
    return 'whsec_' . bin2hex(random_bytes(24));
}

function webhook_signature(string $secret, int $timestamp, string $body): string {
    return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
}

function webhook_encryption_key(): string {
    return hash_hmac('sha256', 'bookitty-webhook-secret', JWT_SECRET, true);
}

function webhook_encrypt_secret(string $secret): string {
    $iv = random_bytes(12);
    $cipher = openssl_encrypt($secret, 'aes-256-gcm', webhook_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new RuntimeException('Webhook-Geheimnis konnte nicht verschlüsselt werden.');
    return base64_encode($iv . $tag . $cipher);
}

function webhook_decrypt_secret(string $encoded): string {
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Webhook-Geheimnis ist ungültig.');
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', webhook_encryption_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($plain === false) throw new RuntimeException('Webhook-Geheimnis konnte nicht entschlüsselt werden.');
    return $plain;
}

function webhook_ip_is_public(string $ip): bool {
    $packed = @inet_pton($ip);
    if ($packed === false) return false;
    if (strlen($packed) === 16 && substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") $ip = inet_ntop(substr($packed, 12));
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function webhook_resolve_host(string $host): array {
    if (filter_var($host, FILTER_VALIDATE_IP)) return [$host];
    $ips = [];
    foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
        if (isset($record['ip'])) $ips[] = $record['ip'];
        if (isset($record['ipv6'])) $ips[] = $record['ipv6'];
    }
    return array_values(array_unique($ips));
}

/**
 * Validates a webhook target and resolves it once, so delivery can pin the checked address.
 * @return array{0: ?string, 1: ?array{host: string, port: int, ips: list<string>, https: bool}} [error, target]
 */
function webhook_validate_url(string $url, ?callable $resolver = null): array {
    $dev = webhook_dev_targets_allowed();
    $parts = parse_url($url);
    if (strlen($url) > 500 || $parts === false || empty($parts['host']) || empty($parts['scheme'])) return ['Ungültige URL.', null];
    $scheme = strtolower($parts['scheme']);
    if ($scheme !== 'https' && !($dev && $scheme === 'http')) return ['Nur HTTPS-URLs sind erlaubt.', null];
    if (isset($parts['user']) || isset($parts['pass'])) return ['Zugangsdaten in der URL sind nicht erlaubt.', null];
    $host = trim(strtolower($parts['host']), '[]');
    $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    if ($port < 1 || $port > 65535) return ['Ungültiger Port.', null];
    $ips = ($resolver ?? 'webhook_resolve_host')($host);
    if (!$ips) return ['Der Host konnte nicht aufgelöst werden.', null];
    if (!$dev) {
        foreach ($ips as $ip) {
            if (!webhook_ip_is_public($ip)) return ['Die URL zeigt auf eine nicht öffentliche Adresse.', null];
        }
    }
    return [null, ['host' => $host, 'port' => $port, 'ips' => $ips, 'https' => $scheme === 'https']];
}

function webhook_uuid(): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/** Sends one signed delivery and records the outcome. @return array{success: bool, status: ?int, error: ?string} */
function webhook_deliver(PDO $pdo, array $endpoint, string $eventId, string $type, string $payload): array {
    [$error, $target] = webhook_validate_url($endpoint['url']);
    $status = null;
    if ($target !== null) {
        $timestamp = time();
        $secret = webhook_decrypt_secret($endpoint['secret_enc']);
        $curl = curl_init($endpoint['url']);
        $ip = $target['ips'][0];
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => webhook_dev_targets_allowed() ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $ip],
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json', 'User-Agent: Bookitty-Webhooks/1',
                'X-Bookitty-Event: ' . $type, 'X-Bookitty-Delivery: ' . $eventId,
                'X-Bookitty-Timestamp: ' . $timestamp, 'X-Bookitty-Signature: ' . webhook_signature($secret, $timestamp, $payload),
            ],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($body === false) $error = 'Verbindung fehlgeschlagen: ' . mb_substr(curl_error($curl), 0, 150);
        elseif ($status < 200 || $status >= 300) $error = 'Antwort mit HTTP-Status ' . $status;
    }
    $success = $error === null;
    $pdo->prepare('INSERT INTO webhook_deliveries (endpoint_id, event_id, event_type, payload_json, success, http_status, error) VALUES (?,?,?,?,?,?,?)')
        ->execute([$endpoint['id'], $eventId, $type, $payload, $success ? 1 : 0, $status ?: null, $error]);
    if ($success) {
        $pdo->prepare('UPDATE webhook_endpoints SET failure_count = 0 WHERE id = ?')->execute([$endpoint['id']]);
    } else {
        $pdo->prepare('UPDATE webhook_endpoints SET failure_count = failure_count + 1, active = IF(failure_count >= ?, 0, active) WHERE id = ?')
            ->execute([WEBHOOK_MAX_FAILURES, $endpoint['id']]);
    }
    if (random_int(1, 100) === 1) $pdo->exec('DELETE FROM webhook_deliveries WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
    return ['success' => $success, 'status' => $status ?: null, 'error' => $error];
}

function webhook_event_payload(string $eventId, string $type, string $source, array $data): string {
    return json_encode(['id' => $eventId, 'type' => $type, 'createdAt' => gmdate('c'), 'source' => $source, 'data' => $data],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
}

/**
 * Queues an event. Call only after the database transaction has committed.
 * Delivery runs after the response was sent, so slow receivers never delay the caller.
 */
function webhook_queue(PDO $pdo, int $companyId, string $type, array $data, string $source = 'app'): void {
    static $queue = [], $registered = false;
    $queue[] = [$companyId, $type, $data, $source];
    if ($registered) return;
    $registered = true;
    register_shutdown_function(function () use ($pdo, &$queue): void {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        foreach ($queue as [$companyId, $type, $data, $source]) {
            try {
                $stmt = $pdo->prepare('SELECT id, url, secret_enc, events_json FROM webhook_endpoints WHERE company_id = ? AND active = 1');
                $stmt->execute([$companyId]);
                $eventId = webhook_uuid();
                $payload = webhook_event_payload($eventId, $type, $source, $data);
                foreach ($stmt->fetchAll() as $endpoint) {
                    if (!in_array($type, json_decode($endpoint['events_json'], true) ?: [], true)) continue;
                    try {
                        webhook_deliver($pdo, $endpoint, $eventId, $type, $payload);
                    } catch (Throwable $error) {
                        error_log('Webhook-Zustellung fehlgeschlagen: ' . $error->getMessage());
                    }
                }
            } catch (Throwable $error) {
                error_log('Webhook-Ereignis fehlgeschlagen: ' . $error->getMessage());
            }
        }
    });
}

/** Queues booking events; large imports collapse into one summary event. */
function webhook_queue_bookings(PDO $pdo, int $companyId, array $ids, string $source = 'app'): void {
    if (!$ids) return;
    if (count($ids) > WEBHOOK_BATCH_EVENT_THRESHOLD) {
        webhook_queue($pdo, $companyId, 'booking.batch_created', ['count' => count($ids), 'ids' => $ids], $source);
        return;
    }
    try {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE user_id = ? AND id IN ($marks)");
        $stmt->execute([$companyId, ...$ids]);
        foreach ($stmt->fetchAll() as $row) webhook_queue($pdo, $companyId, 'booking.created', integration_booking_shape($row), $source);
    } catch (Throwable $error) {
        error_log('Webhook-Ereignis fehlgeschlagen: ' . $error->getMessage());
    }
}
