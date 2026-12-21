<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The `kind` inside a stored notification, as SQL.
 *
 * Laravel's notifications table keeps `data` as text. SQLite reads JSON out of
 * text as it is; Postgres refuses until told it is JSON, so the usual
 * `data->kind` works in the tests and fails in production.
 */
class NotificationKind
{
    /** @return literal-string */
    public static function sql(?string $driver = null): string
    {
        return ($driver ?? DB::connection()->getDriverName()) === 'pgsql'
            ? "(data::json)->>'kind'"
            : "json_extract(data, '$.kind')";
    }
}
