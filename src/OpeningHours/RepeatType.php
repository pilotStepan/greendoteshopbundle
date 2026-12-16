<?php

namespace Greendot\EshopBundle\OpeningHours;

enum RepeatType: string
{
    case Once = 'once';
    case FixedDate = 'fixed_date';
    case WeekdayInMonth = 'weekday_in_month';
    case Easter = 'easter';
}
