<?php

namespace App\Services;

/** Local document tools need OS context, never application/provider credentials. */
class LocalProcessEnvironment
{
    public static function values(): array
    {
        $system = getenv();
        $environment = array_fill_keys(array_keys(array_merge($system, $_ENV)), false);
        $allowed = ['systemroot', 'windir', 'userprofile', 'appdata', 'localappdata', 'temp', 'tmp', 'path', 'comspec', 'pathext', 'processor_architecture', 'homedrive', 'homepath', 'home', 'user', 'lang', 'lc_all', 'tmpdir'];
        foreach ($system as $key => $value) {
            if (in_array(strtolower($key), $allowed, true)) {
                $environment[$key] = $value;
            }
        }

        return $environment;
    }
}
