<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The root URL opens the admin dashboard; the dashboard firewall sends guests on to the login page.
 */
final class IndexController
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('dashboard'));
    }
}
