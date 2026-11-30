<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * `public/.htaccess` is configuration Apache reads, so the tests read the file: the rewrite rules stay exactly as Laravel
 * ships them, static assets get nosniff, and dotfiles are never served.
 */
class HtaccessTest extends TestCase
{
    private function htaccess(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(public_path('.htaccess')));
    }

    public function test_the_rewrite_block_is_the_one_laravel_ships(): void
    {
        $expected = <<<'HTACCESS'
<IfModule mod_rewrite.c>
    <IfModule mod_negotiation.c>
        Options -MultiViews -Indexes
    </IfModule>

    RewriteEngine On

    # Handle Authorization Header
    RewriteCond %{HTTP:Authorization} .
    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

    # Handle X-XSRF-Token Header
    RewriteCond %{HTTP:x-xsrf-token} .
    RewriteRule .* - [E=HTTP_X_XSRF_TOKEN:%{HTTP:X-XSRF-Token}]

    # Redirect Trailing Slashes If Not A Folder...
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteCond %{REQUEST_URI} (.+)/$
    RewriteRule ^ %1 [L,R=301]

    # Send Requests To Front Controller...
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^ index.php [L]
</IfModule>
HTACCESS;

        $this->assertStringStartsWith($expected, $this->htaccess());
    }

    public function test_static_files_get_nosniff_from_apache(): void
    {
        $this->assertMatchesRegularExpression(
            '/<IfModule mod_headers\.c>[^<]*Header always set X-Content-Type-Options "nosniff"[^<]*<\/IfModule>/',
            $this->htaccess(),
        );
    }

    public function test_dotfiles_are_denied_except_the_well_known_folder(): void
    {
        $htaccess = $this->htaccess();

        $this->assertMatchesRegularExpression('/<FilesMatch "\^\\\\\.\(\?!well-known\)">\s*<IfModule mod_authz_core\.c>\s*Require all denied\s*<\/IfModule>/', $htaccess);
        // Apache 2.2 fallback, so a host on an older module set is not left open.
        $this->assertMatchesRegularExpression('/<IfModule !mod_authz_core\.c>\s*Order allow,deny\s*Deny from all\s*<\/IfModule>/', $htaccess);
        // Dot directories (.git, .svn) are matched by path, because FilesMatch only sees the last segment.
        $this->assertStringContainsString('RedirectMatch 404 "/\.(?!well-known(/|$))"', $htaccess);
    }

    public function test_every_block_is_closed(): void
    {
        $htaccess = $this->htaccess();

        foreach (['IfModule', 'FilesMatch'] as $tag) {
            $this->assertSame(
                preg_match_all('/<'.$tag.'\b/', $htaccess),
                preg_match_all('/<\/'.$tag.'>/', $htaccess),
                "Unbalanced <{$tag}> in public/.htaccess.",
            );
        }
    }

    public function test_the_dotfile_pattern_matches_what_it_should(): void
    {
        $files = '/^\.(?!well-known)/';
        $path = '#/\.(?!well-known(/|$))#';

        foreach (['.env', '.git', '.htpasswd', '.DS_Store'] as $name) {
            $this->assertSame(1, preg_match($files, $name), "{$name} must be denied.");
        }
        $this->assertSame(0, preg_match($files, '.well-known'));
        $this->assertSame(0, preg_match($files, 'index.php'));

        foreach (['/.git/config', '/build/.env', '/.env'] as $url) {
            $this->assertSame(1, preg_match($path, $url), "{$url} must be refused.");
        }
        foreach (['/.well-known/acme-challenge/x', '/.well-known', '/build/assets/app.css', '/apps/APP-01'] as $url) {
            $this->assertSame(0, preg_match($path, $url), "{$url} must pass.");
        }
    }
}
