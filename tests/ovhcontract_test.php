<?php

// Requests must match the published OVH API schema (eu.api.ovh.com/1.0/*.json).
// Uses a fake client that records calls instead of doing HTTP.
namespace OvhVps {
    class OvhClient
    {
        /** @var list<array{0:string,1:string,2:mixed}> */
        public static array $calls = [];

        public static function fromParams(array $params): self
        {
            return new self();
        }

        public function get(string $path, ?array $query = null)
        {
            self::$calls[] = ['GET', $path, $query];
            if ($path === '/order/upgrade/vps/vps-abc.vps.ovh.net') {
                return [['planCode' => 'vps-2027-model2']];
            }
            return [];
        }

        public function post(string $path, ?array $body = null)
        {
            self::$calls[] = ['POST', $path, $body];
            if (str_starts_with($path, '/order/upgrade/')) {
                return ['operation' => ['id' => 1], 'order' => ['orderId' => 555]];
            }
            return str_ends_with($path, '/getConsoleUrl') ? 'https://console.example/' : [];
        }
    }

    class Database
    {
        public const ORDERS = 'orders';
        public const SERVERS = 'servers';
        public const OPTION_MAP = 'option_map';

        public static function getServer(int $id): array
        {
            return ['service_name' => 'vps-abc.vps.ovh.net'];
        }

        public static function upsertServer(...$args): void
        {
        }

        public static function logTask(...$args): void
        {
        }
    }
}

namespace WHMCS\Database {
    class Capsule
    {
        public static function table(string $name): self
        {
            return new self();
        }

        public function __call(string $name, array $args): self
        {
            return $this;
        }
    }
}

namespace {
    require __DIR__ . '/assert.php';
    foreach (['Helper', 'Lifecycle', 'Actions', 'Upgrade', 'Provisioning', 'ConfigOptions'] as $class) {
        require __DIR__ . '/../lib/' . $class . '.php';
    }

    use OvhVps\Actions;
    use OvhVps\ConfigOptions;
    use OvhVps\Lifecycle;
    use OvhVps\OvhClient;
    use OvhVps\Upgrade;

    $params = ['serviceid' => 1];
    $vps = '/vps/vps-abc.vps.ovh.net';

    // services.confirmTermination.reason is service.TerminationReasonEnum.
    $r = Lifecycle::confirmTermination($params, 'tok');
    check('termination accepted', $r['success'], true);
    check('termination reason is a valid enum value', OvhClient::$calls[0][2], ['token' => 'tok', 'reason' => 'NOT_NEEDED_ANYMORE']);

    // GET /order/upgrade/vps/{serviceName}/{planCode} requires `quantity`.
    OvhClient::$calls = [];
    $r = Upgrade::plan(new OvhClient(), 1, 'vps-abc.vps.ovh.net', 'vps-2027-model2');
    $simulate = array_values(array_filter(OvhClient::$calls, static fn ($c) => $c[0] === 'GET' && str_contains($c[1], '/order/upgrade/')));
    check('upgrade offers come from order/upgrade (they carry a planCode)', $simulate[0][1] ?? null, '/order/upgrade/vps/vps-abc.vps.ovh.net');
    check('upgrade simulation sends quantity', $simulate[1][2] ?? null, ['quantity' => 1]);
    check('nested orderId is recognised', $r['success'], true);
    check('downgrade is still refused', Upgrade::plan(new OvhClient(), 1, 'vps-abc.vps.ovh.net', 'vps-2027-model1')['success'], false);

    // openConsoleAccess: deprecated, deletion date 2026-10-15.
    OvhClient::$calls = [];
    $r = Actions::dispatch('console', $params);
    check('console url returned', $r['data'], ['url' => 'https://console.example/']);
    check('console uses getConsoleUrl only', array_column(OvhClient::$calls, 1), [$vps . '/getConsoleUrl']);

    // The task id comes from the browser and must not steer the API path.
    OvhClient::$calls = [];
    $r = Actions::dispatch('task', $params, ['task_id' => '../../other.ovh.net/ips']);
    check('non-numeric task id refused', $r['status'], 'Error');
    check('non-numeric task id never reaches OVH', OvhClient::$calls, []);
    Actions::dispatch('task', $params, ['task_id' => '42']);
    check('numeric task id works', OvhClient::$calls[0][1] ?? null, $vps . '/tasks/42');

    // Panel licences would be billed to the reseller: never generate them.
    $families = ConfigOptions::sellableFamilies([
        ['family' => 'os', 'option_plan_code' => 'option-linux'],
        ['family' => 'cpanel', 'option_plan_code' => 'option-cpanel-30'],
        ['family' => 'plesk', 'option_plan_code' => 'option-plesk-webpro'],
        ['family' => 'snapshot', 'option_plan_code' => 'option-snapshot'],
    ]);
    check('os, cpanel and plesk addons are not offered', array_keys($families), ['snapshot']);

    done();
}
