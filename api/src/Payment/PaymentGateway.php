<?php

namespace App\Payment;

use App\Entity\Event;
use App\Entity\Registration;

interface PaymentGateway
{
    public function createCheckoutSession(Event $event, Registration $registration): CheckoutSession;
}
