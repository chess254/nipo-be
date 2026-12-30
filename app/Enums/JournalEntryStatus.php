<?php

namespace App\Enums;

enum JournalEntryStatus: string
{
    case Posted = 'posted';
    case Void = 'void';
}
