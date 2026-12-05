<?php

namespace App\Enums;

enum SurveyStatus: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case OPEN = 'open';
    case CLOSED = 'closed';
    case ARCHIVED = 'archived';
}
