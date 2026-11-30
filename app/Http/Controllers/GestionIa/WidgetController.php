<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * The launcher that host apps include (contract 1.1):
 *
 *     <script src="https://<tracker host>/gestion-ia/widget.js" data-proyecto="APP-61" defer></script>
 *
 * Both files are served outside the `web` middleware group: no session is started and no cookie is set, so the same
 * response fits every visitor of every host. The script is resources/js/gestion-ia/widget.js with its configuration (the
 * Tracker's origin and the shared site) put in place of the `__GESTION_IA_CONFIG__` marker as JSON; nothing from the
 * request is written into it.
 */
class WidgetController extends Controller
{
    public const MARKER = '__GESTION_IA_CONFIG__';

    public function script(): Response
    {
        $source = (string) file_get_contents(resource_path('js/gestion-ia/widget.js'));
        $config = json_encode(self::config(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);

        return $this->asset(str_replace(self::MARKER, $config, $source), 'text/javascript; charset=utf-8');
    }

    public function style(): Response
    {
        return $this->asset((string) file_get_contents(resource_path('css/gestion-ia-widget.css')), 'text/css; charset=utf-8');
    }

    /**
     * @return array{tracker: string, site: string, panel: string, css: string}
     */
    public static function config(): array
    {
        $url = parse_url((string) config('app.url'));
        $origin = is_array($url) && isset($url['scheme'], $url['host'])
            ? strtolower($url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : ''))
            : '';
        $site = strtolower(trim((string) config('gestion_ia.site')));

        return [
            'tracker' => $origin,
            'site' => preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/D', $site) === 1 ? $site : '',
            'panel' => '/gestion-ia/panel/',
            'css' => '/gestion-ia/widget.css',
        ];
    }

    private function asset(string $body, string $type): Response
    {
        return response($body, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            // Read by pages of other origins (the host apps): allowed explicitly, nothing else is shared.
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }
}
