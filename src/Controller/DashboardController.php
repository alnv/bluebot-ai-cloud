<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\DashboardQueries;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Admin dashboard (Bootstrap + plain JS). Login: /dashboard/login, password from ADMIN_DASHBOARD_PASSWORD.
 */
#[Route('/dashboard')]
final class DashboardController extends AbstractController
{
    private const CSP = "default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; style-src 'self' https://cdn.jsdelivr.net; font-src https://cdn.jsdelivr.net; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";

    public function __construct(
        private readonly DashboardQueries $queries,
        private readonly ClockInterface $clock,
        private readonly string $appName,
    ) {
    }

    #[Route('/login', name: 'dashboard_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('dashboard');
        }

        return $this->secure($this->render('dashboard/login.html.twig', [
            'app_name' => $this->appName,
            'error' => $auth->getLastAuthenticationError()?->getMessageKey(),
            'error_data' => $auth->getLastAuthenticationError()?->getMessageData() ?? [],
        ]));
    }

    #[Route('/logout', name: 'dashboard_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the security firewall.');
    }

    #[Route('', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        return $this->secure($this->render('dashboard/index.html.twig', ['app_name' => $this->appName]));
    }

    #[Route('/api/overview', name: 'dashboard_overview', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $utc = new \DateTimeZone('UTC');
        $now = $this->clock->now()->setTimezone($utc);
        $from = self::date((string) $request->query->get('from', ''), $utc) ?? $now->modify('first day of this month')->setTime(0, 0);
        $to = self::date((string) $request->query->get('to', ''), $utc)?->setTime(23, 59, 59) ?? $now;
        if ($from > $to) {
            return new JsonResponse(['error' => '"from" liegt nach "to".'], 400);
        }

        $response = new JsonResponse($this->queries->overview($from, $to));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private static function date(string $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if (1 !== preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);

        return false === $d ? null : $d;
    }

    private function secure(Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', self::CSP);
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
