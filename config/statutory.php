<?php

/** Immutable researched policy versions. Future law changes add a new dated version, never edit a saved calculation. */
return ['policies' => [
    'NG-CIT-2026-10-22-v1' => [
        'country' => 'NG', 'effective_from' => '2026-01-01', 'effective_to' => null, 'verified_on' => '2026-10-22', 'status' => 'verified_source',
        'scope' => 'Ordinary Nigerian resident single-trade companies. Special regimes, MNE groups, incentives, petroleum, insurance, free zones and cross-regime basis periods require a separately verified policy.',
        'source' => 'https://nass.gov.ng/documents/download/11249', 'references' => 'NTA 2025 sections 20,21,27,56,57,59,201; First Schedule Part I paragraphs 6-8,21-23, Table I',
        'small_turnover_minor' => 10000000000, 'small_fixed_assets_minor' => 25000000000, 'cit_rate' => '0.30', 'small_cit_rate' => '0', 'development_rate' => '0.04', 'minimum_effective_rate' => '0.15', 'minimum_turnover_minor' => 5000000000000,
        'annual_rates' => [1 => '0.10', 2 => '0.20', 3 => '0.25'], 'class_years' => [1 => 10, 2 => 5, 3 => 4], 'initial_rate' => '0', 'allowance_limit' => 'available_profit_after_losses', 'education_rate' => '0',
    ],
]];
