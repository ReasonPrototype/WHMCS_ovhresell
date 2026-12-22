<?php

require __DIR__ . '/assert.php';
require __DIR__ . '/../lib/Term.php';
require __DIR__ . '/../lib/Renewal.php';

use OvhVps\Renewal;

// The rule: OVH is only renewed for time the customer has already paid for in
// WHMCS (nextduedate = paid through), and only when the VPS is about to expire.
$decide = static fn (string $today, string $expires, string $paidThrough, string $cycle = 'Monthly', string $status = 'Active'): string
    => Renewal::decide($status, $cycle, $paidThrough, $expires, $today)['action'];

// Bought 10 Jan, one month paid on both sides.
check('unpaid 2nd month: nothing is bought on day 1', $decide('2027-02-01', '2027-02-10', '2027-02-10'), 'wait');
check('unpaid near expiry: warn, never renew', $decide('2027-02-06', '2027-02-10', '2027-02-10'), 'warn');
check('unpaid after expiry: lapsed, never renew', $decide('2027-02-12', '2027-02-10', '2027-02-10'), 'lapsed');
check('paid 2nd month: renew', $decide('2027-02-06', '2027-02-10', '2027-03-10'), 'renew');
check('paid very early: wait for the last week', $decide('2027-01-20', '2027-02-10', '2027-03-10'), 'wait');
check('paid late, VPS already expired: still renew', $decide('2027-02-12', '2027-02-10', '2027-03-10'), 'renew');
check('suspended customer who paid: renew', $decide('2027-02-12', '2027-02-10', '2027-03-10', 'Monthly', 'Suspended'), 'renew');

// Services already aligned to day 1 by OVH: covered until what was paid.
check('paid until the 10th, OVH ends on the 1st: renew', $decide('2027-02-25', '2027-03-01', '2027-03-10'), 'renew');
check('a couple of days of drift never buys a month', $decide('2027-02-06', '2027-02-10', '2027-02-12'), 'warn');

check('quarterly paid once: 2nd OVH month is covered', $decide('2027-02-06', '2027-02-10', '2027-04-10', 'Quarterly'), 'renew');
check('biennial: 2nd OVH year is covered', $decide('2028-01-05', '2028-01-10', '2029-01-10', 'Biennially'), 'renew');

check('delivery runs while still Pending', $decide('2027-01-10', '2027-02-10', '2027-02-10', 'Monthly', 'Pending'), 'wait');
check('terminated is never renewed', $decide('2027-02-06', '2027-02-10', '2027-03-10', 'Monthly', 'Terminated'), 'ignore');
check('cancelled is never renewed', $decide('2027-02-06', '2027-02-10', '2027-03-10', 'Monthly', 'Cancelled'), 'ignore');
check('one time has no paid-through date', $decide('2027-02-06', '2027-02-10', '0000-00-00', 'One Time'), 'ignore');
check('unknown OVH expiry: do nothing', $decide('2027-02-06', '', '2027-03-10'), 'ignore');

// Long terms: never touch a commitment that is running, only its last 60 days.
check('annual, months to go: hands off', $decide('2027-03-01', '2028-02-10', '2028-02-10', 'Annually'), 'hold');
check('annual, last 60 days: managed', $decide('2028-01-02', '2028-02-10', '2028-02-10', 'Annually'), 'wait');
check('engaged past the OVH expiry: hands off', Renewal::decide('Active', 'Annually', '2028-02-10', '2027-03-10', '2027-03-08', '2028-02-10')['action'], 'ignore');

check('months to buy: month', Renewal::decide('Active', 'Monthly', '2027-03-10', '2027-02-10', '2027-02-06')['months'], 1);
check('months to buy: year', Renewal::decide('Active', 'Annually', '2028-02-10', '2027-02-10', '2027-02-06')['months'], 12);
check('months to buy: partial gap is one month', Renewal::decide('Active', 'Monthly', '2027-03-10', '2027-03-01', '2027-02-25')['months'], 1);

check('P1M', Renewal::periodMonths('P1M'), 1);
check('P1Y', Renewal::periodMonths('P1Y'), 12);
check('unreadable period', Renewal::periodMonths('P10D'), 0);

$offer = static fn (string $period, array $services, float $price): array => ['renewPeriod' => $period, 'strategies' => [['services' => $services, 'price' => ['value' => $price, 'currencyCode' => 'EUR']]]];
$offers = [$offer('P1M', [10, 11], 9.0), $offer('P1Y', [10, 11], 90.0)];
check('a month is paid: buy a month', Renewal::pickOffer($offers, 10, 1), ['period' => 'P1M', 'services' => [10, 11], 'price' => 9.0, 'currency' => 'EUR']);
check('a year is paid: buy the year', Renewal::pickOffer($offers, 10, 12)['period'], 'P1Y');
check('never buy a year for a paid month', Renewal::pickOffer([$offer('P1Y', [10], 90.0)], 10, 1), null);
check('offer without this VPS is refused', Renewal::pickOffer([$offer('P1M', [99], 9.0)], 10, 1), null);
check('prefer the strategy that renews the options too', Renewal::pickOffer([['renewPeriod' => 'P1M', 'strategies' => [
    ['services' => [10], 'price' => ['value' => 5, 'currencyCode' => 'EUR']],
    ['services' => [10, 11, 12], 'price' => ['value' => 8, 'currencyCode' => 'EUR']],
]]], 10, 1)['services'], [10, 11, 12]);

$rule = static fn (string $m, string $p): array => ['method' => $m, 'path' => $p];
$old = [$rule('GET', '/me*'), $rule('GET', '/vps*'), $rule('PUT', '/vps*'), $rule('POST', '/order*'), $rule('GET', '/services*')];
check('the old key cannot renew', Renewal::missingRights($old), ['GET /service/*', 'POST /service/*', 'POST /me/order/*']);
check('the new key can', Renewal::missingRights(array_merge($old, [$rule('GET', '/service/*'), $rule('POST', '/service/*'), $rule('POST', '/me/order/*')])), []);
check('a full-access key can', Renewal::missingRights([$rule('GET', '/*'), $rule('POST', '/*'), $rule('PUT', '/*')]), []);

done();
