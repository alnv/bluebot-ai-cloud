<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\ApiTestCase;

/**
 * Public website: start page with the product and the prepaid credit, /api and the legal pages.
 */
final class SiteTest extends ApiTestCase
{
    public function testStartPageShowsProductAndPackagesFromConfiguration(): void
    {
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'KI für');

        // packages come from app.paddle.packages, not from the content file; no model names on the start page
        $prices = $crawler->filter('.plan__price')->each(static fn ($node): string => str_replace("\u{a0}", ' ', $node->text()));
        self::assertSame(['10 €', '25 €', '50 €'], $prices);
        self::assertSelectorNotExists('.price-table');
        self::assertStringNotContainsString('gpt-oss', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('a[href="/agb"]');

        $csp = (string) $this->header('Content-Security-Policy');
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
    }

    public function testApiPageShowsBaseUrlAndEndpoints(): void
    {
        $this->client->request('GET', '/api');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.api-page__base', '/v1');
        self::assertSelectorTextContains('.endpoint-table', '/v1/chat/completions');
    }

    public function testLegalPages(): void
    {
        foreach (['/impressum' => 'Impressum', '/agb' => 'Allgemeine Geschäftsbedingungen', '/datenschutz' => 'Datenschutzerklärung'] as $path => $title) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $title);
        }

        // no web analytics on this website
        $this->client->request('GET', '/datenschutz');
        self::assertStringNotContainsString('Matomo', (string) $this->client->getResponse()->getContent());
    }
}
