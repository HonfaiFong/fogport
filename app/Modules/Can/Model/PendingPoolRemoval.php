<?php

declare(strict_types=1);

namespace app\Modules\Can\Model;

use app\model\Model;

final class PendingPoolRemoval extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'can_id';
}
