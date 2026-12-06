<?php

use App\Services\Portability\PrivateArtifacts;
use App\Services\RecurringInvoiceService;
use App\Services\WebhookDeliveryRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('tsl:about', fn () => $this->info('TSL Business accounting platform'));

Artisan::command('tsl:portability-prune', function () {
    $this->info('Expired private packages pruned: '.app(PrivateArtifacts::class)->expire());
});
Schedule::command('tsl:portability-prune')->hourly()->withoutOverlapping();

Artisan::command('tsl:recurring-invoices {--company=} {--limit=100}', function (RecurringInvoiceService $billing) {
    $company = $this->option('company');
    $limit = $this->option('limit');
    if (($company !== null && ! filter_var($company, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
        || ! filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]])) {
        $this->error('Supply a positive company ID and a limit from 1 to 500.');

        return 2;
    }
    $generated = $failed = 0;
    foreach ($billing->due((int) $limit, $company === null ? null : (int) $company) as [$tenant, $schedule]) {
        try {
            if ($billing->generate($tenant, $schedule, $schedule->next_on->toDateString(), null)) {
                $generated++;
            }
        } catch (DomainException) {
            $this->warn('Schedule '.$schedule->id.' requires review. Open its history for details.');
            $failed++;
        }
    }
    $this->info(sprintf('Recurring invoice drafts generated: %d. Schedules requiring review: %d.', $generated, $failed));

    return $failed ? 1 : 0;
})->purpose('Generate due drafts from independently reviewed recurring invoice schedules');
Schedule::command('tsl:recurring-invoices')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('tsl:deliver-webhooks {--limit=10}', function (WebhookDeliveryRunner $runner) {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('Supply a delivery limit from 1 to 100.');

        return 2;
    }
    $this->info('Webhook deliveries processed: '.$runner->deliverDue($limit));

    return 0;
})->purpose('Deliver due signed integration webhooks');
Schedule::command('tsl:deliver-webhooks')->everyMinute()->withoutOverlapping(15);
