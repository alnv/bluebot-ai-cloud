<?php

declare(strict_types=1);

namespace App\Command;

use App\Content\ContentRepository;
use App\Entity\Customer;
use App\Security\ApiKeyGenerator;
use App\Service\Mail\AppMailer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Twig\Environment;

/**
 * Sends one sample of every e-mail to an address, to check the design in real mail clients.
 * Sends directly through the mailer transport (not the async queue) and uses made-up data only.
 */
#[AsCommand(name: 'app:mail:samples', description: 'Send a sample of every e-mail (verification, recover, threshold, zero, test) to an address')]
final class MailSamplesCommand extends Command
{
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly Environment $twig,
        private readonly ContentRepository $content,
        private readonly string $appName,
        private readonly string $mailFrom,
        private readonly string $publicUrl,
        /** @var array{verification_ttl_hours: int, recover_ttl_hours: int} */
        private readonly array $registrationConfig,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('to', InputArgument::REQUIRED, 'Recipient')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Name used in the salutation', 'Max Mustermann')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Send one mail only: verification, recover, threshold, zero or test');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $to = (string) $input->getArgument('to');
        $name = (string) $input->getOption('name');
        $only = $input->getOption('only');

        $mailer = new AppMailer(new Mailer($this->transport), $this->twig, $this->content, $this->appName, $this->mailFrom, $this->publicUrl);
        $customer = new Customer($to, 'business', $name, 'sample', 'sample', new \DateTimeImmutable());

        $samples = [
            'verification' => fn () => $mailer->sendVerification($to, $name, ApiKeyGenerator::token(), $this->registrationConfig['verification_ttl_hours']),
            'recover' => fn () => $mailer->sendRecover($to, $name, ApiKeyGenerator::token(), $this->registrationConfig['recover_ttl_hours']),
            'threshold' => fn () => $mailer->sendThreshold($customer, 'prosearch', 4_870_000, 80),
            'zero' => fn () => $mailer->sendZero($customer, 'prosearch'),
            'test' => fn () => $mailer->sendTest($customer),
        ];
        if (null !== $only) {
            if (!isset($samples[$only])) {
                $io->error(\sprintf('Unknown mail "%s". Available: %s.', $only, implode(', ', array_keys($samples))));

                return Command::INVALID;
            }
            $samples = [$only => $samples[$only]];
        }

        foreach ($samples as $key => $send) {
            $send();
            $io->writeln(\sprintf('Sent: %s', $key));
        }
        $io->success(\sprintf('%d sample mail(s) sent to %s.', \count($samples), $to));

        return Command::SUCCESS;
    }
}
