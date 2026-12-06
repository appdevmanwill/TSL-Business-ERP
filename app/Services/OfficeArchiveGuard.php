<?php

namespace App\Services;

use DomainException;

final class OfficeArchiveGuard
{
    public function inspect(string $path): void
    {
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            throw new DomainException('Invalid Office archive.');
        }
        try {
            if ($zip->numFiles > 2000) {
                throw new DomainException('Office archive has too many entries.');
            }
            $expanded = 0;
            $seen = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                if (isset($seen[strtolower($name)]) || str_contains($name, '\\') || preg_match('~(^/|^[A-Za-z]:|(?:^|/)\.\.(?:/|$)|[\x00-\x1f])~', $name) || ($stat['encryption_method'] ?? 0) !== 0) {
                    throw new DomainException('Unsafe or duplicate Office archive entry.');
                }
                $seen[strtolower($name)] = true;
                $expanded += $stat['size'];
                $zip->getExternalAttributesIndex($i, $opsys, $attr);
                if ((($attr >> 16) & 0170000) === 0120000 || $stat['size'] > 20 * 1024 * 1024 || $expanded > 100 * 1024 * 1024 || ($stat['size'] > 1048576 && $stat['size'] / max(1, $stat['comp_size']) > 250)) {
                    throw new DomainException('Office archive exceeds safe expansion limits.');
                }
            }
        } finally {
            $zip->close();
        }
    }
}
