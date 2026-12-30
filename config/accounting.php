<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform commission
    |--------------------------------------------------------------------------
    |
    | Percentage of each ticket sale retained by the platform. The remainder
    | accrues to the event host's payable balance for settlement.
    |
    */

    'commission_percent' => env('NIPO_COMMISSION_PERCENT', 5),

];
