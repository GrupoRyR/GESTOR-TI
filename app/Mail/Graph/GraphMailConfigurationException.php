<?php

namespace App\Mail\Graph;

/**
 * Graph mail is switched off or not fully configured. Names the setting, never its value.
 */
final class GraphMailConfigurationException extends GraphMailException
{
    /**
     * @param  string|null  $setting  the env key (or config key) at fault; safe to log
     */
    public function __construct(string $message, public readonly ?string $setting = null)
    {
        parent::__construct($message);
    }
}
