<?php

namespace OvhVps;

use WHMCS\Database\Capsule;

/**
 * Admin-only management actions for a service, invoked from the admin service
 * panel ({@see ovhvps_AdminServicesTabFields}) via ajax.php. Kept separate from
 * {@see Actions} so these privileged operations are never reachable by clients.
 */
class AdminActions
{
    /**
     * @param array<string, mixed> $params Reconstructed server-module params.
     * @param array<string, mixed> $input
     * @return array{status:string, message:string, data:mixed}
     */
    public static function dispatch(string $action, array $params, array $input = []): array
    {
        Helper::init();
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $cfg = Helper::cfg($params);
        $endpoint = Helper::endpointKey($params);
        $subsidiary = strtoupper(trim($cfg['subsidiary'] ?: 'PT'));

        try {
            switch ($action) {
                case 'admin_sync_catalog':
                    $counts = Catalog::sync(OvhClient::fromParams($params), $endpoint, $subsidiary);
                    return self::ok('Catalog synced.', $counts);

                case 'admin_generate_options':
                    $planCode = trim($cfg['plan_code']);
                    if ($planCode === '') {
                        return self::err('Set the VPS Plan Code on the product first.');
                    }
                    return self::generateOptions($params, $input, $endpoint, $subsidiary, $planCode);

                case 'admin_retry_provision':
                    if (($input['confirm'] ?? '') === 'reorder') {
                        Provisioning::discardUnconfirmed($serviceId);
                    }
                    $res = Provisioning::order($params);
                    if ($res['status'] === 'unconfirmed') {
                        return self::confirm($res['message'], ['Continue ONLY if the OVH Manager shows no order for this service: this buys a new VPS.'], 'reorder');
                    }
                    return $res['success'] ? self::ok($res['message'], $res) : self::err($res['message']);

                case 'admin_set_servicename':
                    $name = trim((string) ($input['service_name'] ?? ''));
                    if ($name === '') {
                        return self::err('serviceName is required.');
                    }
                    Database::upsertServer($serviceId, ['service_name' => $name, 'state' => 'delivered']);
                    Capsule::table(Database::ORDERS)->where('service_id', $serviceId)->where('kind', 'create')->update(['status' => 'delivered']);
                    $access = Database::getServer($serviceId)['access_state'] ?? null;
                    return self::ok('serviceName set to ' . $name . '.' . ($access === null
                        ? ' The VPS is left untouched and no access email is sent; if it is new, use Reinstall on the client area page to deliver the access.'
                        : ''));

                case 'admin_confirm_termination':
                    $token = trim((string) ($input['token'] ?? ''));
                    if ($token === '') {
                        return self::err('Paste the termination token from the OVH email.');
                    }
                    $r = Lifecycle::confirmTermination($params, $token);
                    return $r['success'] ? self::ok($r['message']) : self::err($r['message']);

                case 'admin_stop_renew':
                    $serviceName = Lifecycle::serviceName($params);
                    if ($serviceName === null) {
                        return self::err('No serviceName for this service.');
                    }
                    Lifecycle::stopRenewal(OvhClient::fromParams($params), $serviceName);
                    Database::upsertServer($serviceId, ['delete_at_expiration' => 1]);
                    // OVH is paused; now schedule the WHMCS side too. Without this
                    // the service stays Active and keeps invoicing after OVH
                    // expires the VPS. The AddCancelRequest call re-fires our
                    // CancellationRequest hook, whose second stopRenewal is an
                    // idempotent no-op (renew.automatic is already false).
                    $plan = Cancellation::planStop(self::hasCancellationRequest($serviceId));
                    if ($plan['addRequest']) {
                        try {
                            if (!function_exists('localAPI')) {
                                throw new \RuntimeException('localAPI unavailable in this context');
                            }
                            $api = localAPI('AddCancelRequest', [
                                'serviceid' => $serviceId,
                                'type' => Cancellation::TYPE_END_OF_PERIOD,
                                'cancellationreason' => Cancellation::REASON,
                            ]);
                            if (($api['result'] ?? '') !== 'success') {
                                throw new \RuntimeException((string) ($api['message'] ?? 'unknown AddCancelRequest error'));
                            }
                            Helper::log('admin:stop_renew', ['service_id' => $serviceId], 'cancellation request registered', true, $serviceId);
                        } catch (\Throwable $e) {
                            Helper::log('admin:stop_renew', ['service_id' => $serviceId], $e->getMessage(), false, $serviceId);
                            return self::err(Cancellation::stopRegisterFailed($e->getMessage()));
                        }
                    }
                    return self::ok($plan['message']);

                case 'admin_resume_renew':
                    $serviceName = Lifecycle::serviceName($params);
                    if ($serviceName === null) {
                        return self::err('No serviceName for this service.');
                    }
                    Renewal::settle(OvhClient::fromParams($params), $serviceName, $serviceId);
                    Renewal::runSoon();
                    Database::upsertServer($serviceId, ['delete_at_expiration' => 0]);
                    // Take the WHMCS-side cancellation back out, otherwise WHMCS
                    // still cancels the service at its due date.
                    $plan = Cancellation::planResume(self::hasCancellationRequest($serviceId));
                    if ($plan['removeRequest']) {
                        Database::cancelRequests($serviceId)->delete();
                        Helper::log('admin:resume_renew', ['service_id' => $serviceId], 'cancellation request removed', true, $serviceId);
                    }
                    $note = Renewal::enabled($params) ? ' This product renews only when paid: OVH auto-renew stays off when the module can renew it itself.' : '';
                    return self::ok($plan['message'] . $note);

                case 'admin_check_renewal':
                case 'admin_renew_now':
                    $serviceName = Lifecycle::serviceName($params);
                    if ($serviceName === null) {
                        return self::err('No serviceName for this service.');
                    }
                    $check = Renewal::check($params, $serviceName);
                    if ($action === 'admin_check_renewal') {
                        return self::ok(implode(' | ', $check['lines']));
                    }
                    if ($check['confirm'] === '') {
                        return self::err(implode(' | ', $check['lines']));
                    }
                    if (($input['confirm'] ?? '') !== $check['confirm']) {
                        return self::confirm('This BUYS one renewal at OVH now and charges your OVH account:', $check['lines'], $check['confirm']);
                    }
                    $res = Renewal::force($params, $serviceName);
                    return $res['ok'] ? self::ok($res['message']) : self::err($res['message']);

                case 'admin_resync_info':
                    $serviceName = Lifecycle::serviceName($params);
                    if ($serviceName === null) {
                        return self::err('No serviceName yet.');
                    }
                    $info = Actions::info(OvhClient::fromParams($params), $serviceName);
                    Database::upsertServer($serviceId, [
                        'state' => $info['state'] ?? null,
                        'ip_main' => $info['ip'] ?? null,
                        'datacenter' => $info['zone'] ?? null,
                    ]);
                    return self::ok('Service info refreshed.', $info);

                case 'admin_check_availability':
                    $counts = Availability::refresh();
                    return self::ok('Availability refreshed: ' . $counts['inStock'] . ' in stock, ' . $counts['outOfStock'] . ' out of stock.', $counts);

                case 'admin_check_watchdog':
                    // Forced, un-throttled run of the catalog watchdog (testing
                    // aid); the cron runs the same check daily. 0 alerts means
                    // no change, or the current change was already emailed.
                    $res = Watchdog::run();
                    return self::ok('Catalog watchdog ran: ' . $res['groups'] . ' group(s) checked, ' . $res['alerted'] . ' alert(s) sent.', $res);

                case 'admin_clear_image_cache':
                    // Drop the 24h cache of OVH reinstall images for this VPS so the
                    // next Reinstall tab open rebuilds it live (useful for testing).
                    $serviceName = Lifecycle::serviceName($params);
                    if ($serviceName === null) {
                        return self::err('No serviceName yet; nothing is cached.');
                    }
                    Images::forget($serviceName);
                    return self::ok('Reinstall image cache cleared; it rebuilds on the next Reinstall tab open.');

                case 'admin_order_info':
                    return self::ok('', [
                        'order' => Provisioning::getOrder($serviceId),
                        'server' => Database::getServer($serviceId),
                    ]);

                case 'admin_setup_options':
                    $planCode = trim($cfg['plan_code']);
                    if ($planCode === '') {
                        return self::err('Set the VPS Plan Code on the product first.');
                    }
                    Catalog::sync(OvhClient::fromParams($params), $endpoint, $subsidiary);
                    return self::generateOptions($params, $input, $endpoint, $subsidiary, $planCode);

                default:
                    return self::err('Unknown admin action: ' . $action);
            }
        } catch (\Throwable $e) {
            Helper::log('admin:' . $action, ['service_id' => $serviceId], $e->getMessage(), false, $serviceId);
            return self::err($e->getMessage());
        }
    }

    /**
     * Generate the configurable options, but never change an existing set
     * before the admin has confirmed the exact list of changes. If the catalog
     * moved in between, the new list is shown instead of being applied.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $input
     * @return array{status:string, message:string, data:mixed}
     */
    private static function generateOptions(array $params, array $input, string $endpoint, string $subsidiary, string $planCode): array
    {
        $pid = (int) ($params['pid'] ?? 0);
        $preview = ConfigOptions::preview($pid, $endpoint, $subsidiary, $planCode);
        if ($preview['lines'] !== [] && (string) ($input['confirm'] ?? '') !== $preview['confirm']) {
            return self::confirm('Review the changes to the configurable options; nothing was changed yet:', $preview['lines'], $preview['confirm']);
        }
        return self::ok('Configurable options generated.', ConfigOptions::generate($pid, $endpoint, $subsidiary, $planCode));
    }

    /**
     * Whether any cancellation request is on file for this service. WHMCS keeps
     * the row after processing, so on an Active service any row means "pending"
     * (which is also how the WHMCS admin UI reports it).
     */
    private static function hasCancellationRequest(int $serviceId): bool
    {
        return Database::cancelRequests($serviceId)->exists();
    }

    /**
     * @param mixed $data
     * @return array{status:string, message:string, data:mixed}
     */
    private static function ok(string $message, $data = null): array
    {
        return ['status' => 'OK', 'message' => $message, 'data' => $data];
    }

    /**
     * Ask the admin to confirm; the panel repeats the action with $code.
     *
     * @param list<string> $lines
     * @return array{status:string, message:string, data:mixed}
     */
    private static function confirm(string $message, array $lines, string $code): array
    {
        return ['status' => 'Confirm', 'message' => $message, 'data' => ['lines' => $lines, 'confirm' => $code]];
    }

    /**
     * @return array{status:string, message:string, data:mixed}
     */
    private static function err(string $message): array
    {
        return ['status' => 'Error', 'message' => $message, 'data' => null];
    }
}
