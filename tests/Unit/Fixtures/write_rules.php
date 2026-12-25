<?php

// The shape of a generated rules file, with its empty scenarios.
return [
    'none' => [],
    'sync' => [],
    'toggle' => [],
    'detach' => [],
    'bulk_detach' => [],
    'delete' => [],
    'bulk_delete' => [],
    'attach' => ['skill_id' => ['required', 'integer']],
    'bulk_attach' => ['skills' => ['required', 'array']],
    'update_pivot' => ['level' => ['integer']],
    'bulk_update_pivot' => ['skills' => ['required', 'array']],
    'create' => ['name' => ['required', 'string'], 'level' => ['integer']],
    'bulk_create' => ['writeuser' => ['required', 'array'], 'writeuser.*.name' => ['required']],
    'update' => ['name' => ['string']],
    'bulk_update' => ['writeuser' => ['required', 'array']],
    'create_device' => ['platform' => ['required', 'string'], 'parent_id' => ['integer']],
    'bulk_create_device' => ['devices' => ['required', 'array']],
    'update_device' => ['platform' => ['string']],
    'bulk_update_device' => ['devices' => ['required', 'array']],
    'bulk_delete_device' => [],
];
