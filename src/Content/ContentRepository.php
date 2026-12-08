<?php

declare(strict_types=1);

namespace App\Content;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the website texts from content/*.yaml. Texts live outside the templates so they can be edited without
 * touching markup; the legal texts (content/legal/*.yaml) can be reused by other bluebot services.
 */
final class ContentRepository
{
    /** @var array<string, array<string, mixed>> */
    private array $loaded = [];

    public function __construct(
        #[Autowire('%kernel.project_dir%/content')]
        private readonly string $directory,
    ) {
    }

    /** @return array<string, mixed> */
    public function get(string $name): array
    {
        if (!preg_match('/^[a-z0-9_-]+(\/[a-z0-9_-]+)?$/', $name)) {
            throw new \InvalidArgumentException(\sprintf('Invalid content name "%s".', $name));
        }

        if (!isset($this->loaded[$name])) {
            $file = $this->directory.'/'.$name.'.yaml';

            if (!is_file($file)) {
                throw new \RuntimeException(\sprintf('Content file "%s" does not exist.', $file));
            }

            $this->loaded[$name] = (array) Yaml::parseFile($file);
        }

        return $this->loaded[$name];
    }
}
