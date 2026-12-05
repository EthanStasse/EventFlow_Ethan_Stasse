<?php

namespace App\Payment;

use App\Entity\Event;
use App\Entity\Registration;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class StripePaymentGateway implements PaymentGateway
{
    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $secretKey,
        #[Autowire('%env(FRONT_URL)%')]
        private readonly string $frontUrl,
    ) {
    }

    public function createCheckoutSession(Event $event, Registration $registration): CheckoutSession
    {
        if ('' === trim($this->secretKey)) {
            throw new PaymentGatewayException('Le paiement Stripe n’est pas configuré.');
        }

        $expiresAtTimestamp = time() + 1860;

        try {
            $session = (new StripeClient($this->secretKey))->checkout->sessions->create([
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => 'eur',
                        'product_data' => ['name' => $event->getTitle()],
                        'unit_amount' => $event->getPriceCents(),
                    ],
                    'quantity' => 1,
                ]],
                'client_reference_id' => (string) $registration->getId(),
                'metadata' => ['registration_id' => (string) $registration->getId()],
                'expires_at' => $expiresAtTimestamp,
                'success_url' => rtrim($this->frontUrl, '/').'/events?payment=success',
                'cancel_url' => rtrim($this->frontUrl, '/').'/events?payment=cancelled',
            ]);
        } catch (ApiErrorException $exception) {
            throw new PaymentGatewayException('Stripe est temporairement indisponible.', previous: $exception);
        }

        if (!is_string($session->id) || !is_string($session->url) || !is_numeric($session->expires_at)) {
            throw new PaymentGatewayException('Stripe n’a pas retourné une session de paiement valide.');
        }

        return new CheckoutSession(
            $session->id,
            $session->url,
            new \DateTimeImmutable('@'.(int) $session->expires_at),
        );
    }
}
