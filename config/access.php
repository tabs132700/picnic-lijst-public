<?php

return [

    // PIN for opening the app. Without one, only this computer itself gets in.
    'pin' => (string) env('APP_PIN', ''),

    // Days a device stays signed in. Changing the PIN signs every device out.
    'remember_days' => 180,

];
