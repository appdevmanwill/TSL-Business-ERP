<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class OemLicense extends Model
{
    protected $fillable = ['company_id', 'supplier_id', 'product_id', 'project_id', 'created_by', 'name', 'entitlement_reference', 'reference_key'];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'supplier_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function terms(): HasMany
    {
        return $this->hasMany(OemLicenseTerm::class);
    }

    public function currentTerm(): HasOne
    {
        return $this->hasOne(OemLicenseTerm::class)->where('status', 'approved');
    }

    public function lastExpiredTerm(): HasOne
    {
        return $this->hasOne(OemLicenseTerm::class)->where('status', 'approved')->orderByDesc('ends_on');
    }

    public function nextTerm(): HasOne
    {
        return $this->hasOne(OemLicenseTerm::class)->where('status', 'approved')->orderBy('starts_on');
    }

    public function pendingTerm(): HasOne
    {
        return $this->hasOne(OemLicenseTerm::class)->where('status', 'pending');
    }

    public function scopeWithRegisterTerms(Builder $query, string $today): Builder
    {
        return $query->with([
            'currentTerm' => fn ($term) => $term->covering($today),
            'lastExpiredTerm' => fn ($term) => $term->where('ends_on', '<', $today)->limit(1),
            'nextTerm' => fn ($term) => $term->where('starts_on', '>', $today)->limit(1),
            'pendingTerm',
        ]);
    }

    public function scopeWithRegisterState(Builder $query, string $state, string $today): Builder
    {
        $current = fn ($term) => $term->covering($today);
        $future = fn ($term) => $term->where('starts_on', '>', $today);
        $expired = fn ($term) => $term->where('ends_on', '<', $today);

        return match ($state) {
            'due' => $query->whereHas('currentTerm', fn ($term) => $current($term)->where('renew_by_on', '<=', $today))
                ->whereDoesntHave('nextTerm', $future),
            'active' => $query->whereHas('currentTerm', $current)->where(fn ($q) => $q
                ->whereHas('currentTerm', fn ($term) => $current($term)->where('renew_by_on', '>', $today))->orWhereHas('nextTerm', $future)),
            'expired' => $query->whereDoesntHave('currentTerm', $current)->whereHas('lastExpiredTerm', $expired),
            'scheduled' => $query->whereDoesntHave('currentTerm', $current)->whereDoesntHave('lastExpiredTerm', $expired)->whereHas('nextTerm', $future),
            'pending' => $query->has('pendingTerm'),
            default => $query,
        };
    }

    public function registerState(string $today): string
    {
        if ($this->currentTerm) {
            return $this->currentTerm->renew_by_on->toDateString() <= $today && ! $this->nextTerm ? 'due' : 'active';
        }

        return $this->lastExpiredTerm ? 'expired' : 'scheduled';
    }
}
