<?php

declare(strict_types=1);

namespace app\Modules\Safety\Model;

use app\model\Model;

final class BlockRevision extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'pair_key';
}
