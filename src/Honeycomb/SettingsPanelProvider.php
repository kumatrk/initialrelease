<?php

declare(strict_types=1);

namespace SimpleKuma\Honeycomb;

/**
 * Optional settings UI hosted on the Honeycomb page for an installed addon.
 */
interface SettingsPanelProvider
{
    public function addonSlug(): string;

    public function title(): string;

    /**
     * Render HTML for the settings panel (already escaped where needed by the addon).
     */
    public function renderHtml(): string;

    /**
     * Handle a POST when action matches this panel. Return null if not handled.
     *
     * Signature is intentionally one required argument so already-installed Honeycomb
     * addons (compiled against older Kuma) keep loading. Implementations may add an
     * optional second `$files` parameter for multipart uploads (PHP allows extra
     * optional params on implementors). Call sites must use
     * {@see SettingsPanelInvoker::handlePost()}.
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, message: string}|null
     */
    public function handlePost(array $post): ?array;
}
