<?php

namespace App\Enum;

enum RegistrationStatus: string
{
    case CONFIRMED = 'confirmed';
    case PENDING_PAYMENT = 'pending_payment';
    case PAID = 'paid';
    case EXPIRED = 'expired';
    case FAILED = 'failed';
}
