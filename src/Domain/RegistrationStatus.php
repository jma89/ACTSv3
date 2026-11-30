<?php

declare(strict_types=1);

namespace Acts\Domain;

/**
 * Payment-derived registration status (the "registry" of the original spec).
 */
enum RegistrationStatus: string
{
    case Unpaid = 'unpaid';
    case Partial = 'partial';
    case DepositPaid = 'deposit_paid';
    case FullyPaid = 'fully_paid';
}
