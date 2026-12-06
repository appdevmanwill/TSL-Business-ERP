<?php

namespace App\Services;

use DomainException;
use Symfony\Component\Process\Process;

/** Optional local adapter; no network or paid fallback. OCR output always requires review. */
class LocalOcr
{
    public function available(): bool
    {
        return is_callable('proc_open') && (PHP_OS_FAMILY === 'Windows'
            ? is_file($this->windowsShell()) && is_file(base_path('scripts/local_ocr.ps1'))
            : is_file((string) config('intake.tesseract')) && is_executable((string) config('intake.tesseract')));
    }

    public function recognise(string $path, float $timeout = 40): array
    {
        $command = PHP_OS_FAMILY === 'Windows'
            ? [$this->windowsShell(), '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', base_path('scripts/local_ocr.ps1'), '-ImagePath', $path]
            : [config('intake.tesseract'), $path, 'stdout', '-l', 'eng'];
        if (! $this->available()) {
            throw new DomainException('Local OCR is unavailable on this server. Enter the source values manually or configure a local OCR adapter.');
        }
        $process = new Process($command, null, LocalProcessEnvironment::values());
        $process->setTimeout(max(0.01, min(40, $timeout)));
        try {
            $process->mustRun();
            $text = PHP_OS_FAMILY === 'Windows'
                ? (json_decode($process->getOutput(), true, 4, JSON_THROW_ON_ERROR)['text'] ?? '')
                : $process->getOutput();
        } catch (\Throwable) {
            throw new DomainException('Local OCR could not read this source within the extraction limits. Enter its values from the retained source.');
        }

        return ['text' => mb_substr($text, 0, 30000), 'method' => PHP_OS_FAMILY === 'Windows' ? 'Windows local OCR' : 'Tesseract local OCR', 'confidence' => null];
    }

    private function windowsShell(): string
    {
        return rtrim(getenv('SystemRoot') ?: 'C:\\Windows', '\\/').'/System32/WindowsPowerShell/v1.0/powershell.exe';
    }
}
