<?php

namespace Swerve\Util;

/**
 * What a failed `vendor/bin/pie install` of swerve's extensions means, in one line with the fix:
 * PIE's own output ends in its usage text, and names the cause somewhere above it.
 *
 * @internal
 */
final class ExtInstall
{
    public const TROUBLESHOOTING = 'https://github.com/phasync/swerve/blob/main/docs/troubleshooting.md#the-first-start-cannot-install-the-extensions';

    /** The cause and its fix, from composer-pie's and PIE's output; null when it is none of the known ones. */
    public static function explain(string $output): ?string
    {
        $flat = (string) \preg_replace('/\s+/', '', $output); // PIE wraps its error boxes, even mid-word
        if (\str_contains($flat, 'Thezipextensionandunzip/7zcommandsarebothmissing')) {
            return 'PIE cannot unpack the binary: this PHP has no ext-zip and the system no unzip. Install unzip '
                . '(`apt-get install -y unzip`, `apk add unzip`) and start again.';
        }
        if (\str_contains($flat, 'Couldnotauthenticateagainstgithub.com') || \str_contains($flat, 'APIratelimit')) {
            return 'GitHub refused the download: without a token its API allows 60 requests an hour per IP address. '
                . 'Give PIE a GitHub token (any token, no scopes needed): '
                . '`composer config -g github-oauth.github.com <token>`, or start with '
                . 'COMPOSER_AUTH=\'{"github-oauth":{"github.com":"<token>"}}\'.';
        }
        // composer-pie's own message, which says what is missing and what to do
        if (\preg_match('/^composer-pie: cannot build from source.*(?:\n(?!composer-pie:).*)*/m', $output, $m)) {
            return \trim(\preg_replace('/^composer-pie: /', '', $m[0]));
        }

        return null;
    }
}
