<?php

namespace App\Tests\Payment;

use App\Entity\Event;
use App\Entity\Registration;
use App\Payment\CheckoutSession;
use App\Payment\PaymentGateway;

final class FakePaymentGateway implements PaymentGateway
{
    public int $calls = 0;

    public function createCheckoutSession(Event $event, Registration $registration): CheckoutSession
    {
        ++$this->calls;

        return new CheckoutSession(
            'cs_test_eventflow',
            'https://checkout.stripe.test/session',
            new \DateTimeImmutable('+30 minutes'),
        );
    }
}
