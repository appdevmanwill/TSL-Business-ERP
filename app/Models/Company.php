<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Company extends Model
{
    protected $fillable = ['name', 'legal_name', 'slug', 'email', 'phone', 'address', 'country_code', 'base_currency', 'timezone', 'tin', 'vat_number', 'logo_path', 'financial_year_start', 'active'];

    protected $hidden = ['logo_path'];

    /** Only application-generated, tenant-owned paths can become image URLs. */
    public function managedLogoPath(): ?string
    {
        $path = $this->logo_path;

        return is_string($path) && preg_match('#\Acompanies/'.(int) $this->id.'/branding/[0-9a-f-]{36}\.(png|jpg|webp)\z#D', $path)
            ? $path : null;
    }

    public function logoUrl(): ?string
    {
        $path = $this->managedLogoPath();

        return $path && Storage::disk('local')->exists($path)
            ? '/companies/'.$this->id.'/logo?v='.substr(hash('sha256', $path), 0, 16) : null;
    }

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
