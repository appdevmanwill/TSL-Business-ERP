<?php

return [
    'php_cli' => env('TSL_PHP_CLI_PATH') ?: PHP_BINARY,
    'tesseract' => env('TSL_TESSERACT_PATH', ''),
    'pdftoppm' => env('TSL_PDFTOPPM_PATH', 'pdftoppm'),
];
