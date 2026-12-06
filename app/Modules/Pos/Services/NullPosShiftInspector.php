<?php

namespace App\Modules\Pos\Services;

use App\Modules\Pos\Contracts\PosShiftInspector;

class NullPosShiftInspector implements PosShiftInspector
{
    public function hasOpenShiftForUser(int $userId): bool
    {
        return false;
    }
}
