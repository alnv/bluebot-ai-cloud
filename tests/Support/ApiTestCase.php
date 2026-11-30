<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;

abstract class ApiTestCase extends WebTestCase
{
    use Fixtures;

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        MockHttp::reset();
        $this->client = static::createClient();
        $this->client->disableReboot(); // keep the in-memory transport + mocked clock between requests
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @param array<string, string>            $headers
     *
     * @return array<string, mixed>
     */
    protected function api(string $method, string $uri, array|string|null $body = null, ?string $bearer = null, array $headers = [], ?string $ip = null): array
    {
        static::getContainer()->get('doctrine')->getManager()->clear();
        $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip ?? \sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))];
        if (null !== $bearer) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer;
        }
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $content = \is_array($body) ? (string) json_encode($body) : $body;
        $this->client->request($method, $uri, [], [], $server, $content);
        $raw = (string) $this->client->getResponse()->getContent();
        $decoded = json_decode($raw, true);

        return \is_array($decoded) ? $decoded : ['_raw' => $raw];
    }

    protected function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    protected function header(string $name): ?string
    {
        return $this->client->getResponse()->headers->get($name);
    }

    /** @return list<Email> */
    protected function sentEmails(): array
    {
        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('test.messenger.transport.async');
        $mails = [];
        foreach ($transport->getSent() as $envelope) {
            $m = $envelope->getMessage();
            if ($m instanceof SendEmailMessage && ($email = $m->getMessage()) instanceof Email) {
                $mails[] = $email;
            }
        }

        return $mails;
    }

    /** @return list<object> */
    protected function dispatched(string $class): array
    {
        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('test.messenger.transport.async');

        return array_values(array_filter(array_map(static fn ($e) => $e->getMessage(), $transport->getSent()), static fn (object $m) => $m instanceof $class));
    }
}
