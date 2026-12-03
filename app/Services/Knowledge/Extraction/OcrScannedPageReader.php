<?php

namespace App\Services\Knowledge\Extraction;

use App\Models\DocumentVersion;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Reads pages without a text layer on our own machine first: each page is
 * drawn with pdftoppm and read with Tesseract, and nothing leaves the
 * application. What comes out as running text is kept as paragraphs; a page
 * that does not read as text (a table, a form, a poor scan) goes on to the
 * next reader, the LLM, which also sees headings and tables.
 *
 * Off unless knowledge.extraction.ocr says "tesseract".
 */
class OcrScannedPageReader implements ScannedPageReader
{
    public function __construct(
        private readonly ExternalTool $tool,
        private readonly ScannedPageReader $next,
    ) {}

    public function read(DocumentVersion $version, array $pages): array
    {
        if (! $version->isPdf() || $pages === []) {
            return [];
        }

        $base = (string) tempnam(sys_get_temp_dir(), 'cc-ocr-');
        $source = $base.'.pdf';
        file_put_contents($source, Storage::disk($version->disk)->readStream($version->path));

        $read = [];
        $unread = [];

        try {
            foreach ($pages as $page) {
                $text = $this->recognise($source, $base, $page);

                if ($text !== null && $this->readsAsText($text)) {
                    $read[$page] = $this->paragraphs($text, $page);
                } else {
                    $unread[] = $page;
                }
            }
        } finally {
            @unlink($source);
            @unlink($base);
        }

        return $read + $this->next->read($version, $unread);
    }

    private function recognise(string $source, string $base, int $page): ?string
    {
        $image = "{$base}-{$page}";
        $timeout = (int) config('knowledge.extraction.timeout_seconds');

        try {
            $this->tool->run([
                (string) config('knowledge.binaries.pdftoppm'), '-f', (string) $page, '-l', (string) $page, '-r', '300', '-gray', '-png', '-singlefile', $source, $image,
            ], $timeout)->throw();

            return $this->tool->run([
                (string) config('knowledge.binaries.tesseract'), "{$image}.png", 'stdout', '-l', (string) config('knowledge.extraction.ocr_languages'),
            ], $timeout)->throw()->output();
        } catch (Throwable $e) {
            // The next reader still gets the page.
            report($e);

            return null;
        } finally {
            @unlink("{$image}.png");
        }
    }

    /**
     * Enough of it, and mostly words: what Tesseract makes of a table or a
     * smudged scan is short tokens, digits and stray marks.
     */
    private function readsAsText(string $text): bool
    {
        $tokens = preg_split('/\s+/u', trim($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        if (mb_strlen(trim($text)) < (int) config('knowledge.extraction.ocr_min_chars')) {
            return false;
        }

        $words = array_filter($tokens, fn (string $token): bool => preg_match('/^\p{L}{2,}[\p{P}]*$/u', $token) === 1);

        return count($words) / max(1, count($tokens)) >= (float) config('knowledge.extraction.ocr_min_word_share');
    }

    /**
     * @return list<Block>
     */
    private function paragraphs(string $text, int $page): array
    {
        $blocks = [];

        foreach (preg_split('/\R\s*\R/u', trim($text)) ?: [] as $paragraph) {
            // A word broken over two lines is one word; a line break is a space.
            $paragraph = trim((string) preg_replace('/\s*\R\s*/u', ' ', (string) preg_replace('/(\p{L})-\R(\p{Ll})/u', '$1$2', $paragraph)));

            if ($paragraph !== '') {
                $blocks[] = Block::paragraph($paragraph, $page);
            }
        }

        return $blocks;
    }
}
