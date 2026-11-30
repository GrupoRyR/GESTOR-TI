<?php

namespace App\Support\GestionIa;

use Illuminate\Http\Request;

/**
 * How the panel was opened, carried from page to page as two closed values (never echoed back as given):
 *
 * - `modo`: `marco` (inside the launcher's iframe, the default), `ventana` (A6: its own small window on another site).
 * - `origen`: the host page's origin, used ONLY as the exact target and source of the panel's postMessage. It is kept
 *   only when it is one of the configured embed origins ({@see EmbedOrigins}); anything else is dropped.
 *
 * Read from the query string of a GET and from hidden fields of the panel's forms, so a redirect after «Funciona» or
 * «No funciona» lands on the same kind of panel.
 */
final class PanelContext
{
    public const FRAME = 'marco';

    public const WINDOW = 'ventana';

    private function __construct(public readonly string $mode, public readonly ?string $hostOrigin) {}

    public static function fromRequest(Request $request): self
    {
        $mode = $request->input('modo');
        $origin = $request->input('origen');

        return new self(
            $mode === self::WINDOW ? self::WINDOW : self::FRAME,
            is_string($origin) && EmbedOrigins::allows($origin) ? $origin : null,
        );
    }

    public function isWindow(): bool
    {
        return $this->mode === self::WINDOW;
    }

    /** @return array<string, string> route parameters that keep this context */
    public function parameters(): array
    {
        return array_filter(['modo' => $this->isWindow() ? self::WINDOW : null, 'origen' => $this->hostOrigin]);
    }
}
