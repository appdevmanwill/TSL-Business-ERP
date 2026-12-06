<?php

namespace App\Services;

use DomainException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class LocalPdfOcr
{
    public const MAX_PAGES = 12;

    public function __construct(private LocalOcr $ocr) {}

    public function available(): bool
    {
        return $this->ocr->available() && $this->renderer() !== null;
    }

    public function recognise(string $path, int $page, float $deadline): array
    {
        $renderer = $this->renderer();
        if (! $renderer || ! $this->ocr->available()) {
            throw new DomainException('PDF OCR requires a local OCR engine and a PDF rasterizer.');
        }
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tsl-intake-'.bin2hex(random_bytes(16));
        if (! mkdir($directory, 0700)) {
            throw new DomainException('A private PDF OCR workspace could not be created.');
        }
        $output = $directory.DIRECTORY_SEPARATOR.'page';
        try {
            $process = new Process([$renderer, '-f', (string) $page, '-l', (string) $page, '-singlefile',
                '-scale-to', '2000', '-png', $path, $output], $directory, LocalProcessEnvironment::values());
            $process->setTimeout($this->remaining($deadline));
            $process->mustRun();
            $image = @getimagesize($output.'.png');
            if (! $image || $image[2] !== IMAGETYPE_PNG || $image[0] > 2000 || $image[1] > 2000) {
                throw new DomainException('This PDF page could not be rasterized within the image limits.');
            }

            return $this->ocr->recognise($output.'.png', $this->remaining($deadline));
        } finally {
            if (is_file($output.'.png')) {
                unlink($output.'.png');
            }
            rmdir($directory);
        }
    }

    private function renderer(): ?string
    {
        $configured = (string) config('intake.pdftoppm');
        if ($configured === '') {
            return null;
        }
        if (str_contains($configured, '/') || str_contains($configured, '\\')) {
            return is_file($configured) && is_executable($configured) ? realpath($configured) ?: null : null;
        }

        return (new ExecutableFinder)->find($configured);
    }

    private function remaining(float $deadline): float
    {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining <= 0) {
            throw new DomainException('The batch reached the local extraction time limit.');
        }

        return $remaining;
    }
}
