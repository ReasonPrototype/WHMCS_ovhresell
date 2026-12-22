<?php

namespace OvhVps;

use WHMCS\Database\Capsule;

/**
 * "Renew Only When Paid": keeps OVH auto-renew off and buys each OVH renewal
 * only for time the customer has already paid for in WHMCS.
 *
 * Why it exists: with auto-renew on, OVH charges the reseller on the 1st of the
 * month, before the customer's next WHMCS invoice is due. A customer who leaves
 * after one month therefore cost more OVH time than they paid for.
 *
 * One rule covers every case (monthly to triennial, late payers, cancellations):
 * compare the OVH expiry with tblhosting.nextduedate, which is the date the
 * customer has paid through. It runs from ovhvps_Renew (invoice paid) and from
 * the cron, which also retries and catches cycles longer than the OVH term.
 *
 * Money safety:
 *  - an order is recorded before it is paid, and an open order is always
 *    finished or ruled out before another one is created;
 *  - never buys more months than the customer paid for;
 *  - auto-renew is only switched off once the API key is proven able to renew,
 *    and is switched back on when a PAID service cannot be renewed in time.
 */
class Renewal
{
    /** Buy this many days before the OVH expiry: leaves a week for retries. */
    private const WINDOW_DAYS = 7;
    /** Date drift between OVH and WHMCS that is not worth buying a month for. */
    private const TOLERANCE_DAYS = 3;
    /** Warn about an unpaid renewal this many days before expiry (and on the last day). */
    private const WARN_DAYS = 5;
    /** A longer term already paid at OVH is left alone until its last 60 days. */
    private const HOLD_DAYS = 60;
    /** A paid service still not renewed this close to expiry goes back to auto-renew. */
    private const RESCUE_DAYS = 2;
    /** How long OVH gets to register a payment before "notPaid" is believed. */
    private const PAYMENT_GRACE = 3600;

    private const KIND = 'renew';
    private const META_LAST_RUN = 'renewal_last_run';
    private const RUN_EVERY = 3600;

    /** API rights needed besides the ones the module always used. */
    private const RIGHTS = [
        'GET /service/*' => ['GET', '/service/1/renew'],
        'POST /service/*' => ['POST', '/service/1/renew'],
        'POST /me/order/*' => ['POST', '/me/order/1/pay'],
    ];

    // --- Pure decisions ------------------------------------------------------

    /**
     * What to do with a service today.
     *
     *  ignore  not ours to manage      hold    long term running, do not touch
     *  wait    nothing due yet         warn    about to expire and not paid
     *  renew   paid beyond the expiry  lapsed  expired and not paid
     *
     * @return array{action:string, months:int, left:int}
     */
    public static function decide(string $status, string $cycle, string $paidThrough, string $expires, string $today, string $engagedUpTo = ''): array
    {
        $result = static fn (string $action, int $months = 0, int $left = 0): array
            => ['action' => $action, 'months' => $months, 'left' => $left];

        if (!in_array($status, ['Pending', 'Active', 'Suspended'], true) || Term::billingCycleMonths($cycle) === null
            || !self::isDate($paidThrough) || !self::isDate($expires)) {
            return $result('ignore');
        }
        $left = self::days($today, $expires);
        if (self::isDate($engagedUpTo) && self::days($expires, $engagedUpTo) > self::TOLERANCE_DAYS) {
            return $result('ignore', 0, $left);
        }
        if ($left > self::HOLD_DAYS) {
            return $result('hold', 0, $left);
        }
        $paidDays = self::days($expires, $paidThrough);
        if ($paidDays > self::TOLERANCE_DAYS) {
            return $left <= self::WINDOW_DAYS
                ? $result('renew', max(1, (int) round($paidDays / 30.44)), $left)
                : $result('wait', 0, $left);
        }
        if ($left < 0) {
            return $result('lapsed', 0, $left);
        }
        return $result($left <= self::WARN_DAYS ? 'warn' : 'wait', 0, $left);
    }

    /** Months in an OVH renew period ("P1M", "P1Y"), 0 when unreadable. */
    public static function periodMonths(string $period): int
    {
        return preg_match('/^P(\d+)([MY])$/', $period, $m) === 1 ? (int) $m[1] * ($m[2] === 'Y' ? 12 : 1) : 0;
    }

    /**
     * The longest OVH renewal offer that does not exceed the months paid for,
     * taking the strategy that renews most options along with the VPS.
     *
     * @param array<int, mixed> $descriptions GET /service/{id}/renew
     * @return array{period:string, services:list<int>, price:float, currency:string}|null
     */
    public static function pickOffer(array $descriptions, int $ovhServiceId, int $months): ?array
    {
        $best = null;
        $bestRank = [0, 0];
        foreach ($descriptions as $description) {
            $period = (string) ($description['renewPeriod'] ?? '');
            $length = self::periodMonths($period);
            if ($length === 0 || $length > $months) {
                continue;
            }
            foreach ((array) ($description['strategies'] ?? []) as $strategy) {
                $services = array_map('intval', (array) ($strategy['services'] ?? []));
                $rank = [$length, count($services)];
                if (!in_array($ovhServiceId, $services, true) || $rank <= $bestRank) {
                    continue;
                }
                $bestRank = $rank;
                $best = [
                    'period' => $period,
                    'services' => $services,
                    'price' => (float) ($strategy['price']['value'] ?? 0),
                    'currency' => (string) ($strategy['price']['currencyCode'] ?? ''),
                ];
            }
        }
        return $best;
    }

    /**
     * Rights the key still lacks, from the rules of GET /auth/currentCredential.
     *
     * @param array<int, mixed> $rules
     * @return list<string>
     */
    public static function missingRights(array $rules): array
    {
        $missing = [];
        foreach (self::RIGHTS as $label => [$method, $path]) {
            foreach ($rules as $rule) {
                if (($rule['method'] ?? '') === $method && fnmatch((string) ($rule['path'] ?? ''), $path)) {
                    continue 2;
                }
            }
            $missing[] = $label;
        }
        return $missing;
    }

    // --- Entry points --------------------------------------------------------

    /** @param array<string, mixed> $params */
    public static function enabled(array $params): bool
    {
        return Helper::bool(Helper::cfg($params)['renew_on_payment'] ?? '');
    }

    /**
     * Set the renewal mode of a VPS that was just delivered, upgraded or resumed.
     * Falls back to OVH auto-renew whenever the module cannot take over.
     */
    public static function settle(OvhClient $client, string $serviceName, int $serviceId): void
    {
        $params = Helper::paramsForService($serviceId);
        if ($params !== null && self::enabled($params)) {
            $problems = self::problems($client);
            if ($problems === []) {
                $info = self::info($client, $serviceName);
                $plan = self::plan($serviceId, $info);
                if (!in_array($plan['action'], ['ignore', 'hold'], true)) {
                    self::goManual($client, $serviceId, $serviceName, $info);
                    return;
                }
            } else {
                self::alertNotReady($problems);
            }
        }
        Lifecycle::ensureAutoRenew($client, $serviceName);
    }

    /** Cron pass over every managed service, at most once an hour. */
    public static function runIfDue(): void
    {
        if (time() - (int) Database::getMeta(self::META_LAST_RUN, '0') < self::RUN_EVERY) {
            return;
        }
        Database::setMeta(self::META_LAST_RUN, (string) time());

        $ids = Capsule::table(Database::SERVERS . ' as s')
            ->join('tblhosting as h', 'h.id', '=', 's.service_id')
            ->whereIn('h.domainstatus', ['Active', 'Suspended'])
            ->whereNotNull('s.service_name')
            ->pluck('s.service_id');
        foreach ($ids as $id) {
            self::sync((int) $id);
        }
    }

    /** Make the next cron tick look at the renewals, whatever the throttle says. */
    public static function runSoon(): void
    {
        Database::setMeta(self::META_LAST_RUN, '0');
    }

    /**
     * Bring one service in line with what the customer paid. Never throws.
     *
     * @return array{ok:bool, message:string}
     */
    public static function sync(int $serviceId): array
    {
        $params = Helper::paramsForService($serviceId);
        if ($params !== null && !self::enabled($params)) {
            self::handBack($params, $serviceId);
        }
        if ($params === null || !self::enabled($params)) {
            return self::result(true, 'Renewal is not managed by the module for this product.');
        }
        $serviceName = Lifecycle::serviceName($params);
        if ($serviceName === null) {
            return self::result(true, 'Nothing provisioned yet.');
        }
        $lock = 'renew_lock:' . $serviceId;
        if (!Database::acquireLock($lock, 900)) {
            return self::result(true, 'Another renewal check is running for this service.');
        }
        try {
            return self::syncLocked($params, $serviceId, $serviceName);
        } catch (\Throwable $e) {
            Helper::log('renewal:sync', ['service' => $serviceName], $e->getMessage(), false, $serviceId);
            return self::result(false, $e->getMessage());
        } finally {
            Database::releaseLock($lock);
        }
    }

    /**
     * Admin check: everything that would decide a renewal, including OVH's own
     * dry run of it. Buys nothing.
     *
     * @param array<string, mixed> $params
     * @return array{lines:list<string>, confirm:string}
     */
    public static function check(array $params, string $serviceName): array
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $client = OvhClient::fromParams($params);
        $info = self::info($client, $serviceName);
        $plan = self::plan($serviceId, $info);
        $problems = self::problems($client);

        $lines = [
            'Renew Only When Paid: ' . (self::enabled($params) ? 'on' : 'off (OVH renews by itself)'),
            'OVH auto-renew: ' . ($info['automatic'] ? 'on' : 'off'),
            'OVH expiry: ' . ($info['expires'] ?: 'unknown'),
            'Customer paid through: ' . $plan['paidThrough'],
            'Decision today: ' . $plan['action'],
        ];
        foreach ($problems as $problem) {
            $lines[] = 'PROBLEM: ' . $problem;
        }
        if ($problems !== []) {
            return ['lines' => $lines, 'confirm' => ''];
        }

        $offer = self::offer($client, $info, max(1, $plan['months']));
        $order = (array) $client->post('/service/' . $info['id'] . '/renew', [
            'dryRun' => true,
            'duration' => $offer['period'],
            'services' => $offer['services'],
        ]);
        $price = $order['priceWithTax']['text'] ?? ($offer['price'] . ' ' . $offer['currency']);
        $lines[] = 'OVH dry run: ' . $offer['period'] . ' for ' . count($offer['services']) . ' service(s), ' . $price . ' with tax';
        return ['lines' => $lines, 'confirm' => md5($info['expires'] . '|' . json_encode($offer))];
    }

    /**
     * Admin "Renew Now": buy one OVH renewal regardless of the WHMCS due date.
     *
     * @param array<string, mixed> $params
     * @return array{ok:bool, message:string}
     */
    public static function force(array $params, string $serviceName): array
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $client = OvhClient::fromParams($params);
        $lock = 'renew_lock:' . $serviceId;
        if (!Database::acquireLock($lock, 900)) {
            return self::result(false, 'Another renewal is running for this service.');
        }
        try {
            $info = self::info($client, $serviceName);
            self::goManual($client, $serviceId, $serviceName, $info);
            Database::setMeta(self::rescueKey($serviceId), '');
            $plan = self::plan($serviceId, $info);
            return self::result(true, self::buy($client, $serviceId, $info, max(1, $plan['months']), $plan['left']));
        } finally {
            Database::releaseLock($lock);
        }
    }

    // --- Internals -----------------------------------------------------------

    /**
     * @param array<string, mixed> $params
     * @return array{ok:bool, message:string}
     */
    private static function syncLocked(array $params, int $serviceId, string $serviceName): array
    {
        $client = OvhClient::fromParams($params);
        $info = self::info($client, $serviceName);
        $plan = self::plan($serviceId, $info);
        $label = '#' . $serviceId . ' (' . $serviceName . ')';

        if (in_array($plan['action'], ['ignore', 'hold'], true)) {
            if ($plan['action'] === 'ignore') {
                self::handBack($params, $serviceId);
            } else {
                self::closeRenewed($serviceId, $info['expires']);
                self::finishUnsuspend($serviceId);
            }
            return self::result(true, 'Nothing to do: ' . $plan['action'] . '.');
        }
        // OVH is already renewing it on its own: never pay on top of that.
        if (in_array($info['status'], ['autorenewInProgress', 'pendingDebt', 'inCreation'], true)) {
            return self::result(true, 'OVH is processing this service (' . $info['status'] . ').');
        }

        // Already manual and nothing to buy: no need to re-check the key.
        $problems = $plan['action'] === 'renew' || $info['automatic'] ? self::problems($client) : [];
        if ($problems !== []) {
            self::alertNotReady($problems);
            if ($plan['action'] === 'renew') {
                self::rescue($client, $serviceId, $serviceName, $info, $plan['left'], implode(' ', $problems));
            }
            return self::result(false, implode(' ', $problems));
        }

        if ($plan['action'] === 'renew') {
            if ($info['automatic'] && $plan['left'] >= 0 && Database::getMeta(self::rescueKey($serviceId)) === $info['expires']) {
                return self::result(true, 'Handed back to OVH auto-renew; waiting for OVH to renew it.');
            }
            try {
                self::goManual($client, $serviceId, $serviceName, $info);
                $message = self::buy($client, $serviceId, $info, $plan['months'], $plan['left']);
                Helper::log('renewal:sync', ['service' => $serviceName, 'plan' => $plan], $message, true, $serviceId);
                return self::result(true, $message);
            } catch (\Throwable $e) {
                self::alert('renew_fail:' . $serviceId, 'OVH VPS: paid renewal failed for service ' . $label,
                    'The customer paid, but the OVH renewal failed: ' . $e->getMessage()
                    . ' The VPS expires at OVH on ' . $info['expires'] . '. The module retries every hour.');
                if ($plan['left'] <= self::RESCUE_DAYS) {
                    self::rescue($client, $serviceId, $serviceName, $info, $plan['left'], $e->getMessage());
                }
                throw $e;
            }
        }

        self::closeRenewed($serviceId, $info['expires']);
        if ($plan['action'] === 'wait') {
            self::finishUnsuspend($serviceId);
        }
        self::goManual($client, $serviceId, $serviceName, $info);
        if ($plan['action'] === 'warn' || $plan['action'] === 'lapsed') {
            self::notifyUnpaid($serviceId, $label, $info['expires'], $plan['left']);
        }
        return self::result(true, 'Not renewed: ' . $plan['action'] . '.');
    }

    /** @return array{id:int, expires:string, engaged:string, status:string, automatic:bool, renew:array<string,mixed>} */
    private static function info(OvhClient $client, string $serviceName): array
    {
        $raw = (array) $client->get('/vps/' . $serviceName . '/serviceInfos');
        $renew = is_array($raw['renew'] ?? null) ? $raw['renew'] : [];
        return [
            'id' => (int) ($raw['serviceId'] ?? 0),
            'expires' => substr((string) ($raw['expiration'] ?? ''), 0, 10),
            'engaged' => substr((string) ($raw['engagedUpTo'] ?? ''), 0, 10),
            'status' => (string) ($raw['status'] ?? ''),
            'automatic' => (bool) ($renew['automatic'] ?? false),
            'renew' => $renew,
        ];
    }

    /**
     * {@see decide()} fed from WHMCS.
     *
     * @param array<string, mixed> $info
     * @return array{action:string, months:int, left:int, paidThrough:string}
     */
    private static function plan(int $serviceId, array $info): array
    {
        $hosting = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        $paidThrough = substr((string) ($hosting->nextduedate ?? ''), 0, 10);
        // "Immediate" requests are cancelled by the next WHMCS daily cron.
        $leaving = Database::cancelRequests($serviceId)->where('type', 'Immediate')->exists();
        return self::decide(
            $leaving ? 'Cancelled' : (string) ($hosting->domainstatus ?? ''),
            (string) ($hosting->billingcycle ?? ''),
            $paidThrough,
            $info['expires'],
            date('Y-m-d'),
            $info['engaged']
        ) + ['paidThrough' => $paidThrough];
    }

    /**
     * Why this OVH account cannot be renewed through the API; [] when it can.
     *
     * @return list<string>
     */
    private static function problems(OvhClient $client): array
    {
        try {
            $rules = (array) (((array) $client->get('/auth/currentCredential'))['rules'] ?? []);
        } catch (\Throwable $e) {
            return ['The rights of the OVH key could not be read: ' . $e->getMessage()];
        }
        $missing = self::missingRights($rules);
        if ($missing !== []) {
            return ['The OVH key lacks these rights: ' . implode(', ', $missing) . '.'];
        }
        try {
            return self::paymentMethod($client) > 0 ? [] : ['The OVH account has no valid default payment method.'];
        } catch (\Throwable $e) {
            return ['The OVH payment method could not be read: ' . $e->getMessage()];
        }
    }

    private static function paymentMethod(OvhClient $client): int
    {
        $ids = (array) $client->get('/me/payment/method', ['default' => true, 'status' => 'VALID']);
        return (int) (reset($ids) ?: 0);
    }

    /**
     * Switch OVH auto-renew off, remembering that it was the module that did it
     * ({@see handBack()}).
     *
     * @param array<string, mixed> $info
     */
    private static function goManual(OvhClient $client, int $serviceId, string $serviceName, array $info): void
    {
        if ($info['automatic']) {
            Database::setMeta('renew_manual:' . $serviceId, '1');
            Database::setMeta(self::rescueKey($serviceId), '');
            Lifecycle::putRenewVerified($client, $serviceName, Lifecycle::renewFlags('cancel', $info['renew']), false);
        }
    }

    /**
     * The module no longer manages this service (setting switched off, moved to
     * another product, one-time cycle): if it was the one that switched OVH
     * auto-renew off, switch it back on. Never for a service that is leaving.
     *
     * @param array<string, mixed> $params
     */
    private static function handBack(array $params, int $serviceId): void
    {
        $mark = 'renew_manual:' . $serviceId;
        if (Database::getMeta($mark, '') !== '1' || !Helper::isServiceActive($serviceId)
            || !empty(Database::getServer($serviceId)['delete_at_expiration'])
            || Database::cancelRequests($serviceId)->exists()) {
            return;
        }
        $serviceName = Lifecycle::serviceName($params);
        if ($serviceName === null) {
            return;
        }
        try {
            $client = OvhClient::fromParams($params);
            self::closeRenewed($serviceId, self::info($client, $serviceName)['expires']);
            // A renewal just bought by hand: let OVH register it first.
            $busy = Capsule::table(Database::ORDERS)->where('service_id', $serviceId)->where('kind', self::KIND)
                ->whereIn('status', ['ordering', 'unpaid', 'checking'])
                ->where('updated_at', '>', date('Y-m-d H:i:s', time() - 86400))->exists();
            if ($busy) {
                return;
            }
            Lifecycle::ensureAutoRenew($client, $serviceName);
            Database::setMeta($mark, '');
            Helper::log('renewal:handback', ['service' => $serviceName], 'OVH auto-renew restored', true, $serviceId);
        } catch (\Throwable $e) {
            Helper::log('renewal:handback', ['service' => $serviceName], $e->getMessage(), false, $serviceId);
        }
    }

    /** Remember (or forget) that WHMCS wanted this service running again. */
    public static function wantUnsuspend(int $serviceId, bool $want): void
    {
        Database::setMeta('renew_unsuspend:' . $serviceId, $want ? '1' : '');
    }

    /**
     * A late payer's VPS cannot start until OVH has processed the renewal, so the
     * unsuspend WHMCS asked for is repeated once the new expiry is in.
     */
    private static function finishUnsuspend(int $serviceId): void
    {
        if (Database::getMeta('renew_unsuspend:' . $serviceId, '') !== '1' || !function_exists('localAPI')) {
            return;
        }
        self::wantUnsuspend($serviceId, false);
        if (Capsule::table('tblhosting')->where('id', $serviceId)->value('domainstatus') === 'Suspended') {
            $result = localAPI('ModuleUnsuspend', ['serviceid' => $serviceId]);
            Helper::log('renewal:unsuspend', ['service_id' => $serviceId], $result, ($result['result'] ?? '') === 'success', $serviceId);
        }
    }

    /**
     * @param array<string, mixed> $info
     * @return array{period:string, services:list<int>, price:float, currency:string}
     */
    private static function offer(OvhClient $client, array $info, int $months): array
    {
        if ($info['id'] <= 0) {
            throw new \RuntimeException('OVH returned no serviceId for this VPS.');
        }
        $offer = self::pickOffer((array) $client->get('/service/' . $info['id'] . '/renew', ['includeOptions' => true]), $info['id'], $months);
        if ($offer === null) {
            throw new \RuntimeException('OVH offers no renewal of ' . $months . ' month(s) or less for this VPS; renew it in the OVH Manager.');
        }
        return $offer;
    }

    /**
     * Order and pay one renewal, or carry on with the one already open.
     *
     * @param array<string, mixed> $info
     */
    private static function buy(OvhClient $client, int $serviceId, array $info, int $months, int $left): string
    {
        self::closeRenewed($serviceId, $info['expires']);
        $open = Capsule::table(Database::ORDERS)
            ->where('service_id', $serviceId)->where('kind', self::KIND)
            ->whereIn('status', ['ordering', 'unpaid', 'checking'])
            ->orderBy('id', 'desc')->first();
        if ($open) {
            $message = self::resume($client, $open, $left);
            if ($message !== null) {
                return $message;
            }
        }

        $offer = self::offer($client, $info, $months);
        $now = date('Y-m-d H:i:s');
        $rowId = (int) Capsule::table(Database::ORDERS)->insertGetId([
            'service_id' => $serviceId,
            'kind' => self::KIND,
            'status' => 'ordering',
            'expected_cost' => $offer['price'],
            'currency' => $offer['currency'],
            'request_json' => json_encode(['expires' => $info['expires']] + $offer),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        try {
            $order = (array) $client->post('/service/' . $info['id'] . '/renew', [
                'dryRun' => false,
                'duration' => $offer['period'],
                'services' => $offer['services'],
            ]);
        } catch (\Throwable $e) {
            // A 4xx is a refusal. Anything else may have created an order.
            if (OvhApiException::isRefusal($e)) {
                self::setOrder($rowId, ['status' => 'failed']);
            }
            throw $e;
        }
        $orderId = (string) ($order['orderId'] ?? '');
        if ($orderId === '') {
            throw new \RuntimeException('OVH returned no orderId for the renewal; check the orders in the OVH Manager.');
        }
        self::setOrder($rowId, [
            'order_id' => $orderId,
            'status' => 'unpaid',
            'expected_cost' => $order['priceWithTax']['value'] ?? $offer['price'],
        ]);
        return self::pay($client, $rowId, $orderId);
    }

    /** Continue an open renewal order; null when it is dead and a new one is safe. */
    private static function resume(OvhClient $client, object $row, int $left): ?string
    {
        $rowId = (int) $row->id;
        $age = time() - (int) strtotime((string) $row->updated_at);
        if ($row->status === 'ordering') {
            // OVH never confirmed the order, so it was never paid either. Leave a
            // day for it to show up before replacing it.
            if ($age < 86400) {
                throw new \RuntimeException('A renewal order got no answer from OVH; a new one is only placed after 24 hours.');
            }
            self::setOrder($rowId, ['status' => 'failed']);
            return null;
        }

        $orderId = (string) $row->order_id;
        $status = (string) $client->get('/me/order/' . rawurlencode($orderId) . '/status');
        if (in_array($status, ['cancelled', 'cancelling'], true)) {
            self::setOrder($rowId, ['status' => 'failed']);
            return null;
        }
        if ($status === 'notPaid' && $row->status === 'unpaid') {
            return self::pay($client, $rowId, $orderId);
        }
        if ($status === 'notPaid') {
            if ($age < self::PAYMENT_GRACE) {
                return 'Renewal order ' . $orderId . ' is waiting for the payment to register.';
            }
            // The bank or card turned the payment down.
            if ($left <= self::RESCUE_DAYS && $left >= 0) {
                throw new \RuntimeException('OVH did not accept the payment of renewal order ' . $orderId . '.');
            }
            self::alert('renew_unpaid_order:' . $row->service_id, 'OVH VPS: payment of renewal order ' . $orderId . ' did not go through',
                'The customer paid service #' . $row->service_id . ', but OVH still reports its renewal order ' . $orderId
                . ' as unpaid. The module keeps trying to pay that same order; check the payment method of the OVH account.');
            return self::pay($client, $rowId, $orderId);
        }
        if ($age > 86400) {
            self::alert('renew_stuck:' . $row->service_id, 'OVH VPS: renewal order ' . $orderId . ' is stuck',
                'The renewal of service #' . $row->service_id . ' was ordered and paid (OVH order ' . $orderId . ', status "'
                . $status . '") but the VPS expiry date has not moved. The module will not order it again; check it in the OVH Manager.');
        } elseif ($row->status !== 'checking') {
            self::setOrder($rowId, ['status' => 'checking']);
        }
        return 'Renewal order ' . $orderId . ' is being processed by OVH (' . $status . ').';
    }

    private static function pay(OvhClient $client, int $rowId, string $orderId): string
    {
        $method = self::paymentMethod($client);
        if ($method <= 0) {
            throw new \RuntimeException('The OVH account has no valid default payment method; renewal order ' . $orderId . ' is unpaid.');
        }
        try {
            $client->post('/me/order/' . rawurlencode($orderId) . '/pay', ['paymentMethod' => ['id' => $method]]);
        } catch (\Throwable $e) {
            // No answer: it may be paid. Ask OVH later instead of paying again.
            if (!OvhApiException::isRefusal($e)) {
                self::setOrder($rowId, ['status' => 'checking']);
            }
            throw $e;
        }
        self::setOrder($rowId, ['status' => 'checking']);
        return 'Renewal ordered and paid (OVH order ' . $orderId . ').';
    }

    /** Close open renewal orders whose expiry date OVH has since moved. */
    private static function closeRenewed(int $serviceId, string $expires): void
    {
        $rows = Capsule::table(Database::ORDERS)
            ->where('service_id', $serviceId)->where('kind', self::KIND)
            ->whereIn('status', ['ordering', 'unpaid', 'checking'])->get();
        foreach ($rows as $row) {
            $from = (string) (json_decode((string) $row->request_json, true)['expires'] ?? '');
            if ($from !== '' && $expires > $from) {
                self::setOrder((int) $row->id, ['status' => 'delivered']);
            }
        }
    }

    /** @param array<string, mixed> $data */
    private static function setOrder(int $rowId, array $data): void
    {
        Capsule::table(Database::ORDERS)->where('id', $rowId)->update($data + ['updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * A PAID service the module cannot renew: hand it back to OVH auto-renew, so
     * the customer never loses a VPS they paid for. Not while an order of ours
     * is paid and in progress, and never followed by a payment of our own.
     *
     * @param array<string, mixed> $info
     */
    private static function rescue(OvhClient $client, int $serviceId, string $serviceName, array $info, int $left, string $reason): void
    {
        $open = Capsule::table(Database::ORDERS)->where('service_id', $serviceId)->where('kind', self::KIND)
            ->whereIn('status', ['ordering', 'unpaid', 'checking'])->get();
        foreach ($open as $row) {
            if (self::mayBePaid($client, $row)) {
                if ($row->status !== 'checking') {
                    self::setOrder((int) $row->id, ['status' => 'checking']);
                }
                return;
            }
        }
        if ($left >= 0) {
            Lifecycle::ensureAutoRenew($client, $serviceName);
            Database::setMeta(self::rescueKey($serviceId), $info['expires']);
            foreach ($open as $row) {
                self::setOrder((int) $row->id, ['status' => 'failed']);
            }
        }
        self::alert('renew_rescue:' . $serviceId, 'URGENT - OVH VPS: service #' . $serviceId . ' must be renewed by hand',
            'The customer paid, but the module could not renew ' . $serviceName . ': ' . $reason . ' It expires at OVH on '
            . $info['expires'] . '. ' . ($left >= 0 ? 'OVH auto-renew was switched back on as a safety net. ' : '')
            . 'Check it in the OVH Manager now: OVH deletes an expired VPS after a few days.');
    }

    /** Whether OVH may have been paid for this order; when in doubt, yes. */
    private static function mayBePaid(OvhClient $client, object $row): bool
    {
        if ((string) $row->order_id === '') {
            return false; // never confirmed, so never paid
        }
        if ($row->status === 'checking' && time() - (int) strtotime((string) $row->updated_at) < self::PAYMENT_GRACE) {
            return true;
        }
        try {
            $status = (string) $client->get('/me/order/' . rawurlencode((string) $row->order_id) . '/status');
        } catch (\Throwable $e) {
            return true;
        }
        return !in_array($status, ['notPaid', 'cancelled', 'cancelling'], true);
    }

    private static function rescueKey(int $serviceId): string
    {
        return 'renew_rescue_exp:' . $serviceId;
    }

    /** Tell the customer (unless they cancelled) and the admin that it is about to lapse. */
    private static function notifyUnpaid(int $serviceId, string $label, string $expires, int $left): void
    {
        if (Database::cancelRequests($serviceId)->exists()) {
            return;
        }
        $stage = $left < 0 ? 'expired' : ($left <= 1 ? 'last' : 'first');
        $key = 'renew_notice:' . $serviceId . ':' . $stage;
        if (Database::getMeta($key) === $expires) {
            return;
        }
        Database::setMeta($key, $expires);
        if ($left >= 0) {
            AccessMail::sendRenewalDue($serviceId, $expires);
        }
        self::alert('renew_unpaid:' . $serviceId . ':' . $stage, 'OVH VPS: service ' . $label . ($left < 0 ? ' has expired unpaid' : ' expires unpaid on ' . $expires),
            'The customer has not paid the next period, so the module did not renew it at OVH. Expiry: ' . $expires
            . '. OVH suspends the VPS on that date and deletes its data a few days later. To keep it anyway, use "Renew Now" on the service page.');
    }

    /** @param list<string> $problems */
    private static function alertNotReady(array $problems): void
    {
        self::alert('renew_notready', 'OVH VPS: "Renew Only When Paid" cannot work yet',
            implode(' ', $problems) . ' Until this is fixed the module leaves OVH auto-renew as it is. See "OVH API credentials" in the module README.');
    }

    /** One admin email per subject key and day. */
    private static function alert(string $key, string $subject, string $body): void
    {
        $today = date('Y-m-d');
        if (Database::getMeta('alert:' . $key) === $today) {
            return;
        }
        Database::setMeta('alert:' . $key, $today);
        AccessMail::sendAdmin($subject, '<p>' . htmlspecialchars($body, ENT_QUOTES) . '</p>');
    }

    /** @return array{ok:bool, message:string} */
    private static function result(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => $message];
    }

    private static function isDate(string $date): bool
    {
        return preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/', $date) === 1;
    }

    /** Whole days from $a to $b (negative when $b is earlier). */
    private static function days(string $a, string $b): int
    {
        $utc = new \DateTimeZone('UTC');
        return (int) (new \DateTimeImmutable($a, $utc))->diff(new \DateTimeImmutable($b, $utc))->format('%r%a');
    }
}
