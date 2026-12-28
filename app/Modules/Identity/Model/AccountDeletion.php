<?php

declare(strict_types=1);

namespace app\Modules\Identity\Model;

use app\model\Model;

final class AccountDeletion extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'user_id';
}
