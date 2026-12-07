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
echo "Stripe-Kundenfehler erfolgreich geprüft.\n";
