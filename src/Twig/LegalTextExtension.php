<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Attribute\AsTwigFilter;

/**
 * Plain text of the content files → HTML: escaped, line breaks, https:// links clickable and [placeholders] marked
 * (so missing data stands out until a legal page is final).
 */
final class LegalTextExtension
{
    #[AsTwigFilter('legal_text', isSafe: ['html'])]
    public function format(string $text): string
    {
        $html = htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        $html = preg_replace_callback('~https?://[^\s<>()]+[^\s<>().,;:!?\'"]~u', static function (array $match): string {
            return \sprintf('<a href="%1$s" rel="noopener">%1$s</a>', $match[0]);
        }, $html) ?? $html;

        $html = preg_replace('/\[([^\[\]]+)\]/u', '<mark class="placeholder">[$1]</mark>', $html) ?? $html;

        return nl2br($html, false);
    }
}
