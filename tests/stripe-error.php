<?php
require __DIR__ . '/../api/stripe_error.php';

$missingCustomer = '{"error":{"code":"resource_missing","param":"customer"}}';
if (!stripe_missing_customer_error($missingCustomer, 400)) {
    throw new RuntimeException('Fehlender Stripe-Kunde wurde nicht erkannt.');
}
foreach ([
    [$missingCustomer, 500],
    ['{"error":{"code":"resource_missing","param":"price"}}', 400],
    ['{"error":{"code":"authentication_error","param":"customer"}}', 400],
    ['not json', 400],
] as [$response, $status]) {
    if (stripe_missing_customer_error($response, $status)) {
        throw new RuntimeException('Anderer Stripe-Fehler wurde als fehlender Kunde erkannt.');
    }
}
$account = ['subscription_status' => 'inactive', 'stripe_subscription_id' => null, 'stripe_customer_id' => 'cus_deleted'];
$form = ['customer' => 'cus_deleted', 'mode' => 'subscription', 'metadata[company_id]' => '1'];
$replacement = stripe_replacement_checkout_form($form, $account, 'subscription', 'owner@example.test', $missingCustomer, 400);
if ($replacement !== ['mode' => 'subscription', 'metadata[company_id]' => '1', 'customer_email' => 'owner@example.test']) {
    throw new RuntimeException('Checkout für fehlenden Kunden wurde nicht korrekt vorbereitet.');
}
foreach ([
    [$account, 'subscription', 'owner@example.test', $missingCustomer, 500],
    [array_replace($account, ['subscription_status' => 'active']), 'subscription', 'owner@example.test', $missingCustomer, 400],
    [array_replace($account, ['subscription_status' => 'pending']), 'subscription', 'owner@example.test', $missingCustomer, 400],
    [array_replace($account, ['stripe_subscription_id' => 'sub_existing']), 'subscription', 'owner@example.test', $missingCustomer, 400],
    [$account, 'tokens', 'owner@example.test', $missingCustomer, 400],
    [$account, 'portal', 'owner@example.test', $missingCustomer, 400],
    [$account, 'subscription', '', $missingCustomer, 400],
    [$account, 'subscription', 'owner@example.test', '{"error":{"code":"resource_missing","param":"price"}}', 400],
    [array_replace($account, ['stripe_customer_id' => 'cus_other']), 'subscription', 'owner@example.test', $missingCustomer, 400],
] as [$state, $type, $email, $response, $status]) {
    if (stripe_replacement_checkout_form($form, $state, $type, $email, $response, $status) !== null) {
        throw new RuntimeException('Checkout wurde bei unsicherem oder anderem Fehler wiederholt.');
    }
}
echo "Stripe-Kundenfehler erfolgreich geprüft.\n";
