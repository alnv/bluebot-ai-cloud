<?php

declare(strict_types=1);

namespace App\Controller;

use App\Content\ContentRepository;
use App\Domain\Topup\TopupPackageCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public website of the service: start page (AI cloud as an API), /prosearch (reference with packages and FAQ), /api and the legal pages.
 * Texts: content/*.yaml; the packages come from the configuration, so the website shows what is charged.
 * The site only presents the product and its credit (Paddle does not support services).
 */
final class SiteController extends AbstractController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";

    public function __construct(
        private readonly ContentRepository $content,
        private readonly TopupPackageCatalog $packages,
        private readonly string $publicUrl,
    ) {
    }

    #[Route('/', name: 'site_home', methods: ['GET', 'HEAD'])]
    public function home(): Response
    {
        return $this->page('site/home.html.twig', ['page' => $this->content->get('home')]);
    }

    /** ProSearch as reference, with the packages (from the configuration, so the page shows what is charged) and the FAQ. */
    #[Route('/prosearch', name: 'site_prosearch', methods: ['GET', 'HEAD'])]
    public function prosearch(): Response
    {
        return $this->page('site/prosearch.html.twig', [
            'page' => $this->content->get('prosearch'),
            'packages' => $this->packages->all(),
        ]);
    }

    #[Route('/api', name: 'site_api', methods: ['GET', 'HEAD'])]
    public function api(): Response
    {
        return $this->page('site/api.html.twig', [
            'page' => $this->content->get('api'),
            'base_url' => rtrim($this->publicUrl, '/').'/v1',
        ]);
    }

    #[Route('/impressum', name: 'site_impressum', methods: ['GET', 'HEAD'])]
    public function impressum(): Response
    {
        return $this->legal('impressum', 'site_impressum');
    }

    #[Route('/agb', name: 'site_agb', methods: ['GET', 'HEAD'])]
    public function agb(): Response
    {
        return $this->legal('agb', 'site_agb');
    }

    #[Route('/datenschutz', name: 'site_datenschutz', methods: ['GET', 'HEAD'])]
    public function datenschutz(): Response
    {
        return $this->legal('datenschutz', 'site_datenschutz');
    }

    /** Short address of the admin login (the dashboard itself lives under /dashboard). */
    #[Route('/login', name: 'site_login', methods: ['GET'])]
    public function login(): RedirectResponse
    {
        return $this->redirectToRoute('dashboard_login');
    }

    private function legal(string $name, string $route): Response
    {
        $legal = $this->content->get('legal/'.$name);
        $response = $this->page('site/legal.html.twig', ['legal' => $legal, 'route' => $route]);

        // drafts with placeholders must not end up in search engines
        if ($legal['draft'] ?? false) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    /** @param array<string, mixed> $parameters */
    private function page(string $template, array $parameters): Response
    {
        $response = $this->render($template, $parameters + ['site' => $this->content->get('site')]);
        $response->headers->set('Content-Security-Policy', self::CSP);
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // short browser cache in production only, so edited texts show up at once while developing
        if ('prod' === $this->getParameter('kernel.environment')) {
            $response->setPublic();
            $response->setMaxAge(300);
        }

        return $response;
    }
}
