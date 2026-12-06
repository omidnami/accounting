<?php

namespace App\Modules\Pos\Contracts;

interface PosShiftInspector
{
    public function hasOpenShiftForUser(int $userId): bool;
}
