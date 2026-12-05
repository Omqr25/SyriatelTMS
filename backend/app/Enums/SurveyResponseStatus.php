<?php

namespace App\Enums;

enum SurveyResponseStatus: string
{
    case DRAFT = 'draft';
    case SUBMITTED = 'submitted';
}
