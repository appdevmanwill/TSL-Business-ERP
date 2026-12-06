<?php

namespace App\Support;

final class ContactTaxProfile
{
    public const REGISTRATION_LIMIT = 100;

    public const REGISTRATION_PATTERN = '/\A[^\p{Cc}]+\z/u';

    public const ENTITY_TYPES = [
        'individual' => 'Individual',
        'sole_proprietor' => 'Sole proprietor',
        'partnership' => 'Partnership',
        'company' => 'Company',
        'nonprofit' => 'Nonprofit or trust',
        'public_body' => 'Public body',
        'other' => 'Other',
    ];
}
