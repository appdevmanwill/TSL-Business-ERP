<?php

namespace App\Services;

use DomainException;
use Symfony\Component\Process\Process;

/** Untrusted PDF parsing has a separate memory/time boundary and no application secrets. */
class LocalPdfText
{
    public function extract(string $path, bool $perPage = false, float $timeout = 30): array
    {
        $command = [config('intake.php_cli'), '-d', 'memory_limit=128M', base_path('scripts/extract_pdf_text.php'), $path];
        if ($perPage) {
            $command[] = '--per-page';
        }
        $process = new Process($command, base_path(), LocalProcessEnvironment::values());
        $process->setTimeout(max(0.01, min(30, $timeout)));
        try {
            $process->mustRun();
            $result = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new DomainException('PDF text extraction exceeded its safety limits or the local parser is unavailable. Review the retained PDF manually.');
        }
        if (! is_array($result) || ! is_string($result['text'] ?? null) || ! is_int($result['pages'] ?? null) || $result['pages'] < 1
            || ($perPage && (! is_array($result['page_texts'] ?? null) || ! array_is_list($result['page_texts'])
                || count($result['page_texts']) > $result['pages'] || array_filter($result['page_texts'], fn ($text) => ! is_string($text))))) {
            throw new DomainException('PDF text extraction returned an invalid result.');
        }

        return $result;
    }
}
