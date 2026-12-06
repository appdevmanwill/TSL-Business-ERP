<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

final class PortalBranding
{
    public const GROUP = 'portal_branding';

    public const LAYOUTS = ['centered', 'split'];

    public const THEMES = ['slate', 'navy', 'ocean'];

    public const DEFAULTS = [
        'brand_name' => 'Technovative Solutions Ltd',
        'login_layout' => 'split',
        'login_theme' => 'slate',
        'login_heading' => 'Welcome back',
        'login_subtitle' => 'Sign in to access your company ledger, invoices, and financial reports.',
        'hero_badge' => 'Enterprise ERP Suite',
        'hero_eyebrow' => 'BUILT FOR PRECISION & CONTROL',
        'hero_headline' => 'Financial clarity for modern business.',
        'hero_description' => 'Double-entry accounting, tax compliance, procurement, inventory, payroll, and audit-ready reporting in one secure workspace.',
        'show_hero_cards' => true,
        'hero_cards' => [
            ['title' => 'Double-Entry Accounting', 'subtitle' => 'Balanced journals, IFRS statements & live aging'],
            ['title' => 'Smart Document & Receipt OCR', 'subtitle' => 'Instant local PDF & receipt scanning for review'],
            ['title' => 'Governance & Audit Trail', 'subtitle' => 'Maker-checker approvals, period locks & RBAC'],
        ],
        'footer_note' => '© 2026 Technovative Solutions Ltd',
        'show_forgot_password' => true,
    ];

    public function __construct(private SettingService $settings) {}

    public function canManage(Company $company, User $user): bool
    {
        if ($user->status !== 'active') {
            return false;
        }
        if ($user->isPlatformAdministrator()) {
            return true;
        }

        return $user->hasPermission($company->id, 'settings.manage')
            && $user->roles()->wherePivot('company_id', $company->id)->where('slug', 'owner')->exists();
    }

    public function managedLogoPath(): ?string
    {
        $path = $this->settings->get(null, 'portal_logo_path');
        if (! is_string($path) || $path === '') {
            return null;
        }
        if (! preg_match('#^portal/branding/[a-f0-9-]{36}\.(?:png|jpg|webp)$#', $path)) {
            return null;
        }

        return $path;
    }

    public function logoUrl(): string
    {
        $path = $this->managedLogoPath();
        if ($path && Storage::disk('local')->exists($path)) {
            return '/brand/logo?v='.substr(hash('sha256', $path), 0, 16);
        }

        return '/brand/tsl-logo.png';
    }

    public function hasCustomLogo(): bool
    {
        $path = $this->managedLogoPath();

        return $path !== null && Storage::disk('local')->exists($path);
    }

    public function publicProps(): array
    {
        $layout = $this->settings->get(null, 'login_layout', self::DEFAULTS['login_layout']);
        $theme = $this->settings->get(null, 'login_theme', self::DEFAULTS['login_theme']);

        $savedCards = $this->settings->get(null, 'hero_cards');
        $heroCards = is_array($savedCards) && count($savedCards) > 0
            ? array_values(array_slice(array_map(fn ($card) => [
                'title' => (string) ($card['title'] ?? ''),
                'subtitle' => (string) ($card['subtitle'] ?? ''),
            ], array_filter($savedCards, 'is_array')), 0, 3))
            : self::DEFAULTS['hero_cards'];

        return [
            'brand_name' => (string) $this->settings->get(null, 'brand_name', self::DEFAULTS['brand_name']),
            'login_layout' => in_array($layout, self::LAYOUTS, true) ? $layout : self::DEFAULTS['login_layout'],
            'login_theme' => in_array($theme, self::THEMES, true) ? $theme : self::DEFAULTS['login_theme'],
            'login_heading' => (string) $this->settings->get(null, 'login_heading', self::DEFAULTS['login_heading']),
            'login_subtitle' => (string) $this->settings->get(null, 'login_subtitle', self::DEFAULTS['login_subtitle']),
            'hero_badge' => (string) $this->settings->get(null, 'hero_badge', self::DEFAULTS['hero_badge']),
            'hero_eyebrow' => (string) $this->settings->get(null, 'hero_eyebrow', self::DEFAULTS['hero_eyebrow']),
            'hero_headline' => (string) $this->settings->get(null, 'hero_headline', self::DEFAULTS['hero_headline']),
            'hero_description' => (string) $this->settings->get(null, 'hero_description', self::DEFAULTS['hero_description']),
            'show_hero_cards' => (bool) $this->settings->get(null, 'show_hero_cards', self::DEFAULTS['show_hero_cards']),
            'hero_cards' => $heroCards,
            'footer_note' => (string) $this->settings->get(null, 'footer_note', self::DEFAULTS['footer_note']),
            'show_forgot_password' => (bool) $this->settings->get(null, 'show_forgot_password', self::DEFAULTS['show_forgot_password']),
            'logo_url' => $this->logoUrl(),
            'emblem_url' => '/brand/tsl-emblem.png',
            'has_custom_logo' => $this->hasCustomLogo(),
        ];
    }
}
