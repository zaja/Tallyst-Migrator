<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;

// Versions before 1.0 stored a license status. The extension is now free.
return [
    'up' => function (Builder $schema) {
        $schema->getConnection()->table('settings')
            ->where('key', 'like', 'tallyst-xf-redirect.license.%')
            ->delete();
    },
    'down' => function (Builder $schema) {
    },
];
