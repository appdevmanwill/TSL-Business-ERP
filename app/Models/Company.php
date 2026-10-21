<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class Company extends Model
{
    protected $fillable = ['name', 'legal_name', 'slug', 'email', 'phone', 'address', 'country_code', 'base_currency', 'timezone', 'tin', 'vat_number', 'logo_path', 'financial_year_start', 'active'];

    /** Calendar defaults follow the books' timezone, not the PHP host timezone. */
    public function localNow(): CarbonInterface
    {
        $zone = $this->timezone;
        if (! is_string($zone) || ! in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            $zone = 'Africa/Lagos';
        }

        return now($zone);
    }

    protected function casts(): array
    {
        return ['financial_year_start' => 'date:Y-m-d', 'active' => 'boolean'];
    }

    public function users()
    {
        return $this->belongsToMany(User::class)->withPivot('is_default', 'status')->withTimestamps();
    }

    public function accounts()
    {
        return $this->hasMany(Account::class);
    }

    public function settings()
    {
        return $this->hasMany(Setting::class);
    }
}
