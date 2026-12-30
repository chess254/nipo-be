<?php

namespace App\Enums;

enum UserRole: string
{
    case Attendee = 'attendee';
    case Host = 'host';
    case Admin = 'admin';
}
