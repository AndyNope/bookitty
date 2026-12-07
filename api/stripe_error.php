<?php
function stripe_missing_customer_error(string $response, int $httpCode): bool {
    if ($httpCode !== 400) return false;
    $body = json_decode($response, true);
    return is_array($body)
        && ($body['error']['code'] ?? null) === 'resource_missing'
        && ($body['error']['param'] ?? null) === 'customer';
}

function stripe_replacement_checkout_form(array $form, array $account, string $purchaseType, string $email, string $response, int $httpCode): ?array {
    if ($purchaseType !== 'subscription'
        || ($account['subscription_status'] ?? null) !== 'inactive'
        || !empty($account['stripe_subscription_id'])
        || empty($account['stripe_customer_id'])
        || ($form['customer'] ?? null) !== $account['stripe_customer_id']
        || $email === ''
        || !stripe_missing_customer_error($response, $httpCode)) {
        return null;
    }
    unset($form['customer']);
    $form['customer_email'] = $email;
    return $form;
}
