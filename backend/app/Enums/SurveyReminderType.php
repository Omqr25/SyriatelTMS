<?php

namespace App\Enums;

enum SurveyReminderType: string
{
    case DAILY = 'daily';
    case CLOSING_SOON = 'closing_soon';
}
