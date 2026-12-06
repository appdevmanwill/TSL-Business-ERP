<?php

namespace App\Services;

use App\Models\SoftwareAssetAction;
use App\Models\SoftwareIntangible;
use Carbon\CarbonImmutable;

final class SoftwareAssetSchedule
{
    public static function endsOn(SoftwareIntangible $asset, ?SoftwareAssetAction $basis): CarbonImmutable
    {
        return $basis
            ? CarbonImmutable::parse($basis->schedule_ends_on->toDateString())
            : CarbonImmutable::parse($asset->available_on->toDateString())->addMonthsNoOverflow($asset->useful_life_months);
    }

    public static function targetAt(SoftwareIntangible $asset, CarbonImmutable $cutoff, ?SoftwareAssetAction $basis): int
    {
        $start = CarbonImmutable::parse(($basis?->effective_on ?? $asset->available_on)->toDateString());
        $opening = $basis?->amortised_before_minor ?? 0;

        return $opening + self::allocated($basis?->carrying_after_minor ?? $asset->cost_minor, $start, self::endsOn($asset, $basis), $cutoff);
    }

    public static function unimpairedAt(SoftwareIntangible $asset, CarbonImmutable $cutoff): int
    {
        $lifeChange = $asset->lifecycleActions()->where('status', 'applied')->where('kind', 'life_change')->latest('id')->first();
        $basis = $lifeChange?->unimpaired_before_minor ?? $asset->cost_minor;
        $start = CarbonImmutable::parse(($lifeChange?->effective_on ?? $asset->available_on)->toDateString());

        return $basis - self::allocated($basis, $start, self::endsOn($asset, $lifeChange), $cutoff);
    }

    public static function allocated(int $basis, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $cutoff): int
    {
        if ($basis === 0 || $cutoff <= $start) {
            return 0;
        }
        $days = (int) $start->diffInDays($end);

        return $days > 0
            ? Money::proportion($basis, (int) $start->diffInDays(min($end, $cutoff)), $days)
            : $basis;
    }
}
