<?php

namespace App\Modules\Organizacion\Support;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

trait AuditaOrganizacion
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('organizacion')->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
