<?php

declare(strict_types=1);

/**
 * Include from a view after setting $__viewFile = __FILE__;
 * Blocks direct HTTP execution of that view (router includes are fine).
 */
$viewFile = $__viewFile ?? '';
unset($__viewFile);

if ($viewFile === '') {
    return;
}

$script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($script === '') {
    return;
}

$scriptReal = realpath($script);
$viewReal = realpath($viewFile);
if ($scriptReal === false || $viewReal === false) {
    return;
}

if ($scriptReal !== $viewReal) {
    return;
}

http_response_code(403);
if (!headers_sent()) {
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow', true);
}
echo 'Forbidden';
exit;
