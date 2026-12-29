<?php

namespace App\Support;

/** How dates and times are shown to people, everywhere: "Dec 29, 2026", "2:42:30 PM". */
final class DisplayFormat
{
    public const DATE         = 'M j, Y';
    public const TIME         = 'g:i:s A';
    public const DATE_TIME    = 'M j, Y g:i A';
    public const DATE_SECONDS = 'M j, Y g:i:s A';
}
