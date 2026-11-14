<?php

namespace SadAnalytics\Vendor\Stripe\Exception\OAuth;

/**
 * Implements properties and methods common to all (non-SPL) Stripe OAuth
 * exceptions.
 */
abstract class OAuthErrorException extends \SadAnalytics\Vendor\Stripe\Exception\ApiErrorException
{
    protected function constructErrorObject()
    {
        if (null === $this->jsonBody) {
            return null;
        }
        return \SadAnalytics\Vendor\Stripe\OAuthErrorObject::constructFrom($this->jsonBody);
    }
}
