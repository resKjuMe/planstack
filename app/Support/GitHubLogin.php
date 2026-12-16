<?php

namespace App\Support;

/**
 * Anzeigename aus einem GitHub-Login im Format „vorname-nachname_firma“,
 * für Personen ohne Planstack-Konto.
 */
class GitHubLogin
{
    public static function displayName(string $login): string
    {
        $base = preg_replace('/_[a-z0-9]+$/i', '', $login) ?? $login;

        return ucwords(str_replace('-', ' ', $base));
    }
}
