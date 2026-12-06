<?php

namespace App\Services\Portability;

use App\Models\PortabilityArtifact;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class PrivateArtifacts
{
    public function directory(int $company, string $id): string
    {
        if (! preg_match('/\A[0-9a-f-]{36}\z/D', $id)) {
            throw new DomainException('Invalid private artifact identity.');
        }

        return 'companies/'.$company.'/portability/'.$id;
    }

    public function absolute(PortabilityArtifact $artifact): string
    {
        $prefix = $this->directory($artifact->company_id, $artifact->id).'/';
        if (! is_string($artifact->path) || ! str_starts_with($artifact->path, $prefix)
            || ! in_array(substr($artifact->path, strlen($prefix)), ['package.zip', 'upload.zip'], true)) {
            throw new DomainException('The private package is unavailable.');
        }

        return $this->ownedFile($artifact->company_id, $artifact->path, 'portability/'.$artifact->id);
    }

    public function ownedFile(int $company, string $path, string $directory): string
    {
        $prefix = 'companies/'.$company.'/'.$directory.'/';
        if (! str_starts_with($path, $prefix) || str_contains($path, '..') || str_contains($path, '\\') || preg_match('/[\x00-\x1f]/', $path)) {
            throw new DomainException('A company file has an invalid storage reference.');
        }
        $storage = Storage::disk('local');
        $root = $storage->path('companies/'.$company);
        $absolute = $storage->path($path);
        $resolvedRoot = realpath($root);
        $resolved = realpath($absolute);
        if (! $resolvedRoot || ! $resolved || ! is_file($resolved)
            || ! str_starts_with(str_replace('\\', '/', $resolved), rtrim(str_replace('\\', '/', $resolvedRoot), '/').'/')) {
            throw new DomainException('A required company file is missing or outside private company storage.');
        }
        $walk = $absolute;
        while (strlen($walk) >= strlen($root)) {
            if (is_link($walk)) {
                throw new DomainException('Linked files cannot be included in a business portability package.');
            }
            if ($walk === $root) {
                break;
            }
            $next = dirname($walk);
            if ($next === $walk) {
                break;
            }
            $walk = $next;
        }

        return $resolved;
    }

    public function expire(?int $company = null): int
    {
        $count = 0;
        $cutoff = now()->subHours(config('portability.retention_hours'))->timestamp;
        $query = PortabilityArtifact::where('expires_at', '<=', now())->whereNotNull('path');
        if ($company !== null) {
            $query->where('company_id', $company);
        }
        foreach ($query->cursor() as $artifact) {
            try {
                $absolute = $this->absolute($artifact);
                if (is_file($absolute)) {
                    unlink($absolute);
                }
            } catch (DomainException) {
                // Never follow an unexpected path during cleanup. Clear only its logical availability.
            }
            foreach (Storage::disk('local')->files($this->directory($artifact->company_id, $artifact->id)) as $file) {
                if (! preg_match('/\A[0-9a-f-]{36}\.restore\z/D', basename($file))) {
                    continue;
                }
                try {
                    $absolute = $this->ownedFile($artifact->company_id, $file, 'portability/'.$artifact->id);
                    if (filemtime($absolute) <= $cutoff) {
                        unlink($absolute);
                    }
                } catch (DomainException) {
                }
            }
            $artifact->update(['path' => null, 'status' => $artifact->kind === 'export' ? 'expired' : $artifact->status]);
            $count++;
        }

        // Interrupted requests can leave a workspace without an artifact row.
        // Only old, generated files under a verified company UUID directory qualify.
        $companies = $company !== null ? [$company] : DB::table('companies')->pluck('id')->all();
        $cutoff = now()->subHours(config('portability.retention_hours'))->timestamp;
        $disk = Storage::disk('local');
        foreach ($companies as $companyId) {
            foreach (array_slice($disk->directories('companies/'.$companyId.'/portability'), 0, 1000) as $directory) {
                $id = basename($directory);
                if (! preg_match('/\A[0-9a-f-]{36}\z/D', $id) || PortabilityArtifact::whereKey($id)->exists()) {
                    continue;
                }
                foreach ($disk->files($directory) as $file) {
                    if (! preg_match('/\A(?:package\.zip|upload\.zip|[a-z_]+\.jsonl|[0-9a-f-]{36}\.restore)\z/D', basename($file))) {
                        continue;
                    }
                    try {
                        $absolute = $this->ownedFile((int) $companyId, $file, 'portability/'.$id);
                        if (filemtime($absolute) <= $cutoff) {
                            unlink($absolute);
                            $count++;
                        }
                    } catch (DomainException) { /* Unexpected paths are never followed or removed. */
                    }
                }
            }
        }

        return $count;
    }
}
