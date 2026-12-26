<?php

namespace App\Enums;

/**
 * Only currencies with two decimal places, because money is stored in
 * hundredths (pence, cents and so on).
 */
enum Currency: string
{
    case GBP = 'GBP';
    case EUR = 'EUR';
    case USD = 'USD';
    case AUD = 'AUD';
    case CAD = 'CAD';
    case NZD = 'NZD';
    case AED = 'AED';
    case INR = 'INR';
    case PKR = 'PKR';

    public function label(): string
    {
        return match ($this) {
            self::GBP => 'British pound (£)',
            self::EUR => 'Euro (€)',
            self::USD => 'US dollar ($)',
            self::AUD => 'Australian dollar (A$)',
            self::CAD => 'Canadian dollar (CA$)',
            self::NZD => 'New Zealand dollar (NZ$)',
            self::AED => 'UAE dirham (AED)',
            self::INR => 'Indian rupee (₹)',
            self::PKR => 'Pakistani rupee (Rs)',
        };
    }
}
