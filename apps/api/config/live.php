<?php

/*
 * Live updates (App\Support\Realtime\Live): the areas a screen can listen to, and who hears that one changed. A message only
 * says "this area changed"; the screen reads the API again.
 *
 * null: every member of the workspace, on `workspace:{id}`. A list of permissions: only somebody who has one of them, on
 * `workspace:{id}:{area}` (POST /v1/realtime/token subscribes them): a member doesn't even learn that something moved in a
 * part of the shop their role can't see.
 */
return [
    'areas' => [
        // announcements and maintenance mode
        'notices' => null,
        // which features are on, and how those that aren't show
        'features' => null,
        // suspended or active again; the workspace's name and settings that every screen uses
        'workspace' => null,
    ],
];
