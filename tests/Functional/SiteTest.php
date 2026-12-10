<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\ApiTestCase;

/**
 * Public website: start page with the product and the prepaid credit, /api and the legal pages.
 */
final class SiteTest extends ApiTestCase
{
    public function testStartPagePresentsTheApiAndLinksToProSearch(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ihr Unternehmen');
        self::assertSelectorExists('#beispiel .diagram img');
        self::assertSelectorExists('a[href="/prosearch"]');
        self::assertSelectorExists('.hero a.btn[href^="mailto:"]');
        // prices and FAQ live on /prosearch
        self::assertSelectorNotExists('.plan__price');
        self::assertStringNotContainsString('gpt-oss', (string) $this->client->getResponse()->getContent());

        $csp = (string) $this->header('Content-Security-Policy');
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
    }

    public function testProSearchPageShowsPackagesFromConfigurationAndFaq(): void
    {
        $crawler = $this->client->request('GET', '/prosearch');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'ProSearch');

        // packages come from app.paddle.packages, not from the content file
        $prices = $crawler->filter('#preise .plan__price')->each(static fn ($node): string => str_replace("\u{a0}", ' ', $node->text()));
        self::assertSame(['10 €', '25 €', '50 €'], $prices);
        self::assertSelectorExists('#preise a[href="/agb"]');
        self::assertSelectorExists('#faq .faq__item');
        self::assertStringNotContainsString('gpt-oss', (string) $this->client->getResponse()->getContent());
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
