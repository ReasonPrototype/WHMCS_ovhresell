<?php

// End-to-end billing scenarios on a real database (SQLite) with a simulated
// OVH: what is bought, when, and what happens when OVH does not answer.
// Needs the dev dependencies ("composer install").

namespace OvhVps {
    class OvhClient
    {
        /** @var list<array{0:string,1:string,2:mixed}> */
        public static array $calls = [];
        /** @var array<string,mixed> */
        public static array $vps = [];
        /** @var array<string,int> "METHOD path" => HTTP status to fail with (0 = timeout) */
        public static array $fail = [];
        public static array $rules = [];
        public static string $orderStatus = 'notPaid';
        public static $cartReadOnly = false;
        /** Offers for GET /service/7/renew */
        public static array $periods = ['P1M'];

        public static function fromParams(array $params): self
        {
            return new self();
        }

        public static function count(string $method, string $path): int
        {
            return count(array_filter(self::$calls, static fn ($c) => $c[0] === $method && fnmatch($path, $c[1]) && empty($c[2]['dryRun'])));
        }

        private function call(string $method, string $path, ?array $body)
        {
            self::$calls[] = [$method, $path, $body];
            foreach (self::$fail as $where => $code) {
                if (fnmatch($where, $method . ' ' . $path) && empty($body['dryRun'])) {
                    throw new OvhApiException('simulated ' . $code, $code);
                }
            }
        }

        public function get(string $path, ?array $query = null)
        {
            $this->call('GET', $path, $query);
            return match (true) {
                $path === '/auth/currentCredential' => ['rules' => self::$rules],
                $path === '/me/payment/method' => [55],
                str_ends_with($path, '/serviceInfos') => self::$vps,
                $path === '/service/7/renew' => array_map(static fn ($p) => ['renewPeriod' => $p, 'strategies' => [['services' => [7, 8], 'price' => ['value' => 9.5, 'currencyCode' => 'EUR']]]], self::$periods),
                str_ends_with($path, '/status') => self::$orderStatus,
                $path === '/order/cart/cart1' => self::$cartReadOnly === null ? throw new OvhApiException('gone', 404) : ['readOnly' => self::$cartReadOnly],
                default => [],
            };
        }

        public function post(string $path, ?array $body = null)
        {
            $this->call('POST', $path, $body);
            return match (true) {
                $path === '/service/7/renew' => ['orderId' => 900 + self::count('POST', '/service/7/renew'), 'priceWithTax' => ['value' => 11.7, 'text' => '11.70 EUR']],
                $path === '/order/cart' => ['cartId' => 'cart1'],
                str_ends_with($path, '/vps') => ['itemId' => 3],
                str_ends_with($path, '/checkout') => ['orderId' => 700],
                default => [],
            };
        }

        public function delete(string $path, ?array $body = null)
        {
            $this->call('DELETE', $path, $body);
        }

        public function put(string $path, ?array $body = null)
        {
            $this->call('PUT', $path, $body);
            self::$vps['renew'] = $body['renew'];
        }
    }

    // Provisioning polls OVH with sleep(); not in a test.
    function sleep(int $seconds): void
    {
    }
}

namespace {
    require __DIR__ . '/assert.php';
    require __DIR__ . '/../lib/bootstrap.php';
    if (!class_exists(\Illuminate\Database\Capsule\Manager::class)) {
        echo "SKIPPED: run \"composer install\" first (dev dependencies).\n";
        exit(1);
    }
    class_alias(\Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');

    use OvhVps\AdminActions;
    use OvhVps\Cron;
    use OvhVps\Database;
    use OvhVps\Helper;
    use OvhVps\Lifecycle;
    use OvhVps\OvhClient;
    use OvhVps\Provisioning;
    use OvhVps\Renewal;
    use WHMCS\Database\Capsule;

    $mails = [];
    function localAPI(string $command, array $args): array
    {
        $GLOBALS['mails'][] = $command . ':' . ($args['messagename'] ?? $args['customsubject'] ?? '');
        return ['result' => 'success', 'password' => $args['password2'] ?? ''];
    }

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    $make = static function (string $table, array $columns): void {
        Capsule::schema()->create($table, static function ($t) use ($columns): void {
            $t->increments('id');
            foreach ($columns as $c) {
                $t->string($c)->nullable();
            }
        });
    };
    $configCols = array_map(static fn (int $i): string => 'configoption' . $i, range(1, 24));
    $make('tblhosting', ['userid', 'packageid', 'server', 'domain', 'domainstatus', 'billingcycle', 'nextduedate']);
    $make('tblproducts', array_merge(['name', 'servertype', 'servergroup'], $configCols));
    $make('tblservers', ['type', 'hostname', 'username', 'password', 'accesshash']);
    $make('tblcancelrequests', ['relid', 'type']);
    Capsule::table('tblservers')->insert(['type' => 'ovhvps', 'hostname' => 'ovh-eu', 'username' => 'k', 'password' => 's', 'accesshash' => str_repeat('a', 32)]);

    $day = static fn (int $offset): string => date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days'));
    $vps = 'vps-abc.vps.ovh.net';
    $rule = static fn (string $m, string $p): array => ['method' => $m, 'path' => $p];
    $newKey = [$rule('GET', '/*'), $rule('POST', '/*'), $rule('PUT', '/*')];

    /** One Active service with a VPS: OVH expires in $expires days, customer paid for $paid days. */
    $reset = static function (int $expires, int $paid, array $hosting = [], string $mode = 'on') use ($day, $vps, $newKey, &$mails): void {
        Helper::init();
        foreach (['tblhosting', 'tblproducts', 'tblcancelrequests', Database::ORDERS, Database::SERVERS, Database::META] as $t) {
            Capsule::table($t)->delete();
        }
        Capsule::table('tblproducts')->insert(['id' => 1, 'servertype' => 'ovhvps', 'configoption2' => 'vps-2025-model1', 'configoption6' => 'GRA', 'configoption9' => $mode]);
        Capsule::table('tblhosting')->insert($hosting + ['id' => 1, 'userid' => 1, 'packageid' => 1, 'server' => 1, 'domainstatus' => 'Active', 'billingcycle' => 'Monthly', 'nextduedate' => $day($paid)]);
        Database::upsertServer(1, ['service_name' => $vps]);
        Capsule::table(Database::ORDERS)->insert(['service_id' => 1, 'kind' => 'create', 'order_id' => '700', 'status' => 'delivered']);
        OvhClient::$vps = ['serviceId' => 7, 'expiration' => $day($expires), 'status' => 'ok', 'renew' => ['automatic' => true, 'forced' => false]];
        OvhClient::$calls = OvhClient::$fail = $mails = [];
        OvhClient::$rules = $newKey;
        OvhClient::$orderStatus = 'notPaid';
        OvhClient::$periods = ['P1M'];
        OvhClient::$cartReadOnly = false;
    };
    $ordered = static fn (): int => OvhClient::count('POST', '/service/7/renew');
    $paid = static fn (): int => OvhClient::count('POST', '/me/order/*/pay');
    $auto = static fn (): bool => (bool) OvhClient::$vps['renew']['automatic'];
    $age = static fn (int $hours) => Capsule::table(Database::ORDERS)->update(['updated_at' => date('Y-m-d H:i:s', time() - $hours * 3600)]);
    $status = static fn () => Capsule::table(Database::ORDERS)->where('kind', 'renew')->orderByDesc('id')->value('status');

    // --- The reported loss: a customer who stays one month ------------------
    $reset(30, 30);
    Renewal::settle(new OvhClient(), $vps, 1);
    check('delivery switches OVH auto-renew off', $auto(), false);
    $reset(4, 4);
    Renewal::sync(1);
    check('customer does not pay month 2: nothing is bought', [$ordered(), $paid(), $auto()], [0, 0, false]);
    check('customer and admin are warned', count(preg_grep('/Renewal Due|expires unpaid/', $mails)), 2);
    Renewal::sync(1);
    check('and warned only once', count(preg_grep('/Renewal Due|expires unpaid/', $mails)), 2);

    // --- Paid ----------------------------------------------------------------
    $reset(4, 34);
    $r = Renewal::sync(1);
    check('customer paid month 2: one order, paid once', [$r['ok'], $ordered(), $paid()], [true, 1, 1]);
    check('payment uses the default method', array_values(array_filter(OvhClient::$calls, static fn ($c) => str_ends_with($c[1], '/pay')))[0][2], ['paymentMethod' => ['id' => 55]]);
    OvhClient::$orderStatus = 'delivering';
    Renewal::sync(1);
    Renewal::sync(1);
    check('while OVH processes it, nothing is bought again', [$ordered(), $paid()], [1, 1]);
    OvhClient::$vps['expiration'] = $day(34);
    Renewal::sync(1);
    check('new expiry closes the order', [$status(), $ordered()], ['delivered', 1]);

    $reset(4, 34);
    Capsule::table(Database::ORDERS)->insert(['service_id' => 1, 'kind' => 'renew', 'status' => 'failed']);
    check('a renewal row never hides the original order', Provisioning::getOrder(1)['order_id'], '700');

    $reset(4, 34);
    Database::setMeta('renewal_last_run', (string) time());
    Renewal::runIfDue();
    check('cron pass is throttled', $ordered(), 0);
    Renewal::runSoon();
    Renewal::runIfDue();
    check('cron pass renews', $ordered(), 1);

    // --- Failures around the payment ------------------------------------------
    $reset(6, 36);
    OvhClient::$fail = ['POST /me/order/*/pay' => 0];
    check('payment without answer is reported', Renewal::sync(1)['ok'], false);
    OvhClient::$fail = [];
    Renewal::sync(1);
    check('no answer to the payment: not paid again right away', $paid(), 1);
    $age(2);
    Renewal::sync(1);
    check('still unpaid at OVH later: pays the SAME order', [$ordered(), $paid(), $status()], [1, 2, 'checking']);

    $reset(1, 31);
    Renewal::sync(1);
    $age(2);
    Renewal::sync(1);
    check('payment turned down on the last day: back to auto-renew + urgent email', [$auto(), $status(), count(preg_grep('/URGENT/', $mails))], [true, 'failed', 1]);

    $reset(1, 31);
    OvhClient::$fail = ['POST /me/order/*/pay' => 0];
    Renewal::sync(1);
    OvhClient::$fail = [];
    OvhClient::$orderStatus = 'delivering';
    OvhClient::$vps['expiration'] = $day(-1);
    $age(2);
    Renewal::sync(1);
    check('an order that may be paid is never replaced', [$ordered(), $paid(), $auto()], [1, 1, false]);

    $reset(6, 36);
    OvhClient::$fail = ['POST /me/order/*/pay' => 0];
    Renewal::sync(1);
    OvhClient::$fail = [];
    OvhClient::$orderStatus = 'delivered';
    Renewal::sync(1);
    check('payment did go through: not paid again', $paid(), 1);

    $reset(6, 36);
    OvhClient::$fail = ['POST /service/7/renew' => 0];
    Renewal::sync(1);
    OvhClient::$fail = [];
    Renewal::sync(1);
    check('order without answer is not repeated the same day', $ordered(), 1);

    $reset(1, 31);
    OvhClient::$fail = ['POST /service/7/renew' => 400];
    Renewal::sync(1);
    check('paid but not renewable on the last day: back to OVH auto-renew', $auto(), true);
    check('with an urgent admin email', count(preg_grep('/URGENT/', $mails)), 1);
    OvhClient::$fail = [];
    Renewal::sync(1);
    check('and the module does not also pay', [$ordered(), $paid(), $auto()], [1, 0, true]);
    OvhClient::$vps['renew']['automatic'] = false;
    Renewal::sync(1);
    check('unless auto-renew was switched off again', $paid(), 1);

    $reset(4, 34);
    OvhClient::$periods = ['P1Y'];
    Renewal::sync(1);
    check('never buys a year for one paid month', $ordered(), 0);

    // --- Key without the new rights -------------------------------------------
    $reset(30, 30);
    OvhClient::$rules = [$rule('GET', '/me*'), $rule('PUT', '/vps*')];
    Renewal::settle(new OvhClient(), $vps, 1);
    Renewal::sync(1);
    check('old key: auto-renew stays on, admin told', [$auto(), count(preg_grep('/cannot work yet/', $mails))], [true, 1]);

    // --- Cancellation and suspension ------------------------------------------
    $reset(4, 13);
    Capsule::table('tblcancelrequests')->insert(['relid' => 1, 'type' => 'End of Billing Period']);
    Renewal::sync(1);
    check('cancelled at period end but paid past the OVH expiry: kept', $ordered(), 1);
    $reset(4, 34);
    Capsule::table('tblcancelrequests')->insert(['relid' => 1, 'type' => 'Immediate']);
    Renewal::sync(1);
    check('immediate cancellation: not renewed', $ordered(), 0);
    $reset(4, 4);
    Capsule::table('tblcancelrequests')->insert(['relid' => 1, 'type' => 'End of Billing Period']);
    Renewal::sync(1);
    check('a leaving customer is not asked to pay', count(preg_grep('/Email/', $mails)), 0);

    $reset(-1, 29, ['domainstatus' => 'Suspended']);
    Lifecycle::unsuspend(Helper::paramsForService(1));
    check('late payer: renewed, auto-renew stays off', [$paid(), $auto()], [1, false]);
    $reset(10, 40, [], '');
    Lifecycle::unsuspend(Helper::paramsForService(1));
    Renewal::sync(1);
    check('option off: old behaviour, module buys nothing', [$auto(), $ordered()], [true, 0]);
    $reset(300, 300, ['billingcycle' => 'Annually']);
    Renewal::sync(1);
    check('annual with months to go is not touched', [$auto(), OvhClient::count('PUT', '*')], [true, 0]);

    // --- Late payer whose VPS cannot start until OVH processes the renewal --------
    $reset(-1, 29, ['domainstatus' => 'Suspended']);
    OvhClient::$fail = ['POST */start' => 400];
    Lifecycle::unsuspend(Helper::paramsForService(1));
    OvhClient::$fail = [];
    OvhClient::$orderStatus = 'delivering';
    Renewal::sync(1);
    check('unsuspend waits for OVH', preg_grep('/ModuleUnsuspend/', $mails), []);
    OvhClient::$vps['expiration'] = $day(29);
    Renewal::sync(1);
    Renewal::sync(1);
    check('and is repeated once when the renewal is in', count(preg_grep('/ModuleUnsuspend/', $mails)), 1);
    $reset(10, 40, ['domainstatus' => 'Suspended']);
    Renewal::sync(1);
    check('a suspension nobody asked to lift stays', preg_grep('/ModuleUnsuspend/', $mails), []);

    // --- Option switched off again ---------------------------------------------------
    $reset(20, 20);
    Renewal::sync(1);
    Capsule::table('tblproducts')->update(['configoption9' => '']);
    $before = $auto();
    Renewal::sync(1);
    check('option switched off: OVH auto-renew comes back', [$before, $auto()], [false, true]);
    $reset(20, 20);
    Renewal::sync(1);
    Capsule::table('tblproducts')->update(['configoption9' => '']);
    Capsule::table('tblcancelrequests')->insert(['relid' => 1, 'type' => 'End of Billing Period']);
    Renewal::sync(1);
    check('but not for a customer who is leaving', $auto(), false);

    // --- Admin buttons -----------------------------------------------------------
    $reset(20, 20);
    $check = AdminActions::dispatch('admin_check_renewal', Helper::paramsForService(1));
    check('Check Renewal buys nothing', [$check['status'], $ordered(), $paid()], ['OK', 0, 0]);
    $ask = AdminActions::dispatch('admin_renew_now', Helper::paramsForService(1));
    check('Renew Now asks first', [$ask['status'], $ordered()], ['Confirm', 0]);
    $go = AdminActions::dispatch('admin_renew_now', Helper::paramsForService(1), ['confirm' => $ask['data']['confirm']]);
    check('Renew Now buys once confirmed', [$go['status'], $ordered(), $paid()], ['OK', 1, 1]);
    Capsule::table('tblproducts')->update(['configoption9' => '']);
    OvhClient::$vps['expiration'] = $day(50);
    Renewal::sync(1);
    check('Renew Now on a product without the option: auto-renew comes back', $auto(), true);

    // --- Buying the VPS: no answer at checkout -----------------------------------
    $new = static function () use ($reset, $day): array {
        $reset(30, 30, ['domainstatus' => 'Pending']);
        Capsule::table(Database::ORDERS)->delete();
        Capsule::table(Database::SERVERS)->delete();
        Database::saveAvailability('ovh-eu', 'PT', 'vps-2025-model1', true, [['datacenter' => 'GRA', 'linux' => true, 'windows' => true]], '', $day(0));
        return Helper::paramsForService(1);
    };
    $bought = static fn (): int => OvhClient::count('POST', '*/checkout');

    $p = $new();
    $r = Provisioning::order($p);
    check('normal order', [$r['success'], $r['status'], $bought()], [true, 'provisioning', 1]);
    check('a new VPS gets its access set up', Database::getServer(1)['access_state'], 'none');
    Provisioning::order($p);
    check('ordering again does not buy again', $bought(), 1);

    $p = $new();
    OvhClient::$fail = ['POST */checkout' => 0];
    OvhClient::$cartReadOnly = true;
    $r = Provisioning::order($p);
    Provisioning::order($p);
    check('timeout but OVH took the order: not bought twice', [$r['success'], $bought()], [true, 1]);

    $p = $new();
    OvhClient::$fail = ['POST */checkout' => 0];
    check('timeout with the cart still open: OVH may be working on it', Provisioning::order($p)['status'], 'unconfirmed');
    OvhClient::$fail = [];
    OvhClient::$cartReadOnly = true;
    check('it was: not bought twice', [Provisioning::order($p)['success'], $bought()], [true, 1]);

    $p = $new();
    OvhClient::$fail = ['POST */checkout' => 0];
    Provisioning::order($p);
    OvhClient::$fail = [];
    $age(1);
    Provisioning::order($p);
    check('open cart an hour later: deleted, then ordered', [OvhClient::count('DELETE', '/order/cart/cart1'), $bought()], [1, 2]);

    $p = $new();
    OvhClient::$fail = ['POST */checkout' => 0];
    OvhClient::$cartReadOnly = null;
    check('timeout, OVH cannot tell: stops', Provisioning::order($p)['status'], 'unconfirmed');
    OvhClient::$fail = [];
    $ask = AdminActions::dispatch('admin_retry_provision', $p);
    check('retry asks the admin to check first', [$ask['status'], $bought()], ['Confirm', 1]);
    AdminActions::dispatch('admin_retry_provision', $p, ['confirm' => 'reorder']);
    check('and buys once confirmed', $bought(), 2);

    $p = $new();
    OvhClient::$fail = ['POST */checkout' => 400];
    check('refused by OVH: plain failure', Provisioning::order($p)['status'], 'failed');
    check('a VPS assigned by hand afterwards is never reinstalled', Database::getServer(1)['access_state'], null);
    OvhClient::$fail = [];
    check('and can be retried', Provisioning::order($p)['success'], true);

    Capsule::table(Database::SERVERS)->update(['service_name' => $vps]);
    Capsule::table(Database::ORDERS)->update(['order_id' => null, 'status' => 'failed']);
    $before = $bought();
    Provisioning::order($p);
    check('a service with a VPS set by hand is never ordered', $bought(), $before);

    // --- Suspended customers -------------------------------------------------------
    $reset(10, -5, ['domainstatus' => 'Suspended']);
    check('suspended service is not operable by the customer', Helper::isServiceActive(1), false);

    done();
}
