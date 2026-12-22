<?php

declare(strict_types=1);

namespace Lahatre\Customer\Providers;

use Illuminate\Support\ServiceProvider;
use Lahatre\Catalog\Contracts\PriceLevelUsageInterface;
use Lahatre\Customer\Contracts\CustomerInterface;
use Lahatre\Customer\Contracts\CustomerUsageInterface;
use Lahatre\Customer\Services\CombinedCustomerUsage;
use Lahatre\Customer\Services\CustomerExporter;
use Lahatre\Customer\Services\CustomerImporter;
use Lahatre\Customer\Services\CustomerPriceLevelUsage;
use Lahatre\Customer\Services\CustomerService;
use Lahatre\ImportExport\Registries\DatasetRegistry;

class CustomerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CustomerInterface::class, CustomerService::class);
        $this->app->bind(CustomerUsageInterface::class, fn ($app): CombinedCustomerUsage => new CombinedCustomerUsage(
            $app->tagged(CustomerUsageInterface::SOURCES_TAG),
        ));
    }

    public function boot(DatasetRegistry $datasets): void
    {
        $datasets->registerImporter('customers', CustomerImporter::class);
        $datasets->registerExporter('customers', CustomerExporter::class);
        $this->app->tag([CustomerPriceLevelUsage::class], PriceLevelUsageInterface::SOURCES_TAG);
    }
}
