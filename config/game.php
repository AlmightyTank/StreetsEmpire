<?php
return [
    // Off unless switched on. Keep it off anywhere outside players could reach until
    // staff suspension and the audit log exist (v0.9A).
    'registration_open' => (bool) env('REGISTRATION_OPEN', false),
];
