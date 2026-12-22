<?php

namespace OvhVps;

/**
 * Thrown when an OVH API call fails. The code carries the HTTP status when
 * available (e.g. 403 for forbidden checkout / missing scopes).
 */
class OvhApiException extends \RuntimeException
{
    /**
     * True when OVH answered and refused the request. Timeouts and 5xx are not
     * refusals: the request may have gone through, so an order must not be
     * blindly sent again.
     */
    public static function isRefusal(\Throwable $e): bool
    {
        return $e instanceof self && $e->getCode() >= 400 && $e->getCode() < 500 && $e->getCode() !== 408;
    }
}
