<?php

namespace App\Enums;

enum ModuleStatus: string
{
    case Installing = 'installing';
    case Installed = 'installed';
    case Enabling = 'enabling';
    case Enabled = 'enabled';
    case Disabling = 'disabling';
    case Disabled = 'disabled';
    case Upgrading = 'upgrading';
    case UpgradePending = 'upgrade_pending';
    case Uninstalling = 'uninstalling';
    case Failed = 'failed';
    case Retired = 'retired';

    public function isEnabled(): bool
    {
        return $this === self::Enabled;
    }

    public function isInstalled(): bool
    {
        return in_array($this, [
            self::Installed,
            self::Enabled,
            self::Disabled,
            self::UpgradePending,
        ], true);
    }
}
