<?php

namespace App\Enums;

enum PaymentProvider: string
{
    case Mpesa = 'mpesa';
    case AirtelMoney = 'airtel_money';
}
