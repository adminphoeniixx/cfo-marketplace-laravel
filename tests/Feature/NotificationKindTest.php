<?php

use App\Support\NotificationKind;

/*
| `notifications.data` is a text column. Postgres has no `text ->> 'key'`, so
| production needs the cast that SQLite, which the tests run on, does not.
*/

test('postgres is told the column holds json', function () {
    expect(NotificationKind::sql('pgsql'))->toBe("(data::json)->>'kind'");
    expect(NotificationKind::sql('sqlite'))->toBe("json_extract(data, '$.kind')");
});
