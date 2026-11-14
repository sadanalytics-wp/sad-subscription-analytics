<?php

// File generated from our OpenAPI spec
namespace SadAnalytics\Vendor\Stripe\Service\V2\MoneyManagement\TestHelpers;

/**
 * Service factory class for API resources in the TestHelpers namespace.
 *
 * @property FinancialAddressService $financialAddresses
 */
class TestHelpersServiceFactory extends \SadAnalytics\Vendor\Stripe\Service\AbstractServiceFactory
{
    /**
     * @var array<string, string>
     */
    private static $classMap = ['financialAddresses' => FinancialAddressService::class];
    protected function getServiceClass($name)
    {
        return \array_key_exists($name, self::$classMap) ? self::$classMap[$name] : null;
    }
}
