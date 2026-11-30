<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Paddle "default payment link" page. Paddle appends ?_ptxn=txn_… and Paddle.js opens the checkout automatically.
 */
final class CheckoutController
{
    /** @param array{environment: string, client_token: string} $paddleConfig */
    public function __construct(
        private readonly Environment $twig,
        private readonly array $paddleConfig,
        private readonly string $appName,
        private readonly string $publicUrl,
    ) {
    }

    #[Route('/checkout', methods: ['GET'])]
    public function checkout(): Response
    {
        return $this->render('checkout.html.twig');
    }

    #[Route('/checkout/success', methods: ['GET'])]
    public function success(): Response
    {
        return $this->render('checkout_success.html.twig');
    }

    private function render(string $template): Response
    {
        $response = new Response($this->twig->render($template, [
            'app_name' => $this->appName,
            'paddle_environment' => 'production' === $this->paddleConfig['environment'] ? 'production' : 'sandbox',
            'paddle_client_token' => $this->paddleConfig['client_token'],
            'success_url' => rtrim($this->publicUrl, '/').'/checkout/success',
        ]));
        $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.paddle.com; frame-src https://*.paddle.com; connect-src https://*.paddle.com; style-src 'self' 'unsafe-inline' https://*.paddle.com; img-src 'self' data: https://*.paddle.com");
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
