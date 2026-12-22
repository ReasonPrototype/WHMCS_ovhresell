<?php

namespace OvhVps;

use WHMCS\Database\Capsule;

/**
 * Sends the customer-facing access emails through WHMCS. The single place that
 * builds merge variables and calls localAPI('SendEmail'). The root password is
 * passed in memory and injected via customvars at send time, so it is NEVER
 * persisted (not in tblhosting, not in mod_ovhvps_servers) - see the spec.
 */
class AccessMail
{
    /**
     * Encode merge variables the way WHMCS SendEmail expects: a base64-encoded
     * serialized array. Empty input yields '' (so the caller can omit the param).
     * Pure: no WHMCS/DB dependency.
     *
     * @param array<string, scalar> $vars
     */
    public static function customvars(array $vars): string
    {
        return $vars === [] ? '' : base64_encode(serialize($vars));
    }

    /**
     * Send a WHMCS product email template for a service, optionally injecting
     * extra merge variables that are not stored on the service.
     *
     * @param array<string, scalar> $vars
     */
    public static function send(int $serviceId, string $templateName, array $vars = []): void
    {
        if ($serviceId <= 0 || !function_exists('localAPI')) {
            return;
        }
        $payload = ['messagename' => $templateName, 'id' => $serviceId];
        $cv = self::customvars($vars);
        if ($cv !== '') {
            $payload['customvars'] = $cv;
        }
        $result = localAPI('SendEmail', $payload);
        // Surface the real outcome: SendEmail returns ['result' => 'success'|'error'].
        // A missing template (e.g. before ensureEmailTemplate has run) fails here, so
        // never log a blind 'sent' that hides it.
        $ok = (($result['result'] ?? '') === 'success');
        Helper::log('accessmail', ['service_id' => $serviceId, 'template' => $templateName], $result, $ok, $serviceId);
    }

    /**
     * Initial/after-reinstall access details, sent for every image family. The
     * password and the (non-secret) access fields are injected at send time;
     * nothing is stored. $details carries os, ipv4, ipv6, ssh_user, service_url.
     *
     * @param array<string, scalar> $details
     */
    public static function sendAccessReady(int $serviceId, string $password, array $details = []): void
    {
        self::send($serviceId, Database::EMAIL_TEMPLATE, array_merge($details, ['root_password' => $password]));
    }

    /** n8n URL email, sent IN ADDITION to the access email when the installed image is n8n. */
    public static function sendN8nReady(int $serviceId): void
    {
        self::send($serviceId, Database::EMAIL_TEMPLATE_N8N);
    }

    /** Docker quick-start email, sent IN ADDITION to the access email when the installed image is Docker. */
    public static function sendDockerReady(int $serviceId): void
    {
        self::send($serviceId, Database::EMAIL_TEMPLATE_DOCKER);
    }

    /**
     * Windows delivery: the VPS is online, but the module never knows the
     * Windows password (OVH mails it to the OVH account owner), so the
     * customer gets a credential-free heads-up and the admin delivers the
     * login manually (see sendAdminManualAccess).
     */
    public static function sendWindowsReady(int $serviceId): void
    {
        self::send($serviceId, Database::EMAIL_TEMPLATE_WINDOWS);
    }

    /**
     * Pure builder for the reseller notification sent when a Windows VPS
     * comes online and needs manual credential delivery. Admin-facing, so
     * English only (per project convention). Pure: no WHMCS/DB dependency.
     *
     * @return array{subject:string, body:string}
     */
    public static function adminManualAccessMessage(int $serviceId, string $domain, string $os, string $ip): array
    {
        $label = '#' . $serviceId . ($domain !== '' ? ' (' . $domain . ')' : '');
        $body = '<p>Service ' . $label . ' was delivered with a Windows image ('
            . $os . ') and is now online at ' . $ip . '.</p>'
            . '<p>The module cannot set or email Windows credentials: OVH sent the '
            . 'administrator password to the OVH account email at install time, and '
            . 'it is also available in the OVH Manager. Please deliver the login '
            . 'details to the customer manually.</p>'
            . '<p>The service was marked with access state "manual"; the customer '
            . 'received a heads-up email without credentials and no credential email '
            . 'will be sent automatically.</p>';
        return [
            'subject' => 'OVH VPS: manual access delivery needed for service ' . $label,
            'body' => $body,
        ];
    }

    /**
     * Notify the WHMCS admins (the reseller) that a Windows VPS is online and
     * its credentials must be delivered manually. Uses the SendAdminEmail API
     * with a custom message, so no admin template setup is required.
     */
    public static function sendAdminManualAccess(int $serviceId, string $domain, string $os, string $ip): void
    {
        if ($serviceId <= 0) {
            return;
        }
        $msg = self::adminManualAccessMessage($serviceId, $domain, $os, $ip);
        self::sendAdmin($msg['subject'], $msg['body']);
    }

    /**
     * Email the WHMCS admins with a custom message (no template setup needed),
     * logging the real outcome like every other module email.
     */
    public static function sendAdmin(string $subject, string $body): void
    {
        if (!function_exists('localAPI')) {
            return;
        }
        $result = localAPI('SendAdminEmail', [
            'customsubject' => $subject,
            'custommessage' => $body,
            'type' => 'system',
        ]);
        Helper::log('adminmail', ['subject' => $subject], $result, ($result['result'] ?? '') === 'success');
    }

    /** The VPS expires at OVH on $expires (Y-m-d) and the next period is unpaid. */
    public static function sendRenewalDue(int $serviceId, string $expires): void
    {
        self::send($serviceId, Database::EMAIL_TEMPLATE_RENEWAL, ['expiry_date' => date('d/m/Y', (int) strtotime($expires))]);
    }

    /** Confirmation after a customer-chosen password change (no password echoed). */
    public static function sendPasswordChanged(int $serviceId): void
    {
        self::send($serviceId, Database::EMAIL_TEMPLATE_PWCHANGED);
    }

    /** Model upgrade complete: the new product's description carries the specs. */
    public static function sendUpgradeComplete(int $serviceId): void
    {
        self::send($serviceId, Database::EMAIL_TEMPLATE_UPGRADE, ['product_specs' => self::productSpecs($serviceId)]);
    }

    /** The new product's description (tblproducts.description) for the service, or ''. */
    private static function productSpecs(int $serviceId): string
    {
        $pid = (int) Capsule::table('tblhosting')->where('id', $serviceId)->value('packageid');
        if ($pid <= 0) {
            return '';
        }
        return (string) Capsule::table('tblproducts')->where('id', $pid)->value('description');
    }
}
