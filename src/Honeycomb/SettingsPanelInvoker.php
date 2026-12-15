<?php

declare(strict_types=1);

namespace SimpleKuma\Honeycomb;

use ArgumentCountError;
use ReflectionMethod;
use Throwable;

/**
 * Safely invoke settings-panel handlePost across old (1-arg) and new (2-arg) addons.
 */
final class SettingsPanelInvoker
{
    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array{ok: bool, message: string}|null
     */
    public static function handlePost(SettingsPanelProvider $panel, array $post, array $files = []): ?array
    {
        try {
            $rm = new ReflectionMethod($panel, 'handlePost');
            if ($rm->getNumberOfParameters() >= 2) {
                /** @var callable(array, array): (?array) $fn */
                $fn = [$panel, 'handlePost'];

                return $fn($post, $files);
            }
        } catch (Throwable $e) {
            error_log('Honeycomb SettingsPanelInvoker reflection: ' . $e->getMessage());
        }

        try {
            return $panel->handlePost($post);
        } catch (ArgumentCountError $e) {
            // Defensive: some runtimes may still route 2-arg calls here.
            error_log('Honeycomb SettingsPanelInvoker call: ' . $e->getMessage());

            return null;
        }
    }
}
