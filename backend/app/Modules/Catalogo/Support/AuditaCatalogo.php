<?php

namespace App\Modules\Catalogo\Support;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

trait AuditaCatalogo
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('productos')->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
