<?php

namespace Tests\Concerns;

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

trait FakesStripe
{
    public array $stripeRequests = [];

    protected function fakeStripeResponse(array $body): void
    {
        $test = $this;
        $json = json_encode($body);

        ApiRequestor::setHttpClient(new class($json, $test) implements ClientInterface {
            public function __construct(private string $json, private object $test) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->test->stripeRequests[] = compact('method', 'absUrl', 'params');

                return [$this->json, 200, []];
            }
        });
    }

    protected function fakeStripeSession(array $session): void
    {
        $this->fakeStripeResponse(array_merge([
            'object'         => 'checkout.session',
            'payment_intent' => 'pi_test_123',
            'currency'       => 'eur',
            'livemode'       => false,
        ], $session));
    }

    protected function tearDownFakesStripe(): void
    {
        ApiRequestor::setHttpClient(null);
    }
}
