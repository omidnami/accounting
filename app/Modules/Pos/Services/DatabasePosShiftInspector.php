<?php

namespace App\Modules\Pos\Services;

use App\Models\PosSession;
use App\Modules\Pos\Contracts\PosShiftInspector;

class DatabasePosShiftInspector implements PosShiftInspector
{
    public function hasOpenShiftForUser(int $userId): bool
    {
        return PosSession::query()
            ->where('user_id', $userId)
            ->whereNull('closed_at')
            ->exists();
    }
}
