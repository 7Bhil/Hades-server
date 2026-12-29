<?php

namespace App\Enums;

enum JournalType: string
{
    case Sales = 'sales';
    case Purchases = 'purchases';
    case Bank = 'bank';
    case Cash = 'cash';
    case General = 'general';
}
