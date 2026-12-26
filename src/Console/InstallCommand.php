<?php

namespace ESolution\BNIPayment\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'bni:install {--force : Overwrite already published files}';

    protected $description = 'Publish the BNI config and migrations and print the next setup steps';

    public function handle(): int
    {
        // bni-migrations publishes fixed file names, so existing copies are kept unless --force.
        $this->publishTags(['bni-config', 'bni-migrations']);
        $this->nextSteps([
            'php artisan migrate (and php artisan tenants:migrate if you use the tenant QRIS routes /api/bni/{tenantId}/snap/...)',
            'Set BNI_CLIENT_ID, BNI_VA_SECRET, BNI_VA_PREFIX (VA) and BNI_SNAP_* / BNI_QRIS_MERCHANT_ID (QRIS) in .env; add inbound SNAP clients to config bni.callback',
            'Listen to ElgiborSolution\\Support\\Payments\\PaymentReceived (or BniBillingPaid) to mark invoices paid',
        ]);

        return self::SUCCESS;
    }
}
