<?php
function stripe_missing_customer_error(string $response, int $httpCode): bool {
    if ($httpCode !== 400) return false;
    $body = json_decode($response, true);
    return is_array($body)
        && ($body['error']['code'] ?? null) === 'resource_missing'
        && ($body['error']['param'] ?? null) === 'customer';
}
