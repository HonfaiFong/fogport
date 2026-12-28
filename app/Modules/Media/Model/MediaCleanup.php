<?php

declare(strict_types=1);

namespace app\Modules\Media\Model;

use app\model\Model;

final class MediaCleanup extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'object_key';

    protected $table = 'media_cleanup';
}
