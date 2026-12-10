<?php
return [
    'defaults'=>['guard'=>'web'],
    'guards'=>['web'=>['driver'=>'session','provider'=>'accounts']],
    'providers'=>['accounts'=>['driver'=>'eloquent','model'=>App\Models\Account::class]],
    'passwords'=>[],
    'password_timeout'=>10800,
];
